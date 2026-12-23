<?php

namespace App\Services\Grants;

use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantRule;
use App\Models\GrantRuleOverride;
use App\Models\InvestmentPlanItem;
use Illuminate\Support\Collection;

/**
 * La bussola: dove siamo rispetto al piano, e cosa manca.
 *
 * Tre numeri distinti per ogni capitolo, e la distinzione è il punto:
 *
 * - **confermato**: spese che una persona ha verificato. È l'unico numero su
 *   cui si può contare.
 * - **in verifica**: spese caricate ma non ancora confermate. Si mostra a
 *   parte perché sapere che ci sono cambia la lettura: «siamo al 60%» e
 *   «siamo al 60% più un 15% in verifica» portano a decisioni diverse.
 * - **atteso**: quanto resta da fatturare sulle voci di piano. Un preventivo
 *   da 70.000 con una fattura da 20.000 non è una voce conclusa.
 *
 * Il residuo si calcola sul confermato: se includesse le spese in verifica,
 * una spesa poi scartata farebbe risultare speso un importo che non è
 * ammissibile.
 */
class CompassService
{
    public function __construct(private readonly GrantRuleEvaluator $rules) {}

    /**
     * Quadro completo per una pratica.
     *
     * @return array<string, mixed>
     */
    public function forApplication(GrantApplication $application): array
    {
        /*
         * Il bando si carica QUI, con le relazioni che servono, invece di
         * fidarsi di come l'ha caricato il chiamante.
         *
         * Un `load('program:id,name')` nel controller darebbe un modello con
         * due sole colonne, e ogni metodo che ne legge un'altra andrebbe in
         * errore. Caricarlo qui rende il calcolo indipendente dalla pagina
         * che lo richiede.
         */
        $program = $application->program()
            ->with(['expenseCategories', 'rules'])
            ->first();

        if ($program === null) {
            return $this->emptyCompass();
        }

        $planVersion = $application->planVersions()
            ->where('is_current', true)
            ->where('is_draft', false)
            ->with('items')
            ->first();

        $expenses = $application->expenses()->with('category')->get();

        $plannedByCategory = $planVersion?->totalsByCategory() ?? [];
        $confirmedByCategory = $this->sumByCategory($expenses, ExpenseStatus::counted());
        $pendingByCategory = $this->sumByCategory($expenses, ExpenseStatus::pending());
        $expectedByCategory = $this->expectedByCategory($planVersion->items ?? collect());

        // Le percentuali dei capitoli si calcolano sull'investimento totale:
        // il piano quando c'è, altrimenti ciò che è già confermato.
        $investment = 0.0;

        foreach (array_keys($plannedByCategory + $confirmedByCategory) as $categoryId) {
            $investment += max($plannedByCategory[$categoryId] ?? 0.0, $confirmedByCategory[$categoryId] ?? 0.0);
        }

        $categories = [];

        foreach ($program->expenseCategories as $category) {
            // I capitoli disattivati si mostrano solo se hanno movimenti:
            // nasconderli perderebbe spese già imputate.
            $id = (int) $category->id;

            $planned = $plannedByCategory[$id] ?? 0.0;
            $confirmed = $confirmedByCategory[$id] ?? 0.0;
            $pending = $pendingByCategory[$id] ?? 0.0;
            $expected = $expectedByCategory[$id] ?? 0.0;

            if (! $category->is_active && $planned === 0.0 && $confirmed === 0.0 && $pending === 0.0) {
                continue;
            }

            $limits = $category->limitsFor($investment);
            $projected = max($planned, $confirmed);

            $categories[] = [
                'id' => $id,
                'code' => $category->code,
                'name' => $category->name,
                'is_active' => $category->is_active,
                'planned' => round($planned, 2),
                'confirmed' => round($confirmed, 2),
                'pending' => round($pending, 2),
                'expected' => round($expected, 2),
                // Residuo rispetto al piano, sul CONFERMATO.
                'remaining' => round(max(0.0, $planned - $confirmed), 2),
                'progress_percent' => $planned > 0
                    ? round(min(100.0, ($confirmed / $planned) * 100), 1)
                    : null,
                'min_share_percent' => $category->min_share_percent,
                'max_share_percent' => $category->max_share_percent,
                'max_amount' => $category->max_amount,
                'threshold_group' => $category->threshold_group,
                'min_amount' => $category->min_amount,

                // Il più restrittivo fra percentuale e importo.
                'limit_min' => $limits['min'],
                'limit_max' => $limits['max'],
                'over_category_max' => $limits['max'] !== null && $confirmed > $limits['max'] + 0.005,
                'plan_over_max' => $limits['max'] !== null && $projected > $limits['max'] + 0.005,
                'plan_below_min' => $limits['min'] !== null && $projected < $limits['min'] - 0.005,
            ];
        }

        $totalPlanned = array_sum($plannedByCategory);
        $totalConfirmed = array_sum($confirmedByCategory);
        $totalPending = array_sum($pendingByCategory);
        $totalExpected = array_sum($expectedByCategory);

        // Le spese senza capitolo esistono: sono quelle appena importate. Non
        // si sommano nei capitoli, ma vanno dichiarate, altrimenti i totali
        // non quadrano e nessuno capisce perché.
        $unclassified = $expenses
            ->filter(fn (Expense $expense): bool => $expense->grant_expense_category_id === null
                && $expense->status !== ExpenseStatus::Scartata)
            ->sum(fn (Expense $expense): float => $expense->reportableAmount());

        /*
         * Le regole si verificano sul totale PROIETTATO, non sul confermato:
         * al 30% dell'investimento ogni quota minima risulterebbe violata, e
         * l'operatore si troverebbe allarmi rossi su una pratica che sta
         * andando bene. Il riferimento è il piano quando c'è.
         */
        $projectionByCategory = [];

        foreach (array_keys($plannedByCategory + $confirmedByCategory) as $categoryId) {
            $projectionByCategory[$categoryId] = max(
                $plannedByCategory[$categoryId] ?? 0.0,
                $confirmedByCategory[$categoryId] ?? 0.0
            );
        }

        $ruleResults = $this->rules->evaluate($program, $projectionByCategory);

        $referenceAmount = $application->referenceInvestmentAmount();

        return [
            'has_plan' => $planVersion !== null,
            'plan_version' => $planVersion === null ? null : [
                'id' => $planVersion->id,
                'version_number' => $planVersion->version_number,
                'kind_label' => $planVersion->kindLabel(),
            ],

            'totals' => [
                'planned' => round($totalPlanned, 2),
                'confirmed' => round($totalConfirmed, 2),
                'pending' => round($totalPending, 2),
                'expected' => round($totalExpected, 2),
                'remaining' => round(max(0.0, $totalPlanned - $totalConfirmed), 2),
                'unclassified' => round((float) $unclassified, 2),
                'progress_percent' => $totalPlanned > 0
                    ? round(min(100.0, ($totalConfirmed / $totalPlanned) * 100), 1)
                    : null,

                // L'importo dichiarato sulla pratica può non coincidere con la
                // somma del piano: lo si mostra per far notare lo scostamento
                // invece di sceglierne uno in silenzio.
                'application_reference' => $referenceAmount,
                'differs_from_application' => $referenceAmount !== null
                    && abs($referenceAmount - $totalPlanned) > 1.0,
            ],

            'categories' => $categories,
            'rules' => $ruleResults,
            'payments' => $this->paymentIssues($expenses),
            'plan_items' => $this->planItemProgress($planVersion->items ?? collect(), $expenses),
            'has_unvalidated_rules' => $program->hasUnvalidatedRules(),
        ];
    }

