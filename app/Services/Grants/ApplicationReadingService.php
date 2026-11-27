<?php

namespace App\Services\Grants;

use App\Models\ClientDocument;
use App\Models\GrantApplication;
use App\Models\InvestmentPlanVersion;
use App\Models\User;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Gemini\GeminiApplicationExtractor;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * La domanda proponente, letta in modo assistito (§11.1).
 *
 * Il risultato non tocca niente di vigente:
 *
 * - le **voci** diventano una **bozza** del piano: il piano vigente resta
 *   quello di prima finché qualcuno non conferma la bozza. Una voce di cui non
 *   si riconosce il capitolo non si inventa: si dichiara, e si aggiunge a mano;
 * - i **titoli tecnici** diventano **suggerimenti**, che per natura vanno
 *   confermati uno per uno;
 * - il **cronoprogramma** si scrive nella motivazione della bozza, come
 *   proposta: le date della pratica non si cambiano da una lettura AI.
 *
 * Due consensi: quello dell'impresa (il gateway rifiuta senza) e quello di chi
 * lancia la lettura, che dichiara di sapere che il documento va a un modello.
 */
class ApplicationReadingService
{
    public function __construct(
        private readonly GeminiApplicationExtractor $extractor,
        private readonly InvestmentPlanService $plans,
        private readonly TechnicalRequirementService $technical,
    ) {}

    /**
     * @return array{version: InvestmentPlanVersion|null, items: int, skipped: array<int, string>, titles: int, schedule: array<int, array<string, mixed>>}
     */
    public function read(GrantApplication $pratica, ClientDocument $domanda, User $attore, bool $consensoOperatore): array
    {
        if (! $consensoOperatore) {
            throw new RuntimeException(
                'Conferma di sapere che la domanda viene letta da un modello AI: è un documento dell\'impresa.'
            );
        }

        if ((int) $domanda->client_id !== (int) $pratica->client_id) {
            throw new RuntimeException('La domanda indicata non è dell\'azienda della pratica.');
        }

        $cliente = $pratica->client;
        $bando = $pratica->program;

        if ($cliente === null || $bando === null) {
            throw new RuntimeException('La pratica non è collegata a un\'azienda e a un bando.');
        }

        $capitoli = $bando->expenseCategories()
            ->where('is_active', true)
            ->get(['id', 'code', 'name']);

        if ($capitoli->isEmpty()) {
            throw new RuntimeException('Il bando non ha capitoli di spesa: le voci non saprebbero dove andare.');
        }

        $contenuto = Storage::disk($domanda->disk)->get($domanda->path);

        if (! is_string($contenuto) || $contenuto === '') {
            throw new RuntimeException('Il file della domanda non si legge dall\'archivio.');
        }

        try {
            $letto = $this->extractor->extract(
                ['content' => $contenuto, 'mime_type' => $domanda->mime_type ?? 'application/pdf'],
                $cliente,
                $capitoli->map(fn ($c): array => ['code' => (string) $c->code, 'name' => (string) $c->name])->all(),
            );
        } catch (AiGatewayException $e) {
            // Il motivo del gateway (consenso, modello non configurato) si dice com'è.
            throw new RuntimeException('La lettura non è partita: '.$e->getMessage(), previous: $e);
        }

        if ($letto['unreadable'] ?? false) {
            throw new RuntimeException('Il modello non ha restituito dati leggibili: il piano va inserito a mano.');
        }

        $perCodice = $capitoli->keyBy('code');
        $voci = [];
        $saltate = [];

        foreach ($letto['items'] as $voce) {
            $capitolo = $voce['chapter_code'] !== '' ? $perCodice->get($voce['chapter_code']) : null;

            if ($capitolo === null) {
                $saltate[] = sprintf('«%s»: capitolo non riconosciuto, va aggiunta a mano.', $voce['description']);

                continue;
            }

            /*
             * Un importo illeggibile non diventa zero.
             *
             * Il piano scrive 0 per un importo vuoto, e una voce da 0 € in
             * bozza sembra un dato: si dichiara, come una voce senza capitolo.
             */
            if ($voce['amount'] === null) {
                $saltate[] = sprintf('«%s»: importo non leggibile, va aggiunta a mano.', $voce['description']);

                continue;
            }

            $voci[] = [
                'grant_expense_category_id' => $capitolo->id,
                'description' => $voce['description'],
                'planned_amount' => $voce['amount'],
            ];
        }

        $versione = null;

        if ($voci !== []) {
            $versione = $this->plans->createVersion(
                application: $pratica,
                kind: InvestmentPlanVersion::KIND_SUBMITTED,
                items: $voci,
                actor: $attore,
                reason: $this->motivazione($domanda, $letto, $saltate),
                source: InvestmentPlanVersion::SOURCE_AI,
                // Sempre bozza: una lettura sbagliata non diventa il piano vigente.
                isDraft: true,
            );
        }

        $titoli = 0;

        foreach ($letto['technical_titles'] as $titolo) {
            if ($this->technical->openSuggestion($pratica, $this->technical->typeFor($titolo)) !== null) {
                $titoli++;
            }
        }

        return [
            'version' => $versione,
            'items' => count($voci),
            'skipped' => $saltate,
            'titles' => $titoli,
            'schedule' => $letto['schedule'],
        ];
    }

    /**
     * La motivazione della bozza: da dove viene, e il cronoprogramma proposto.
     *
     * @param  array<string, mixed>  $letto
     * @param  array<int, string>  $saltate
     */
    private function motivazione(ClientDocument $domanda, array $letto, array $saltate): string
    {
        $righe = [sprintf(
            'Letto con AI dalla domanda «%s» (modello %s): DA CONTROLLARE voce per voce prima di confermare.',
            $domanda->title,
            $letto['_model'] ?? '—'
        )];

        if (($letto['investment_start_date'] ?? null) || ($letto['investment_end_date'] ?? null)) {
            $righe[] = sprintf(
                'Periodo di realizzazione proposto: %s → %s (da riportare a mano sulla pratica, se corretto).',
                $letto['investment_start_date'] ?? '—',
                $letto['investment_end_date'] ?? '—'
            );
        }

        foreach ($letto['schedule'] as $fase) {
            $righe[] = sprintf('Fase «%s»: %s → %s', $fase['phase'], $fase['start_date'] ?? '—', $fase['end_date'] ?? '—');
        }

        foreach ($saltate as $s) {
            $righe[] = 'Non importata: '.$s;
        }

        return mb_substr(implode("\n", $righe), 0, 5000);
    }
}
