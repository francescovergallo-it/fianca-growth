<?php

namespace App\Services\Grants;

use App\Enums\SpendingConstraint;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanItem;
use App\Models\ToleranceRule;
use Illuminate\Support\Collection;

/**
 * «Cosa succede se»: la simulazione di una variazione, senza salvare niente.
 *
 * Riproduce il caso della riunione: 180.000 previsti di scaffalature, 170.000
 * spesi, 10.000 da destinare a vetrate divisorie — che rientrano nelle opere
 * murarie, categoria che molti bandi limitano come peso sul totale.
 *
 * Perché non salva
 * ----------------
 * È una domanda, non una decisione. Il risultato è **un consiglio da
 * sottoporre a verifica**, e trasformarlo in una modifica del piano
 * significherebbe cambiare il riferimento del controllo su una simulazione:
 * il piano non sarebbe più né quello presentato né quello approvato.
 *
 * Le quattro risposte
 * -------------------
 * 1. **le quote cambiano così**, e queste regole del bando si violano;
 * 2. la destinazione è **ammissibile** su questo bando? (dal censimento);
 * 3. serve una **richiesta formale**? (dal vincolo di spesa);
 * 4. nascono **titoli tecnici**? (dalla sottocategoria di destinazione).
 *
 * E una proposta: le categorie con capienza, se quella scelta non va.
 *
 * Cosa NON fa
 * -----------
 * Non decide l'ammissibilità e non apre pratiche edilizie. Quando il censimento
 * non ha una risposta, la simulazione dice **«non si sa»** invece di assumere
 * un sì: una variazione proposta su una voce che il bando non copre si scopre
 * in istruttoria, quando l'acquisto è già stato fatto.
 */
class VariationSimulator
{
    public function __construct(
        private readonly GrantRuleEvaluator $rules,
        private readonly ExpenseTaxonomyService $taxonomy,
    ) {}