    /**
     * Gli stessi capitoli, su più pratiche insieme.
     *
     * Serve alla pagina d'insieme dei capitoli di spesa. Sta **qui** e non in
     * un servizio nuovo perché riusa gli stessi sommatori di
     * `forApplication()`: una seconda lettura degli stessi importi — «quali
     * stati contano», «quanto è rendicontabile di una fattura» — avrebbe
     * finito per dare due numeri diversi per la stessa domanda, e il primo a
     * notarlo sarebbe stato un cliente.
     *
     * I capitoli si raggruppano per **bando e capitolo**, non per codice:
     * «IMP» di due bandi diversi sono due cose diverse, e sommarle produrrebbe
     * un totale che non significa niente.
     *
     * @param  iterable<int, GrantApplication>  $applications
     * @return array<string, mixed>
     */
    public function chaptersAcross($applications): array
    {
        $righe = [];
        $praticheSenzaPiano = 0;
        $praticheContate = 0;
        $nonClassificato = 0.0;

        foreach ($applications as $application) {
            $praticheContate++;

            $program = $application->program()->with('expenseCategories')->first();

            if ($program === null) {
                continue;
            }

            $planVersion = $application->planVersions()
                ->where('is_current', true)
                ->where('is_draft', false)
                ->with('items')
                ->first();

            if ($planVersion === null) {
                $praticheSenzaPiano++;
            }

            $expenses = $application->expenses()->with('category')->get();

            $pianificato = $planVersion?->totalsByCategory() ?? [];
            $confermato = $this->sumByCategory($expenses, ExpenseStatus::counted());
            $inVerifica = $this->sumByCategory($expenses, ExpenseStatus::pending());
            $atteso = $this->expectedByCategory($planVersion->items ?? collect());

            $nonClassificato += (float) $expenses
                ->filter(fn (Expense $expense): bool => $expense->grant_expense_category_id === null
                    && $expense->status !== ExpenseStatus::Scartata)
                ->sum(fn (Expense $expense): float => $expense->reportableAmount());

            foreach ($program->expenseCategories as $category) {
                $id = (int) $category->id;

                $valori = [
                    'planned' => $pianificato[$id] ?? 0.0,
                    'confirmed' => $confermato[$id] ?? 0.0,
                    'pending' => $inVerifica[$id] ?? 0.0,
                    'expected' => $atteso[$id] ?? 0.0,
                ];

                if (array_sum($valori) === 0.0) {
                    // Un capitolo senza movimenti su nessuna pratica non è
                    // un'informazione: è una riga che allunga la pagina.
                    continue;
                }

                $chiave = $program->id.':'.$id;

                $righe[$chiave] ??= [
                    'program_id' => $program->id,
                    'program_name' => $program->name,
                    'category_id' => $id,
                    'code' => $category->code,
                    'name' => $category->name,
                    'planned' => 0.0,
                    'confirmed' => 0.0,
                    'pending' => 0.0,
                    'expected' => 0.0,
                    'applications' => 0,

                    /*
                     * Il tetto è PER PRATICA, quindi non si somma.
                     *
                     * Confrontare il tetto con il totale di dieci pratiche
                     * farebbe risultare sfondato un capitolo in cui nessuna
                     * singola pratica ha sforato. Si contano le pratiche che
                     * sforano, e si dice quante.
                     */
                    'max_amount_per_application' => $category->max_amount,
                    'over_cap_applications' => 0,
                ];

                $righe[$chiave]['planned'] += $valori['planned'];
                $righe[$chiave]['confirmed'] += $valori['confirmed'];
                $righe[$chiave]['pending'] += $valori['pending'];
                $righe[$chiave]['expected'] += $valori['expected'];
                $righe[$chiave]['applications']++;

                if ($category->max_amount !== null && $valori['confirmed'] > (float) $category->max_amount) {
                    $righe[$chiave]['over_cap_applications']++;
                }
            }
        }

        $righe = array_map(function (array $riga): array {
            foreach (['planned', 'confirmed', 'pending', 'expected'] as $campo) {
                $riga[$campo] = round((float) $riga[$campo], 2);
            }

            $riga['remaining'] = round(max(0.0, $riga['planned'] - $riga['confirmed']), 2);
            $riga['progress_percent'] = $riga['planned'] > 0
                ? round(min(100.0, ($riga['confirmed'] / $riga['planned']) * 100), 1)
                : null;

            return $riga;
        }, $righe);

        usort($righe, fn (array $a, array $b): int => $b['planned'] <=> $a['planned']);

        return [
            // `usort` ha già rinumerato: arriva al frontend come elenco e non
            // come oggetto con «bando:capitolo» per chiave.
            'chapters' => $righe,
            'totals' => [
                'planned' => round(array_sum(array_column($righe, 'planned')), 2),
                'confirmed' => round(array_sum(array_column($righe, 'confirmed')), 2),
                'pending' => round(array_sum(array_column($righe, 'pending')), 2),
                'expected' => round(array_sum(array_column($righe, 'expected')), 2),
                'unclassified' => round($nonClassificato, 2),
            ],
            'applications_counted' => $praticheContate,

            /*
             * Le pratiche senza piano si dichiarano.
             *
             * I loro importi pianificati non esistono, e senza questa riga il
             * totale sembrerebbe coprire tutte le pratiche: si leggerebbe «lo
             * studio ha pianificato un milione» quando metà delle pratiche non
             * ha ancora un piano.
             */
            'applications_without_plan' => $praticheSenzaPiano,
        ];
    }

