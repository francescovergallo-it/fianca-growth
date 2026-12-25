<?php

namespace App\Services\Grants;

use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantReport;
use App\Models\InvestmentPlanVersion;
use App\Models\Procurement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Previsto, ammesso, impegnato, pagato, rendicontato, disponibile.
 *
 * - previsto: il piano vigente;
 * - ammesso: il piano ammesso dall'ente, se è stato registrato;
 * - impegnato: i contratti, più le fatture che li superano o che non hanno un
 *   contratto;
 * - pagato: la parte di spesa coperta da pagamenti verificati, senza IVA;
 * - rendicontato: quanto è già in un SAL inviato;
 * - disponibile: previsto meno impegnato. Negativo se si è andati oltre.
 */
class SpendingSummary
{
    /**
     * @return array{categories: list<array<string, mixed>>, totals: array<string, float|null>, unclassified: float, has_plan: bool}
     */
    public function forApplication(GrantApplication $application): array
    {
        $current = $this->currentPlan($application);
        $planned = $current?->totalsByCategory() ?? [];
        $admittedPlan = $application->planVersions()->where('is_draft', false)
            ->where('kind', InvestmentPlanVersion::KIND_ADMITTED)->reorder()->orderByDesc('version_number')->with('items')->first();
        $admitted = $admittedPlan?->totalsByCategory() ?? [];

        $expenses = $this->activeExpenses($application);
        $committed = $this->committedByCategory($application, $expenses);
        $paid = [];

        foreach ($expenses as $expense) {
            $this->add($paid, $expense->grant_expense_category_id, $this->paidShare($expense));
        }

        $reported = $this->reportedByCategory($application);
        $rows = [];

        foreach ($application->program?->expenseCategories()->orderBy('sort_order')->get() ?? [] as $category) {
            $id = (int) $category->id;
            $row = [
                'id' => $id,
                'code' => $category->code,
                'name' => $category->name,
                'planned' => round($planned[$id] ?? 0.0, 2),
                'admitted' => $admittedPlan === null ? null : round($admitted[$id] ?? 0.0, 2),
                'committed' => round($committed[$id] ?? 0.0, 2),
                'paid' => round($paid[$id] ?? 0.0, 2),
                'reported' => round($reported[$id] ?? 0.0, 2),
            ];

            // Un capitolo senza movimenti allunga solo la tabella.
            if (array_filter(array_slice($row, 3)) === []) {
                continue;
            }

            $rows[] = [...$row, 'available' => $current === null ? null : round($row['planned'] - $row['committed'], 2)];
        }

        $limit = $this->totalLimit($application, $current);
        $committedTotal = round(array_sum($committed), 2);

        return [
            'categories' => $rows,
            'totals' => [
                'planned' => round(array_sum($planned), 2),
                'admitted' => $admittedPlan === null ? $application->admitted_investment_amount : round(array_sum($admitted), 2),
                'committed' => $committedTotal,
                'paid' => round(array_sum($paid), 2),
                'reported' => round(array_sum($reported), 2),
                'available' => $limit === null ? null : round($limit['amount'] - $committedTotal, 2),
            ],
            // Dentro i totali, ma in nessuna riga: va detto o i conti non tornano.
            'unclassified' => round($committed[0] ?? 0.0, 2),
            'has_plan' => $current !== null,
        ];
    }

    public function currentPlan(GrantApplication $application): ?InvestmentPlanVersion
    {
        return $application->planVersions()->where('is_current', true)->where('is_draft', false)->with('items.category')->first();
    }

