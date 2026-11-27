<?php

namespace App\Services\ClientArea;

use App\Enums\AlertType;
use App\Models\Expense;
use App\Models\ExpenseLine;
use App\Models\ExpenseLineAllocation;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantApplication;
use App\Models\InvestmentPlanItem;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Grants\ExpenseTaxonomyService;
use App\Services\Grants\InvestmentPlanService;
use App\Services\Grants\MatchingService;
use RuntimeException;

/**
 * La classificazione da parte di chi carica (§5.3): da provare sul campo.
 *
 * Dietro l'interruttore `fianca.client_classification_enabled`, spento di
 * default. È un'ipotesi da verificare, non un requisito: la pagina delle
 * statistiche dice dopo la prova se tenerla.
 *
 * Tre fonti di proposta, e nessuna vale da sola:
 *
 * - **l'impresa**, che conosce la fornitura: sceglie la voce del suo piano o
 *   la sottocategoria;
 * - **il riconoscimento a parole chiave** della tassonomia, sulla descrizione
 *   della riga. Senza confidenza — non c'è un numero vero da dare — e quindi
 *   conta come proposta a confidenza bassa;
 * - **l'AI**, quando legge una fattura PDF: passa dalla lettura già in uso,
 *   che rifiuta senza il consenso AI dell'impresa.
 *
 * Tutte sono PROPOSTE: l'abbinamento vale solo quando il personale lo
 * conferma, dalla coda «da abbinare». Dove le proposte non coincidono, o non
 * ce n'è nessuna, la riga in coda lo dice.
 */
class ClientClassificationService
{
    public function __construct(
        private readonly MatchingService $matching,
        private readonly ExpenseTaxonomyService $taxonomy,
        private readonly InvestmentPlanService $plans,
        private readonly AlertEngine $alerts,
    ) {}

    public function enabled(): bool
    {
        return (bool) config('fianca.classification.client_classification_enabled', false);
    }

    /**
     * Le voci del piano che l'impresa può scegliere.
     *
     * @return array<int, array{id: int, description: string}>
     */
    public function planChoices(GrantApplication $pratica): array
    {
        $versione = $this->plans->currentVersion($pratica);

        if ($versione === null) {
            return [];
        }

        return $versione->items
            ->map(fn (InvestmentPlanItem $v): array => ['id' => $v->id, 'description' => (string) $v->description])
            ->values()
            ->all();
    }

    /**
     * Dopo il caricamento di una fattura dall'Area Cliente.
     *
     * @return array{lines: int, client: int, keywords: int, without: int}
     */
    public function afterUpload(
        Expense $fattura,
        ?InvestmentPlanItem $voceScelta,
        ?ExpenseTaxonomySubcategory $sottoScelta,
        User $cliente,
    ): array {
        if (! $this->enabled()) {
            return ['lines' => 0, 'client' => 0, 'keywords' => 0, 'without' => 0];
        }

        $pratica = $fattura->application;

        if ($pratica === null) {
            return ['lines' => 0, 'client' => 0, 'keywords' => 0, 'without' => 0];
        }

        $this->assertDelPiano($pratica, $voceScelta);

        $conteggi = ['lines' => 0, 'client' => 0, 'keywords' => 0, 'without' => 0];

        foreach ($fattura->lines()->get() as $riga) {
            $conteggi['lines']++;
            $proposte = 0;

            // La scelta dell'impresa, se c'è.
            if ($voceScelta !== null || $sottoScelta !== null) {
                $this->matching->propose($riga, [
                    'amount' => (float) $riga->total,
                    'investment_plan_item_id' => $voceScelta?->id,
                    'expense_taxonomy_subcategory_id' => $sottoScelta?->id,
                    'source' => ExpenseLineAllocation::SOURCE_CLIENT,
                    'explanation' => 'Indicata da chi ha caricato la fattura.',
                ], $cliente);

                $conteggi['client']++;
                $proposte++;
            }

            // Il riconoscimento a parole chiave, sulla descrizione della riga.
            $trovata = $this->riconosci((string) $riga->description);

            if ($trovata !== null) {
                $this->matching->propose($riga, [
                    'amount' => (float) $riga->total,
                    'expense_taxonomy_subcategory_id' => $trovata['subcategory_id'],
                    'source' => ExpenseLineAllocation::SOURCE_KEYWORDS,
                    'confidence' => null,
                    'explanation' => sprintf('La descrizione richiama «%s» nel censimento.', $trovata['name']),
                ]);

                $conteggi['keywords']++;
                $proposte++;
            }

            if ($proposte === 0) {
                $conteggi['without']++;
            }
        }

        $this->avvisaLoStudio($fattura, $conteggi);

        return $conteggi;
    }