    /**
     * Simula lo spostamento di un importo verso un'altra destinazione.
     *
     * @return array<string, mixed>
     */
    public function simulate(
        GrantApplication $pratica,
        InvestmentPlanItem $origine,
        float $importo,
        ?GrantExpenseCategory $capitoloDestinazione = null,
        ?ExpenseTaxonomySubcategory $sottoDestinazione = null,
    ): array {
        $programma = $pratica->program;

        if ($programma === null) {
            return [
                'ok' => false,
                'message' => 'La pratica non è collegata a un bando: senza, non c\'è nessuna '
                    .'regola da verificare.',
            ];
        }

        $versione = $origine->version;

        if ($versione === null) {
            return [
                'ok' => false,
                'message' => 'La voce non appartiene a nessuna versione di piano.',
            ];
        }

        /** @var Collection<int, InvestmentPlanItem> $voci */
        $voci = $versione->items()->with('category')->get();

        $capitoloOrigine = $origine->grant_expense_category_id;
        $capitoloArrivo = $capitoloDestinazione === null
            ? $capitoloOrigine
            : $capitoloDestinazione->id;

        // --- 1. Le quote, prima e dopo ---
        $primaPerCapitolo = [];

        foreach ($voci as $voce) {
            $id = (int) $voce->grant_expense_category_id;
            $primaPerCapitolo[$id] = ($primaPerCapitolo[$id] ?? 0) + (float) $voce->planned_amount;
        }

        $dopoPerCapitolo = $primaPerCapitolo;
        $dopoPerCapitolo[$capitoloOrigine] = ($dopoPerCapitolo[$capitoloOrigine] ?? 0) - $importo;
        $dopoPerCapitolo[$capitoloArrivo] = ($dopoPerCapitolo[$capitoloArrivo] ?? 0) + $importo;

        /*
         * Lo spostamento non può superare quello che c'è sulla voce.
         *
         * Senza il controllo la simulazione mostrerebbe un capitolo con un
         * importo negativo, e il totale resterebbe giusto: il piano
         * sembrerebbe coerente mentre una voce è stata svuotata oltre il
         * fondo.
         */
        $disponibile = (float) $origine->planned_amount;
        $eccede = $importo > $disponibile + 0.009;

        $primaRegole = $this->rules->evaluate($programma, $primaPerCapitolo);
        $dopoRegole = $this->rules->evaluate($programma, $dopoPerCapitolo);

        $nuoveViolazioni = $this->nuoveViolazioni($primaRegole, $dopoRegole);

        // --- 2. L'ammissibilità della destinazione ---
        $ammissibilita = $sottoDestinazione === null
            ? null
            : $this->taxonomy->eligibility((int) $programma->id, $sottoDestinazione);

        // --- 3. Serve una richiesta formale? ---
        $richiesta = $this->richiestaNecessaria(
            $programma->spending_constraint,
            (int) $capitoloOrigine,
            (int) $capitoloArrivo
        );

        // --- 4. I titoli tecnici che nascerebbero ---
        $titoli = $sottoDestinazione?->potentialTechnicalRequirements() ?? [];

        return [
            'ok' => true,
            'amount' => round($importo, 2),
            'exceeds_source' => $eccede,
            'source' => [
                'item_id' => $origine->id,
                'description' => $origine->description,
                'category' => $origine->category?->label(),
                'planned_amount' => (float) $origine->planned_amount,
                'available' => round($disponibile, 2),
            ],
            'destination' => [
                'category' => $capitoloDestinazione === null
                    ? $origine->category?->label()
                    : $capitoloDestinazione->label(),
                'category_id' => $capitoloArrivo,
                'subcategory' => $sottoDestinazione?->name,
                'eligibility' => $ammissibilita,
            ],

            'shares' => $this->quote($programma, $primaPerCapitolo, $dopoPerCapitolo),

            'rules_before' => $primaRegole,
            'rules_after' => $dopoRegole,
            'new_violations' => $nuoveViolazioni,

            'formal_request' => $richiesta,
            'technical_requirements' => $titoli,

            /*
             * Le alternative si propongono solo se qualcosa non va.
             *
             * Proporle sempre trasformerebbe un «si può fare» in una scelta
             * fra opzioni, e chi legge si convincerebbe di dover decidere
             * qualcosa.
             */
            'alternatives' => ($nuoveViolazioni !== [] || ($ammissibilita['status'] ?? null) === 'not_eligible')
                ? $this->alternative($programma, $dopoPerCapitolo, $importo, (int) $capitoloArrivo)
                : [],

            'summary' => $this->riassunto(
                $eccede,
                $nuoveViolazioni,
                $ammissibilita,
                $richiesta,
                $titoli
            ),
        ];
    }

    /**
     * Le regole violate DOPO che non lo erano prima.
     *
     * Il confronto è il punto: un bando già fuori regola prima dello
     * spostamento resterebbe fuori regola comunque, e attribuire quella
     * violazione alla variazione farebbe scartare una proposta innocente —
     * oppure, peggio, farebbe cercare la causa nel posto sbagliato.
     *
     * @param  array<int, array<string, mixed>>  $prima
     * @param  array<int, array<string, mixed>>  $dopo
     * @return array<int, array<string, mixed>>
     */
    private function nuoveViolazioni(array $prima, array $dopo): array
    {
        $violatePrima = [];

        foreach ($prima as $riga) {
            if ($this->violata($riga)) {
                $violatePrima[$this->chiaveRegola($riga)] = true;
            }
        }

        $nuove = [];

        foreach ($dopo as $riga) {
            if (! $this->violata($riga)) {
                continue;
            }

            $chiave = $this->chiaveRegola($riga);

            if (isset($violatePrima[$chiave])) {
                continue;
            }

            $nuove[] = $riga;
        }

        return $nuove;
    }

