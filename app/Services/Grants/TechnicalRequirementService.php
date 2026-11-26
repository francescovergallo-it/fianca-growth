<?php

namespace App\Services\Grants;

use App\Enums\TechnicalRequirementStatus;
use App\Models\GrantApplication;
use App\Models\GrantApplicationTechnicalRequirement;
use App\Models\InvestmentPlanItem;
use App\Models\Procurement;
use App\Models\TechnicalRequirementType;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * La rendicontazione tecnica: titoli abilitativi e certificazioni.
 *
 * I suggerimenti non diventano requisiti da sé
 * --------------------------------------------
 * Le sottocategorie della tassonomia dichiarano i titoli **possibili**: una
 * tettoia o delle vetrate divisorie *possono* richiedere una SCIA. Quando una
 * di quelle voci entra nel piano, qui nasce un **suggerimento** — e resta un
 * suggerimento finché il personale non lo conferma.
 *
 * Perché non si conferma da sé: le stesse vetrate possono stare in edilizia
 * libera. Un requisito aperto automaticamente produrrebbe pratiche edilizie su
 * interventi che non le richiedono, e la checklist tecnica si riempirebbe di
 * voci da chiudere a mano — che è il modo in cui una checklist si smette di
 * leggere.
 *
 * Lo stato «presentato» esiste per i titoli lunghi
 * ------------------------------------------------
 * L'agibilità dipende da un ufficio esterno. Caricare la **protocollazione** e
 * proseguire con il resto è il comportamento giusto: senza quello stato
 * intermedio il dossier resterebbe fermo, e il lavoro che si può fare non si
 * farebbe.
 *
 * L'avvio in deroga non è automatizzato, di proposito
 * ---------------------------------------------------
 * La riunione non ha definito una regola comune sull'avvio dell'attività senza
 * agibilità. Qui si **registra** la decisione — chi, quando, con quale nota —
 * e nient'altro. Una regola inventata su una materia che va valutata caso per
 * caso autorizzerebbe un avvio che nessuno ha autorizzato.
 */
class TechnicalRequirementService
{
    /**
     * Apre i suggerimenti che nascono dalle voci di piano.
     *
     * Idempotente: rieseguirlo non duplica e **non riapre** un titolo che una
     * persona ha già marcato `non_necessario`. Riaprirlo cancellerebbe una
     * decisione presa, e la decisione tornerebbe da chiudere ogni volta che
     * il piano cambia.
     *
     * @return array<int, GrantApplicationTechnicalRequirement>
     */
    public function suggestFromPlan(GrantApplication $pratica): array
    {
        $versione = app(InvestmentPlanService::class)->currentVersion($pratica);

        if ($versione === null) {
            return [];
        }

        $suggeriti = [];

        /** @var InvestmentPlanItem $voce */
        foreach ($versione->items()->get() as $voce) {
            /*
             * La sottocategoria della voce arriva dagli acquisti.
             *
             * Il piano porta il capitolo del bando, non la sottocategoria
             * della tassonomia: la seconda si conosce dagli acquisti
             * collegati alla voce. Senza un acquisto non si può suggerire
             * niente, e inventare la sottocategoria dal nome della voce
             * produrrebbe titoli su parole somiglianti.
             */
            $sottocategorie = Procurement::query()
                ->where('investment_plan_item_id', $voce->id)
                ->whereNotNull('expense_taxonomy_subcategory_id')
                ->with('subcategory')
                ->get()
                ->pluck('subcategory')
                ->filter();

            foreach ($sottocategorie as $sotto) {
                foreach ($sotto->potentialTechnicalRequirements() as $titolo) {
                    $tipo = $this->typeFor($titolo);

                    $requisito = $this->openSuggestion($pratica, $tipo, $voce);

                    if ($requisito !== null) {
                        $suggeriti[] = $requisito;
                    }
                }
            }
        }

        return $suggeriti;
    }

    /**
     * Trova o crea il tipo di titolo, dal testo della tassonomia.
     *
     * La tassonomia scrive «SCIA (possibile, da valutare sull'intervento)»: il
     * tipo è «SCIA». Si normalizza sulla prima parte perché quel testo è
     * scritto a mano su un foglio, e pretenderlo esatto significherebbe
     * perdere i suggerimenti al primo refuso.
     */
    public function typeFor(string $testo): TechnicalRequirementType
    {
        $nome = trim((string) preg_replace('/\s*\(.*$/u', '', $testo));

        if ($nome === '') {
            $nome = trim($testo);
        }

        $codice = Str::limit(Str::slug($nome), 40, '');

        return TechnicalRequirementType::query()->firstOrCreate(
            ['code' => $codice],
            [
                'name' => $nome,
                'description' => 'Riconosciuto dalla tassonomia delle spese: '.$testo,
                'is_active' => true,
            ]
        );
    }

