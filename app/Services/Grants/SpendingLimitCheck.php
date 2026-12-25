<?php

namespace App\Services\Grants;

use App\Enums\GrantRuleType;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\InvestmentPlanItem;
use App\Models\InvestmentPlanVersion;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Che cosa non torna, detto prima di salvare.
 *
 * Ogni avviso porta limite, valore e differenza. Avvisa e basta: una spesa che
 * sfora esiste lo stesso, e impedirne la registrazione la nasconderebbe.
 *
 * @phpstan-type Notice array{key: string, title: string, text: string, limit: float|null, value: float|null, difference: float|null}
 */
class SpendingLimitCheck
{
    private const MAXIMUMS = [GrantRuleType::MaxShare, GrantRuleType::MaxAmount, GrantRuleType::MaxTotal];

    public function __construct(
        private readonly SpendingSummary $summary,
        private readonly GrantRuleEvaluator $rules,
        private readonly IncentiveEffectChecker $incentive,
        private readonly InvoiceCodeCheck $codes,
        private readonly PaymentProofService $proofs,
    ) {}

    /**
     * Una spesa com'è scritta nel modulo, non ancora salvata.
     *
     * @return list<Notice>
     */
    public function expense(GrantApplication $application, Expense $expense): array
    {
        $others = $this->summary->activeExpenses($application)->where('id', '!=', $expense->id);

        return [
            ...$this->limits(
                $application,
                $expense->reportableAmount(),
                $expense->grant_expense_category_id,
                $expense->investment_plan_item_id,
                $others,
                [],
            ),
            ...$this->dates($application, $expense),
            ...array_map(fn (array $problem): array => $this->notice('codice:'.$problem['code'], $problem['code'], $problem['text']), $this->codes->problems($expense, $application)),
        ];
    }

    /**
     * Le fatture che il cliente sta per inviare, insieme: limiti e date.
     * CUP e CIG no, quelli li controlla lo studio.
     *
     * @param  list<Carbon>  $dates
     * @return list<string>
     */
    public function beforeUpload(GrantApplication $application, float $amount, ?int $categoryId, array $dates): array
    {
        $notices = $this->limits($application, $amount, $categoryId, null, $this->summary->activeExpenses($application), []);

        foreach ($dates as $date) {
            array_push($notices, ...$this->dates($application, new Expense(['invoice_date' => $date])));
        }

        return array_values(array_unique(array_column($notices, 'text')));
    }

    /**
     * Le stesse cose, tolte quelle già vere per la spesa com'è salvata: chi
     * corregge una nota non deve rispondere di nuovo a uno sforamento noto.
     *
     * @return list<Notice>
     */
    public function change(GrantApplication $application, Expense $saved, Expense $changed): array
    {
        $known = array_column($this->expense($application, $saved), 'text');

        return array_values(array_filter($this->expense($application, $changed), fn (array $notice): bool => ! in_array($notice['text'], $known, true)));
    }

    /**
     * Pagare più della fattura non è qui: quello non si salva proprio
     * ({@see ExpenseService::addPayment()}).
     *
     * @return list<Notice>
     */
    public function payment(GrantApplication $application, ExpensePayment $payment): array
    {
        $notices = [];

        // Solo la causale: il CRO e i nomi si controllano verificando la prova.
        foreach ($this->proofs->review($payment, $application->program)['problems'] as $problem) {
            if (in_array($problem['key'], ['cup', 'riferimento_fattura'], true)) {
                $notices[] = $this->notice('causale:'.$problem['key'], 'Causale del bonifico', $problem['message']);
            }
        }

        $end = $application->final_reporting_due_date ?? $application->investment_end_date;

        if ($end !== null && $payment->paid_at->gt($end)) {
            $notices[] = $this->notice('data:pagamento', 'Data del pagamento', sprintf(
                'Il pagamento è del %s, dopo il termine del %s (%s): potrebbe non essere riconosciuto.',
                $payment->paid_at->format('d/m/Y'), $end->format('d/m/Y'), $this->days($end, $payment->paid_at),
            ));
        }

        return $notices;
    }