    /**
     * Questa regola risulta violata?
     *
     * La chiave e' `satisfied`, non `passed`: guardare la chiave sbagliata
     * avrebbe reso ogni regola «rispettata» e il simulatore non avrebbe mai
     * segnalato niente - una funzione che risponde sempre «si puo' fare».
     *
     * Una regola NON VALUTATA (manca il suo parametro nel catalogo) non conta
     * come violata: non si sa. Il valutatore la segnala per conto suo, e
     * contarla qui farebbe scartare variazioni per un buco nel catalogo del
     * bando.
     *
     * @param  array<string, mixed>  $riga
     */
    private function violata(array $riga): bool
    {
        if (($riga['not_evaluated'] ?? false) === true) {
            return false;
        }

        return ($riga['satisfied'] ?? true) === false;
    }

    /**
     * @param  array<string, mixed>  $riga
     */
    private function chiaveRegola(array $riga): string
    {
        return (string) ($riga['rule_id'] ?? $riga['id'] ?? ($riga['label'] ?? '').($riga['type'] ?? ''));
    }

    /**
     * Le quote per capitolo, prima e dopo, con la differenza.
     *
     * @param  array<int, float>  $prima
     * @param  array<int, float>  $dopo
     * @return array<int, array<string, mixed>>
     */
    private function quote(GrantProgram $programma, array $prima, array $dopo): array
    {
        $totalePrima = array_sum($prima);
        $totaleDopo = array_sum($dopo);

        $capitoli = $programma->expenseCategories->keyBy('id');
        $righe = [];

        foreach (array_keys($prima + $dopo) as $id) {
            $importoPrima = (float) ($prima[$id] ?? 0);
            $importoDopo = (float) ($dopo[$id] ?? 0);

            if (abs($importoPrima) < 0.005 && abs($importoDopo) < 0.005) {
                continue;
            }

            $massimo = $capitoli->get($id)?->limitsFor($totaleDopo)['max'];

            $righe[] = [
                'category_id' => (int) $id,
                'category' => (string) ($capitoli->get($id)?->label() ?: '—'),
                'before' => round($importoPrima, 2),
                'after' => round($importoDopo, 2),
                'delta' => round($importoDopo - $importoPrima, 2),
                'share_before' => $totalePrima > 0 ? round($importoPrima / $totalePrima * 100, 2) : null,
                'share_after' => $totaleDopo > 0 ? round($importoDopo / $totaleDopo * 100, 2) : null,
                'max_share_percent' => $capitoli->get($id)?->max_share_percent,
                'limit_max' => $massimo,
                'over_by' => $massimo !== null && $importoDopo > $massimo + 0.005 ? round($importoDopo - $massimo, 2) : null,
            ];
        }

        return $righe;
    }

    /**
     * Serve una richiesta formale?
     *
     * Due casi la rendono necessaria, e il secondo **sempre**:
     *
     * - il bando lega la spesa al bene del preventivo: qualunque cambio;
     * - lo spostamento è **fra capitoli diversi**: in ogni tipo di bando,
     *   perché cambia le quote su cui l'ente ha deliberato.
     *
     * @return array<string, mixed>
     */
    private function richiestaNecessaria(
        SpendingConstraint $vincolo,
        int $capitoloOrigine,
        int $capitoloArrivo,
    ): array {
        $cambioCapitolo = $capitoloOrigine !== $capitoloArrivo;

        if ($cambioCapitolo) {
            return [
                'required' => true,
                'reason' => 'Lo spostamento è fra capitoli di spesa diversi: è sempre una '
                    .'modifica rigida, perché cambia le quote su cui l\'ente ha deliberato.',
                'constraint' => $vincolo->value,
            ];
        }

        if ($vincolo === SpendingConstraint::CategoriaEPreventivo) {
            return [
                'required' => true,
                'reason' => 'Il bando ammette la variazione dentro la stessa categoria, ma la spesa '
                    .'resta legata al preventivo: il cambio del bene va chiesto, con il nuovo preventivo.',
                'constraint' => $vincolo->value,
            ];
        }

        if ($vincolo->requiresRequestForItemChange()) {
            return [
                'required' => true,
                'reason' => sprintf(
                    'Il bando è «%s»: anche dentro la stessa categoria, il cambio del bene '
                    .'richiede una richiesta formale.',
                    $vincolo->label()
                ),
                'constraint' => $vincolo->value,
            ];
        }

        return [
            'required' => false,
            'reason' => sprintf(
                'Il bando è «%s» e lo spostamento resta nella stessa categoria: non serve una '
                .'richiesta formale. Resta da verificare l\'ammissibilità della voce di '
                .'destinazione.',
                $vincolo->label()
            ),
            'constraint' => $vincolo->value,
        ];
    }