    /**
     * Apre un suggerimento, se non c'è già una decisione.
     */
    public function openSuggestion(
        GrantApplication $pratica,
        TechnicalRequirementType $tipo,
        ?InvestmentPlanItem $voce = null,
    ): ?GrantApplicationTechnicalRequirement {
        $esistente = GrantApplicationTechnicalRequirement::query()
            ->where('grant_application_id', $pratica->id)
            ->where('technical_requirement_type_id', $tipo->id)
            ->first();

        if ($esistente !== null) {
            /*
             * C'è già: si collega la voce e si lascia stare lo stato.
             *
             * Riportarlo a «suggerito» cancellerebbe una decisione presa, e la
             * decisione tornerebbe da chiudere ogni volta che il piano cambia.
             */
            if ($voce !== null) {
                $esistente->planItems()->syncWithoutDetaching([$voce->id]);
            }

            return null;
        }

        return DB::transaction(function () use ($pratica, $tipo, $voce) {
            $requisito = GrantApplicationTechnicalRequirement::query()->create([
                'grant_application_id' => $pratica->id,
                'technical_requirement_type_id' => $tipo->id,
                'status' => TechnicalRequirementStatus::Suggerito,
                'origin' => GrantApplicationTechnicalRequirement::ORIGIN_TAXONOMY,
            ]);

            if ($voce !== null) {
                $requisito->planItems()->attach($voce->id);
            }

            return $requisito;
        });
    }

    /**
     * Conferma un suggerimento: da qui è un requisito.
     */
    public function confirm(
        GrantApplicationTechnicalRequirement $requisito,
        User $attore,
    ): GrantApplicationTechnicalRequirement {
        if (! $requisito->isSuggestion()) {
            return $requisito;
        }

        $requisito->update([
            'status' => TechnicalRequirementStatus::NonAvviato,
            'created_by' => $requisito->created_by ?? $attore->id,
        ]);

        return $requisito->refresh();
    }

    /**
     * Cambia lo stato di un titolo.
     *
     * Due pretese, e nessuna delle due è formale:
     *
     * - `non_necessario` **pretende un motivo**: «non serve» senza
     *   spiegazione, fra un anno, non si distingue da una dimenticanza, e in
     *   istruttoria è la stessa cosa;
     * - `presentato` **pretende il protocollo**: è lo stato che permette di
     *   proseguire in attesa, e senza protocollazione è un'affermazione senza
     *   prova — il dossier proseguirebbe su una parola.
     *
     * @param  array<string, mixed>  $dati
     */
    public function transition(
        GrantApplicationTechnicalRequirement $requisito,
        TechnicalRequirementStatus $nuovo,
        ?User $attore = null,
        array $dati = [],
    ): GrantApplicationTechnicalRequirement {
        if ($nuovo === TechnicalRequirementStatus::NonNecessario) {
            $motivo = trim((string) ($dati['not_needed_reason'] ?? $requisito->not_needed_reason));

            if ($motivo === '') {
                throw new RuntimeException(
                    'Serve il motivo: «non necessario» senza spiegazione, fra un anno, non si '
                    .'distingue da una dimenticanza.'
                );
            }

            $dati['not_needed_reason'] = $motivo;
        }

        if ($nuovo === TechnicalRequirementStatus::Presentato) {
            $protocollo = trim((string) ($dati['protocol_reference'] ?? $requisito->protocol_reference));
            $documento = $dati['protocol_document_id'] ?? $requisito->protocol_document_id;

            if ($protocollo === '' && $documento === null) {
                throw new RuntimeException(
                    'Serve il protocollo di presentazione: «presentato» è lo stato che permette '
                    .'di proseguire in attesa, e senza protocollazione il dossier proseguirebbe '
                    .'su una parola.'
                );
            }
        }

        $aggiornamento = array_merge($dati, ['status' => $nuovo]);

        if ($nuovo === TechnicalRequirementStatus::Ottenuto
            && ($dati['actual_date'] ?? $requisito->actual_date) === null) {
            $aggiornamento['actual_date'] = Carbon::today();
        }

        $requisito->update($aggiornamento);

        return $requisito->refresh();
    }