    /**
     * «E se comprassi questo?»: gli stessi limiti, contando anche i contratti.
     *
     * @return array{rows: list<array<string, mixed>>, notices: list<Notice>, amounts: array<int, float>}
     */
    public function purchase(GrantApplication $application, float $amount, int $categoryId, ?int $planItemId): array
    {
        $expenses = $this->summary->activeExpenses($application);
        $commitments = $this->summary->openCommitments($application, $expenses);
        $plan = $this->summary->currentPlan($application);
        $rows = [];

        foreach ($this->measures($application, $plan, $categoryId, $planItemId, $expenses, $commitments) as $measure) {
            $rows[] = [
                'label' => $measure['label'],
                'limit' => $measure['limit'],
                'before' => round($measure['before'], 2),
                'after' => round($measure['before'] + $amount, 2),
                'available' => round($measure['limit'] - $measure['before'] - $amount, 2),
            ];
        }

        $amounts = $this->summary->committedByCategory($application, $expenses);
        $amounts[$categoryId] = ($amounts[$categoryId] ?? 0.0) + $amount;

        return [
            'rows' => $rows,
            'notices' => $this->limits($application, $amount, $categoryId, $planItemId, $expenses, $commitments),
            'amounts' => $amounts,
        ];
    }

    /**
     * @param  Collection<int, Expense>  $expenses
     * @param  list<array{category_id: int|null, plan_item_id: int|null, amount: float}>  $commitments
     * @return list<Notice>
     */
    private function limits(GrantApplication $application, float $amount, ?int $categoryId, ?int $planItemId, Collection $expenses, array $commitments): array
    {
        $plan = $this->summary->currentPlan($application);
        $notices = [];

        foreach ($this->measures($application, $plan, $categoryId, $planItemId, $expenses, $commitments) as $measure) {
            $after = $measure['before'] + $amount;

            if ($amount > 0 && $after > $measure['limit'] + 0.005) {
                $notices[] = $this->over($measure['key'], $measure['label'], $measure['verb'], $measure['limit'], $after);
            }
        }

        $program = $application->program()->with(['expenseCategories', 'rules'])->first();

        return $program === null || $categoryId === null
            ? $notices
            : [...$notices, ...$this->brokenRules($program, $plan, $amount, $categoryId, $expenses, $commitments)];
    }

    /**
     * Voce, capitolo e totale: quanto c'è e quanto è già usato.
     *
     * @param  Collection<int, Expense>  $expenses
     * @param  list<array{category_id: int|null, plan_item_id: int|null, amount: float}>  $commitments
     * @return list<array{key: string, label: string, verb: string, limit: float, before: float}>
     */
    private function measures(GrantApplication $application, ?InvestmentPlanVersion $plan, ?int $categoryId, ?int $planItemId, Collection $expenses, array $commitments): array
    {
        $rows = [];
        $open = collect($commitments);
        $item = $planItemId === null ? null : $plan?->items->firstWhere('id', $planItemId);

        if ($item instanceof InvestmentPlanItem) {
            $rows[] = [
                'key' => 'voce',
                'label' => "Voce «{$item->description}»",
                'verb' => 'la voce arriva a',
                'limit' => (float) $item->planned_amount,
                'before' => (float) $expenses->where('investment_plan_item_id', $item->id)->sum(fn (Expense $e): float => $e->reportableAmount())
                    + (float) $open->where('plan_item_id', $item->id)->sum('amount'),
            ];
        }

        $category = $categoryId === null ? null : GrantExpenseCategory::query()->find($categoryId);

        if ($category !== null) {
            $used = (float) $expenses->where('grant_expense_category_id', $categoryId)->sum(fn (Expense $e): float => $e->reportableAmount())
                + (float) $open->where('category_id', $categoryId)->sum('amount');
            $planned = $plan?->totalsByCategory()[$categoryId] ?? null;
            $row = ['key' => 'capitolo', 'verb' => 'il capitolo arriva a', 'before' => $used];

            if ($plan !== null) {
                $rows[] = [...$row, 'label' => "Capitolo «{$category->name}», previsto nel piano", 'limit' => (float) $planned];
            }

            $max = $category->limitsFor($plan?->totalPlanned() ?? 0.0)['max'];

            // Se coincide con il piano, lo stesso avviso due volte non aiuta.
            if ($max !== null && ($plan === null || $max < (float) $planned - 0.005)) {
                $rows[] = [...$row, 'key' => 'massimo', 'label' => "Capitolo «{$category->name}», massimo del bando", 'limit' => $max];
            }
        }

        $total = $this->summary->totalLimit($application, $plan);

        if ($total !== null) {
            $rows[] = [
                'key' => 'totale',
                'label' => $total['label'],
                'verb' => 'il totale delle spese arriva a',
                'limit' => $total['amount'],
                'before' => (float) $expenses->sum(fn (Expense $e): float => $e->reportableAmount()) + (float) $open->sum('amount'),
            ];
        }

        return $rows;
    }