    /**
     * Problemi sui pagamenti.
     *
     * Una fattura confermata ma non pagata non si rendiconta, e scoprirlo in
     * sede di SAL significa rifare il lavoro.
     *
     * @param  Collection<int, Expense>  $expenses
     * @return array<string, mixed>
     */
    private function paymentIssues($expenses): array
    {
        $unpaid = [];
        $withoutReference = [];

        foreach ($expenses as $expense) {
            if ($expense->status === ExpenseStatus::Scartata) {
                continue;
            }

            $expense->loadMissing(['payments', 'supplier']);

            if (! $expense->isFullyPaid()) {
                $unpaid[] = [
                    'expense_id' => $expense->id,
                    'invoice_number' => $expense->invoice_number,
                    'supplier_name' => $expense->supplier?->name,
                    'total_amount' => $expense->total_amount,
                    'paid_amount' => round($expense->totalPaid(), 2),
                    'missing_amount' => round(max(0.0, $expense->total_amount - $expense->totalPaid()), 2),
                ];
            }

            if ($expense->paymentsWithoutGrantReference() > 0) {
                $withoutReference[] = [
                    'expense_id' => $expense->id,
                    'invoice_number' => $expense->invoice_number,
                    'count' => $expense->paymentsWithoutGrantReference(),
                ];
            }
        }

        return [
            'unpaid' => $unpaid,
            'without_grant_reference' => $withoutReference,
        ];
    }