    /**
     * Registra la decisione sull'avvio in attesa del titolo.
     *
     * Nessuna logica: si registra chi ha deciso, quando e con quale nota. La
     * riunione non ha definito una regola comune, e la materia va valutata
     * caso per caso.
     */
    public function recordStartDecision(
        GrantApplicationTechnicalRequirement $requisito,
        string $decisione,
        User $attore,
        ?string $nota = null,
    ): GrantApplicationTechnicalRequirement {
        if (! array_key_exists($decisione, GrantApplicationTechnicalRequirement::START_DECISIONS)) {
            throw new RuntimeException(sprintf('Decisione «%s» non riconosciuta.', $decisione));
        }

        if ($decisione === GrantApplicationTechnicalRequirement::START_PROCEED
            && trim((string) $nota) === '') {
            /*
             * Procedere in deroga pretende una nota.
             *
             * È la decisione che espone l'impresa: senza il ragionamento
             * scritto, fra sei mesi nessuno sa su che base si è partiti, e chi
             * ha deciso non si ricorda di aver deciso.
             */
            throw new RuntimeException(
                'Per procedere in deroga serve una nota: è la decisione che espone l\'impresa, '
                .'e senza il ragionamento scritto fra sei mesi nessuno sa su che base si è partiti.'
            );
        }

        $requisito->update([
            'start_decision' => $decisione,
            'start_decision_note' => $nota,
            'start_decided_by' => $attore->id,
            'start_decided_at' => Carbon::now(),
        ]);

        return $requisito->refresh();
    }

    /**
     * La checklist tecnica di una pratica, separata da quella finanziaria.
     *
     * @return array<string, mixed>
     */
    public function checklist(GrantApplication $pratica): array
    {
        $requisiti = GrantApplicationTechnicalRequirement::query()
            ->where('grant_application_id', $pratica->id)
            ->with(['type', 'planItems'])
            ->get();

        $scadenza = $pratica->investment_end_date;

        $righe = $requisiti->map(fn (GrantApplicationTechnicalRequirement $r): array => [
            'id' => $r->id,
            'type' => $r->type?->name,
            'type_code' => $r->type?->code,
            'client_explanation' => $r->type?->explanationForClient(),
            'typical_days' => $r->type?->typical_days,
            'status' => $r->status->value,
            'status_label' => $r->status->label(),
            'is_suggestion' => $r->isSuggestion(),
            'origin' => $r->origin,
            'allows_progress' => $r->status->allowsProgress(),
            'expected_date' => $r->expected_date?->toDateString(),
            'actual_date' => $r->actual_date?->toDateString(),
            'protocol_reference' => $r->protocol_reference,
            'has_protocol' => filled($r->protocol_reference) || $r->protocol_document_id !== null,
            'presented_without_protocol' => $r->presentedWithoutProtocol(),
            'not_needed_reason' => $r->not_needed_reason,
            'start_decision' => $r->start_decision,
            'start_decision_label' => $r->startDecisionLabel(),
            'plan_items' => $r->planItems->pluck('description')->values()->all(),
            'near_deadline' => $r->pendingNearDeadline($scadenza),
        ])->values()->all();

        $confermati = $requisiti->filter(
            fn (GrantApplicationTechnicalRequirement $r): bool => ! $r->isSuggestion()
        );

        return [
            'requirements' => $righe,

            /*
             * I suggerimenti si contano a parte dai requisiti.
             *
             * Sommarli farebbe sembrare in ritardo una pratica che non ha
             * ancora niente da chiedere: un suggerimento non confermato non è
             * un requisito.
             */
            'suggestions_count' => $requisiti->count() - $confermati->count(),
            'confirmed_count' => $confermati->count(),

            'pending_count' => $confermati->filter(
                fn (GrantApplicationTechnicalRequirement $r): bool => $r->status->isPending()
            )->count(),

            'obtained_count' => $confermati->filter(
                fn (GrantApplicationTechnicalRequirement $r): bool => $r->status === TechnicalRequirementStatus::Ottenuto
            )->count(),

            'near_deadline' => $confermati->filter(
                fn (GrantApplicationTechnicalRequirement $r): bool => $r->pendingNearDeadline($scadenza)
            )->map(fn (GrantApplicationTechnicalRequirement $r): string => (string) $r->type?->name)
                ->values()->all(),

            'message' => $this->riassunto($requisiti->count(), $confermati->count(), $scadenza),
        ];
    }

    private function riassunto(int $totali, int $confermati, ?Carbon $scadenza): ?string
    {
        if ($totali === 0) {
            return 'Nessun titolo tecnico registrato. Attenzione: significa che nessuno ne ha '
                .'aperto uno, non che non ne serva nessuno — per l\'edilizia libera non serve, '
                .'per altri interventi sì.';
        }

        if ($confermati === 0) {
            return sprintf(
                '%d titol%s suggerit%s dalla tassonomia, nessuno confermato: un suggerimento '
                .'non è un requisito, e va valutato sull\'intervento.',
                $totali,
                $totali === 1 ? 'o' : 'i',
                $totali === 1 ? 'o' : 'i'
            );
        }

        return null;
    }
}