    /**
     * Il tetto complessivo: il piano vigente, o l'investimento ammesso se
     * l'ente ha ammesso di meno e il piano non è ancora stato aggiornato.
     *
     * @return array{amount: float, label: string}|null
     */
    public function totalLimit(GrantApplication $application, ?InvestmentPlanVersion $plan): ?array
    {
        $admitted = $application->admitted_investment_amount;

        if ($plan === null) {
            return $admitted === null ? null : ['amount' => $admitted, 'label' => 'Investimento ammesso'];
        }

        return $plan->kind === InvestmentPlanVersion::KIND_SUBMITTED && $admitted !== null && $admitted < $plan->totalPlanned()
            ? ['amount' => $admitted, 'label' => 'Investimento ammesso']
            : ['amount' => $plan->totalPlanned(), 'label' => 'Totale del piano'];
    }

    /**
     * Le spese non scartate, con quello che serve ai conti.
     *
     * @return Collection<int, Expense>
     */
    public function activeExpenses(GrantApplication $application): Collection
    {
        return $application->expenses()->where('status', '!=', ExpenseStatus::Scartata->value)->with('payments')->get()->toBase();
    }

    /**
     * Le fatture valgono nel loro capitolo; di un contratto si aggiunge solo
     * la parte non ancora fatturata, nel capitolo della sua voce di piano.
     * La chiave 0 raccoglie ciò che non ha un capitolo.
     *
     * @param  Collection<int, Expense>  $expenses
     * @return array<int, float>
     */
    public function committedByCategory(GrantApplication $application, Collection $expenses): array
    {
        $totals = [];

        foreach ($expenses as $expense) {
            $this->add($totals, $expense->grant_expense_category_id, $expense->reportableAmount());
        }

        foreach ($this->openCommitments($application, $expenses) as $row) {
            $this->add($totals, $row['category_id'], $row['amount']);
        }

        return $totals;
    }

    /**
     * Quanto resta da fatturare sui contratti registrati.
     *
     * @param  Collection<int, Expense>  $expenses
     * @return list<array{category_id: int|null, plan_item_id: int|null, amount: float}>
     */
    public function openCommitments(GrantApplication $application, Collection $expenses): array
    {
        $rows = [];

        foreach (Procurement::query()->where('grant_application_id', $application->id)->whereNotNull('contract_amount')->with('planItem')->get() as $procurement) {
            $open = (float) $procurement->contract_amount - (float) $expenses->where('procurement_id', $procurement->id)->sum('taxable_amount');

            if ($open > 0.005) {
                $rows[] = [
                    'category_id' => $procurement->planItem?->grant_expense_category_id,
                    'plan_item_id' => $procurement->investment_plan_item_id,
                    'amount' => $open,
                ];
            }
        }

        return $rows;
    }

    /** Il bonifico comprende l'IVA, la spesa no: si prende la quota pagata. */
    public function paidShare(Expense $expense): float
    {
        return match (true) {
            $expense->isFullyPaid() => $expense->reportableAmount(),
            $expense->total_amount > 0 => $expense->reportableAmount() * min(1.0, $expense->totalPaid() / $expense->total_amount),
            default => 0.0,
        };
    }

    /**
     * @return array<int, float>
     */
    private function reportedByCategory(GrantApplication $application): array
    {
        return DB::table('grant_report_expenses')
            ->join('grant_reports', 'grant_reports.id', '=', 'grant_report_expenses.grant_report_id')
            ->join('expenses', 'expenses.id', '=', 'grant_report_expenses.expense_id')
            ->where('grant_reports.grant_application_id', $application->id)
            ->where('grant_reports.status', GrantReport::STATUS_SUBMITTED)
            ->groupBy('expenses.grant_expense_category_id')
            ->selectRaw('expenses.grant_expense_category_id as category_id, sum(grant_report_expenses.reported_amount) as total')
            ->pluck('total', 'category_id')
            ->mapWithKeys(fn (mixed $total, mixed $id): array => [(int) $id => (float) $total])
            ->all();
    }

    /**
     * @param  array<int, float>  $totals
     */
    private function add(array &$totals, ?int $categoryId, float $amount): void
    {
        $totals[(int) $categoryId] = ($totals[(int) $categoryId] ?? 0.0) + $amount;
    }
}