    /**
     * Avanzamento per singola voce di piano, con le fatture attese.
     *
     * Esempio: preventivo da 70.000 € → arriva la prima fattura da 20.000 € →
     * il sistema sa che ne mancano 50.000 e li mostra come attesi.
     *
     * @param  Collection<int, InvestmentPlanItem>  $items
     * @param  Collection<int, Expense>  $expenses
     * @return array<int, array<string, mixed>>
     */
    private function planItemProgress($items, $expenses): array
    {
        $rows = [];

        foreach ($items as $item) {
            $linked = $expenses->where('investment_plan_item_id', $item->id)
                ->where('status', '!=', ExpenseStatus::Scartata);

            $invoiced = (float) $linked->sum('taxable_amount');
            $remaining = max(0.0, (float) $item->planned_amount - $invoiced);

            $item->loadMissing(['category', 'supplier']);

            // Fornitore diverso dal previsto: avviso informativo, non blocco.
            // Il criterio di rendicontazione è il capitolo, il fornitore è
            // un'informazione di controllo.
            $differentSupplier = [];

            if ($item->supplier_id !== null) {
                foreach ($linked as $expense) {
                    if (
                        $expense->supplier_id !== null
                        && (int) $expense->supplier_id !== (int) $item->supplier_id
                    ) {
                        $expense->loadMissing('supplier');
                        $differentSupplier[] = $expense->supplier->name ?? 'fornitore non indicato';
                    }
                }
            }

            $rows[] = [
                'id' => $item->id,
                'category_code' => $item->category?->code,
                'category_name' => $item->category?->name,
                'description' => $item->description,
                'planned_amount' => round((float) $item->planned_amount, 2),
                'invoiced_amount' => round($invoiced, 2),
                'remaining_amount' => round($remaining, 2),
                'expected_invoice_date' => $item->expected_invoice_date?->toDateString(),
                'planned_supplier_name' => $item->supplier?->name,
                'different_suppliers' => array_values(array_unique($differentSupplier)),
                'invoice_count' => $linked->count(),
            ];
        }

        return $rows;
    }