    /**
     * Le categorie dove l'importo starebbe senza violare il peso massimo.
     *
     * Nel caso della riunione: se le opere murarie sono al limite, propone gli
     * arredi — che nel piano erano vuoti.
     *
     * @param  array<int, float>  $dopo
     * @return array<int, array<string, mixed>>
     */
    private function alternative(
        GrantProgram $programma,
        array $dopo,
        float $importo,
        int $capitoloScartato,
    ): array {
        $alternative = [];

        foreach ($programma->expenseCategories as $capitolo) {
            if ((int) $capitolo->id === $capitoloScartato || ! $capitolo->is_active) {
                continue;
            }

            $prova = $dopo;
            $prova[$capitoloScartato] = ($prova[$capitoloScartato] ?? 0) - $importo;
            $prova[(int) $capitolo->id] = ($prova[(int) $capitolo->id] ?? 0) + $importo;

            $esito = $this->rules->evaluate($programma, $prova);

            $violazioni = array_filter($esito, fn (array $r): bool => $this->violata($r));

            if ($violazioni !== []) {
                continue;
            }

            $alternative[] = [
                'category_id' => (int) $capitolo->id,
                'category' => $capitolo->label(),
                'current_amount' => round((float) ($dopo[(int) $capitolo->id] ?? 0), 2),

                /*
                 * «Vuota nel piano» è un'informazione utile, non un merito.
                 *
                 * Una categoria vuota ha capienza per definizione, ma può
                 * essere vuota perché quel bene non serve all'azienda: la
                 * proposta resta un consiglio da verificare.
                 */
                'empty_in_plan' => abs((float) ($dopo[(int) $capitolo->id] ?? 0)) < 0.005,
            ];
        }

        return $alternative;
    }

    /**
     * @param  array<int, array<string, mixed>>  $violazioni
     * @param  array<string, mixed>|null  $ammissibilita
     * @param  array<string, mixed>  $richiesta
     * @param  array<int, string>  $titoli
     */
    private function riassunto(
        bool $eccede,
        array $violazioni,
        ?array $ammissibilita,
        array $richiesta,
        array $titoli,
    ): string {
        $frasi = [];

        if ($eccede) {
            $frasi[] = 'L\'importo da spostare è maggiore di quello previsto sulla voce di '
                .'origine: la simulazione mostra un capitolo svuotato oltre il fondo.';
        }

        if ($violazioni !== []) {
            $frasi[] = sprintf(
                'Lo spostamento farebbe violare %d regol%s del bando che prima erano rispettate.',
                count($violazioni),
                count($violazioni) === 1 ? 'a' : 'e'
            );
        } else {
            $frasi[] = 'Nessuna regola del bando passerebbe da rispettata a violata.';
        }

        if ($ammissibilita !== null) {
            $frasi[] = match ($ammissibilita['status']) {
                'eligible' => 'La voce di destinazione è registrata come ammissibile su questo bando.',
                'not_eligible' => 'ATTENZIONE: la voce di destinazione è registrata come NON '
                    .'ammissibile su questo bando.',
                default => 'L\'ammissibilità della voce di destinazione non è registrata: va '
                    .'letta nell\'Avviso. «Non registrata» non vuol dire «ammissibile».',
            };
        }

        $frasi[] = $richiesta['required']
            ? 'Serve una richiesta di variazione formale.'
            : 'Non serve una richiesta formale.';

        if ($titoli !== []) {
            $frasi[] = sprintf(
                'La voce di destinazione potrebbe far nascere: %s. È una possibilità da '
                .'valutare sull\'intervento, non un obbligo.',
                implode(', ', $titoli)
            );
        }

        return implode(' ', $frasi);
    }