    /**
     * La risposta dell'impresa alla domanda semplice: «a quale voce del piano
     * corrisponde questa riga?».
     */
    public function answer(ExpenseLine $riga, InvestmentPlanItem $voce, User $cliente): ExpenseLineAllocation
    {
        if (! $this->enabled()) {
            throw new RuntimeException('La classificazione da parte dell\'impresa non è attiva.');
        }

        $pratica = $riga->expense?->application;

        if ($pratica === null) {
            throw new RuntimeException('La riga non è collegata a nessuna pratica.');
        }

        $this->assertDelPiano($pratica, $voce);

        return $this->matching->propose($riga, [
            'amount' => (float) $riga->total,
            'investment_plan_item_id' => $voce->id,
            'source' => ExpenseLineAllocation::SOURCE_CLIENT,
            'explanation' => 'Indicata dall\'impresa, rispondendo alla domanda sulla riga.',
        ], $cliente);
    }

    /**
     * Le righe delle fatture dell'impresa che non hanno nessuna proposta.
     *
     * Sono quelle per cui la piattaforma «chiede a chi carica di completare
     * l'abbinamento, con domande semplici». Solo le sue fatture, solo le righe
     * senza nessuna imputazione: una riga già proposta da qualcuno è già in
     * coda per il personale, e richiederla all'impresa farebbe rispondere due
     * volte alla stessa domanda.
     *
     * @return array<int, array<string, mixed>>
     */
    public function questionsFor(GrantApplication $pratica, int $clienteId): array
    {
        if (! $this->enabled()) {
            return [];
        }

        return ExpenseLine::query()
            ->whereHas('expense', fn ($q) => $q
                ->where('grant_application_id', $pratica->id)
                ->whereHas('creator', fn ($qq) => $qq->where('client_id', $clienteId)))
            ->whereDoesntHave('allocations')
            ->with('expense:id,invoice_number')
            ->limit(50)
            ->get()
            ->map(fn (ExpenseLine $r): array => [
                'line_id' => $r->id,
                'invoice_number' => $r->expense?->invoice_number,
                'description' => $r->description,
                'total' => (float) $r->total,
            ])
            ->values()
            ->all();
    }

    /**
     * La sottocategoria richiamata dalla descrizione di una riga, se c'è.
     *
     * La ricerca della tassonomia cerca il testo DENTRO i nomi: va bene per
     * chi digita «tornio», non per una descrizione di fattura come «Tornio a
     * controllo numerico», che nessun nome contiene per intero. Si prova
     * allora parola per parola, dalle più lunghe — che sono quelle che dicono
     * che cosa è il bene; le parole corte («a», «per», «kit») darebbero
     * riconoscimenti casuali.
     *
     * @return array<string, mixed>|null
     */
    private function riconosci(string $descrizione): ?array
    {
        $intera = $this->taxonomy->search($descrizione, 1)[0] ?? null;

        if ($intera !== null) {
            return $intera;
        }

        $parole = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($descrizione)) ?: [];
        $parole = array_values(array_unique(array_filter($parole, fn (string $p): bool => mb_strlen($p) >= 5)));
        usort($parole, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        foreach (array_slice($parole, 0, 6) as $parola) {
            $trovata = $this->taxonomy->search($parola, 1)[0] ?? null;

            if ($trovata !== null) {
                return $trovata;
            }
        }

        return null;
    }

    private function assertDelPiano(GrantApplication $pratica, ?InvestmentPlanItem $voce): void
    {
        if ($voce === null) {
            return;
        }

        if ((int) $voce->version?->grant_application_id !== (int) $pratica->id) {
            throw new RuntimeException('La voce scelta non appartiene al piano di questa pratica.');
        }
    }

    /**
     * @param  array{lines: int, client: int, keywords: int, without: int}  $conteggi
     */
    private function avvisaLoStudio(Expense $fattura, array $conteggi): void
    {
        $pratica = $fattura->application;

        if ($pratica === null) {
            return;
        }

        $this->alerts->raise(
            type: AlertType::ClientUploadToMatch,
            dedupeKey: 'client_upload_to_match:'.$fattura->id,
            clientId: (int) $pratica->client_id,
            staffMessage: sprintf(
                "Fattura %s caricata dall'impresa: %d righe in coda «da abbinare»%s%s.\n"
                .'Le proposte non valgono finché non le confermi.',
                $fattura->invoice_number ?: 'senza numero',
                $conteggi['lines'],
                $conteggi['client'] > 0 ? sprintf(', %d con la scelta dell\'impresa', $conteggi['client']) : '',
                $conteggi['without'] > 0 ? sprintf(', %d senza nessuna proposta', $conteggi['without']) : ''
            ),
            attributes: [
                'tenant_id' => $pratica->tenant_id ?? 'default',
                'grant_application_id' => $pratica->id,
                'assigned_to' => $pratica->owner_user_id,
                'context' => ['expense_id' => $fattura->id] + $conteggi,
            ],
        );
    }
}