    /**
     * Somma degli importi rendicontabili per capitolo, per certi stati.
     *
     * @param  Collection<int, Expense>  $expenses
     * @param  array<int, ExpenseStatus>  $statuses
     * @return array<int, float>
     */
    private function sumByCategory($expenses, array $statuses): array
    {
        $totals = [];

        foreach ($expenses as $expense) {
            if (! in_array($expense->status, $statuses, true)) {
                continue;
            }

            $categoryId = $expense->grant_expense_category_id;

            if ($categoryId === null) {
                continue;
            }

            $totals[(int) $categoryId] = ($totals[(int) $categoryId] ?? 0.0)
                + $expense->reportableAmount();
        }

        return $totals;
    }

    /**
     * Fatture attese per capitolo, dalle voci di piano non ancora coperte.
     *
     * @param  Collection<int, InvestmentPlanItem>  $items
     * @return array<int, float>
     */
    private function expectedByCategory($items): array
    {
        $totals = [];

        foreach ($items as $item) {
            $categoryId = (int) $item->grant_expense_category_id;
            $totals[$categoryId] = ($totals[$categoryId] ?? 0.0) + $item->remainingToInvoice();
        }

        return $totals;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyCompass(): array
    {
        return [
            'has_plan' => false,
            'plan_version' => null,
            'totals' => [
                'planned' => 0.0,
                'confirmed' => 0.0,
                'pending' => 0.0,
                'expected' => 0.0,
                'remaining' => 0.0,
                'unclassified' => 0.0,
                'progress_percent' => null,
                'application_reference' => null,
                'differs_from_application' => false,
            ],
            'categories' => [],
            'rules' => [],
            'payments' => ['unpaid' => [], 'without_grant_reference' => []],
            'plan_items' => [],
            'has_unvalidated_rules' => false,
        ];
    }

    /**
     * Regole bloccanti non rispettate.
     *
     * Usato dalla state machine per impedire il passaggio a rendicontazione
     * con una quota minima violata.
     *
     * @return array<int, string>
     */
    public function blockingViolations(GrantApplication $application): array
    {
        return array_values(array_map(
            fn (array $block): string => $block['text'],
            array_filter($this->violatedBlocks($application), fn (array $block): bool => $block['override'] === null)
        ));
    }

    /**
     * Le regole impostate su «Blocco» e violate, anche quelle già superate.
     *
     * Un superamento vale per la regola e per lo sforamento di quando è stato
     * dato: se il bando cambia quei numeri o lo sforamento cresce, il blocco
     * torna ({@see GrantRuleOverride::covers()}).
     *
     * @return array<int, array{rule_id: int, text: string, gap: float|null, override: GrantRuleOverride|null}>
     */
    public function violatedBlocks(GrantApplication $application): array
    {
        $rules = $this->forApplication($application)['rules'];
        $blocks = array_filter($rules, fn (array $rule): bool => ! $rule['satisfied'] && $rule['blocks_progress']);

        if ($blocks === []) {
            return [];
        }

        $overrides = $application->ruleOverrides()->whereNull('revoked_at')->with('user:id,name')->get();
        $models = GrantRule::query()->whereIn('id', array_column($blocks, 'rule_id'))->get()->keyBy('id');

        return array_values(array_map(fn (array $rule): array => [
            'rule_id' => (int) $rule['rule_id'],
            'text' => trim($rule['message'].' '.(string) $rule['detail']),
            'gap' => $rule['gap'],
            'override' => $overrides->first(
                fn (GrantRuleOverride $o): bool => (int) $o->grant_rule_id === (int) $rule['rule_id']
                    && $models->has($rule['rule_id'])
                    && $o->covers($models->get($rule['rule_id']), $rule['gap'])
            ),
        ], $blocks));
    }

    /**
     * Capitoli ordinati per urgenza: prima quelli che violano una quota.
     *
     * @return array<int, array<string, mixed>>
     */
    public function categoriesNeedingAttention(GrantApplication $application): array
    {
        $compass = $this->forApplication($application);

        return array_values(array_filter(
            $compass['categories'],
            fn (array $category): bool => $category['over_category_max']
                || ($category['planned'] > 0 && $category['confirmed'] > $category['planned'])
        ));
    }
}