    // ------------------------------------------------------------------
    // Le tolleranze
    // ------------------------------------------------------------------

    /**
     * La tolleranza che si applica a una voce, e perché quella.
     *
     * L'ordine è per specificità: bando + sottocategoria, poi bando, poi
     * sottocategoria, poi categoria, poi la riga generale. Senza un ordine, la
     * tolleranza applicata dipenderebbe da quale riga il database restituisce
     * prima — e cambierebbe senza che nessuno abbia cambiato niente.
     *
     * @return array<string, mixed>
     */
    public function toleranceFor(
        ?int $grantProgramId,
        ?ExpenseTaxonomySubcategory $sotto,
    ): array {
        $righe = ToleranceRule::query()
            ->active()
            ->where(function ($q) use ($grantProgramId): void {
                $q->whereNull('grant_program_id');

                if ($grantProgramId !== null) {
                    $q->orWhere('grant_program_id', $grantProgramId);
                }
            })
            ->where(function ($q) use ($sotto): void {
                $q->whereNull('expense_taxonomy_category_id')
                    ->whereNull('expense_taxonomy_subcategory_id');

                if ($sotto !== null) {
                    $q->orWhere('expense_taxonomy_subcategory_id', $sotto->id)
                        ->orWhere('expense_taxonomy_category_id', $sotto->expense_taxonomy_category_id);
                }
            })
            ->get()
            ->sortByDesc(fn (ToleranceRule $r): int => $r->specificity());

        $scelta = $righe->first();

        if ($scelta === null) {
            /*
             * Nessuna riga: ogni scostamento è rilevante.
             *
             * E lo si dice, perché è una scelta e non una mancanza: una
             * soglia inventata farebbe passare in silenzio differenze che
             * nessuno ha accettato.
             */
            return [
                'rule_id' => null,
                'describe' => 'Nessuna tolleranza impostata: ogni scostamento è rilevante.',
                'severity' => 'warning',
                'amount_threshold' => null,
                'percent_threshold' => null,
            ];
        }

        return [
            'rule_id' => $scelta->id,
            'describe' => $scelta->describe(),
            'severity' => $scelta->severity->value,
            'amount_threshold' => $scelta->amount_threshold,
            'percent_threshold' => $scelta->percent_threshold,
            'scope' => [
                'program' => $scelta->grant_program_id,
                'category' => $scelta->expense_taxonomy_category_id,
                'subcategory' => $scelta->expense_taxonomy_subcategory_id,
            ],
        ];
    }

    /**
     * Confronta due importi con la tolleranza che si applica.
     *
     * @return array<string, mixed>
     */
    public function compare(
        float $atteso,
        float $effettivo,
        ?int $grantProgramId,
        ?ExpenseTaxonomySubcategory $sotto,
    ): array {
        $tolleranza = $this->toleranceFor($grantProgramId, $sotto);

        $scostamento = round($effettivo - $atteso, 2);

        if (abs($scostamento) < 0.005) {
            return [
                'status' => 'corrispondente',
                'delta' => 0.0,
                'tolerance' => $tolleranza,
                'message' => null,
            ];
        }

        $riga = $tolleranza['rule_id'] === null
            ? null
            : ToleranceRule::query()->find($tolleranza['rule_id']);

        $dentro = $riga !== null && $riga->accepts($atteso, $effettivo);

        return [
            'status' => $dentro ? 'entro_tolleranza' : 'scostamento_rilevante',
            'delta' => $scostamento,
            'tolerance' => $tolleranza,
            'message' => $dentro
                ? sprintf(
                    'Scostamento di %s €, entro la tolleranza (%s).',
                    number_format(abs($scostamento), 2, ',', '.'),
                    $tolleranza['describe']
                )
                : sprintf(
                    'Scostamento di %s €: rilevante. %s',
                    number_format(abs($scostamento), 2, ',', '.'),
                    $tolleranza['describe']
                ),
        ];
    }
}