    /**
     * I massimi del bando che questa spesa farebbe superare. Le quote si
     * misurano sul piano, o su quanto è già speso se è di più.
     *
     * @param  Collection<int, Expense>  $expenses
     * @param  list<array{category_id: int|null, plan_item_id: int|null, amount: float}>  $commitments
     * @return list<Notice>
     */
    private function brokenRules(GrantProgram $program, ?InvestmentPlanVersion $plan, float $amount, int $categoryId, Collection $expenses, array $commitments): array
    {
        $planned = $plan?->totalsByCategory() ?? [];
        $used = [];

        foreach ($expenses as $expense) {
            $used[(int) $expense->grant_expense_category_id] = ($used[(int) $expense->grant_expense_category_id] ?? 0.0) + $expense->reportableAmount();
        }

        foreach ($commitments as $row) {
            $used[(int) $row['category_id']] = ($used[(int) $row['category_id']] ?? 0.0) + $row['amount'];
        }

        unset($used[0]);
        $project = function (array $used) use ($planned): array {
            foreach ($planned as $id => $value) {
                $used[$id] = max($value, $used[$id] ?? 0.0);
            }

            return $used;
        };
        $broken = fn (array $amounts): array => array_filter(
            array_column($this->rules->evaluate($program, $project($amounts)), null, 'rule_id'),
            fn (array $rule): bool => ! $rule['satisfied'] && ! $rule['not_evaluated'] && in_array(GrantRuleType::from($rule['type']), self::MAXIMUMS, true),
        );
        $after = $used;
        $after[$categoryId] = ($after[$categoryId] ?? 0.0) + $amount;

        return array_values(array_map(
            fn (array $rule): array => $this->notice('regola:'.$rule['rule_id'], 'Regola del bando', trim($rule['message'].' '.(string) $rule['detail'])),
            array_diff_key($broken($after), $broken($used)),
        ));
    }

    /**
     * @return list<Notice>
     */
    private function dates(GrantApplication $application, Expense $expense): array
    {
        $date = $expense->invoice_date;

        if ($date === null) {
            return [];
        }

        $limits = [
            [$this->incentive->referenceDate($application), 'prima', $this->incentive->referenceLabel($application)],
            [$application->investment_start_date, 'prima', 'inizio dell\'investimento'],
            [$application->investment_end_date, 'dopo', 'fine dell\'investimento'],
        ];

        foreach ($limits as [$limit, $side, $label]) {
            if ($limit !== null && ($side === 'prima' ? $date->lt($limit) : $date->gt($limit))) {
                return [$this->notice('data:'.$side, 'Data della fattura', sprintf(
                    'La fattura è del %s, %s della data limite del %s (%s): %s. Potrebbe non essere ammissibile.',
                    $date->format('d/m/Y'), $side, $limit->format('d/m/Y'), $label, $this->days($limit, $date),
                ))];
            }
        }

        return [];
    }

    private function days(Carbon $limit, Carbon $date): string
    {
        $days = (int) abs($limit->diffInDays($date));

        return $days === 1 ? '1 giorno di differenza' : "{$days} giorni di differenza";
    }

    /**
     * @return Notice
     */
    private function over(string $key, string $title, string $verb, float $limit, float $value): array
    {
        $difference = round($value - $limit, 2);

        return [
            'key' => $key,
            'title' => $title,
            'text' => sprintf('%s: il limite è %s €, %s %s €. Sono %s € in più.', $title, $this->money($limit), $verb, $this->money($value), $this->money($difference)),
            'limit' => round($limit, 2),
            'value' => round($value, 2),
            'difference' => $difference,
        ];
    }

    /**
     * @return Notice
     */
    private function notice(string $key, string $title, string $text): array
    {
        return ['key' => $key, 'title' => $title, 'text' => $text, 'limit' => null, 'value' => null, 'difference' => null];
    }

    private function money(float $value): string
    {
        return number_format($value, 2, ',', '.');
    }
}
