<?php

namespace App\Services\Grants;

use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\GrantApplication;

/**
 * Le spese in quattro risposte: a che punto siamo, quanto resta, che cosa non
 * va, che cosa fare adesso. Tutto il resto sta nei dettagli.
 */
class SpendingOverview
{
    /**
     * @param  array<string, mixed>  $compass
     * @param  array{categories: list<array<string, mixed>>, totals: array<string, float|null>, unclassified: float, has_plan: bool}  $spending
     * @return array{state: string, problems: list<array{text: string, view: string}>, next: array{text: string, label: string, view: string}}
     */
    public function build(GrantApplication $application, array $compass, array $spending): array
    {
        $problems = [];

        foreach ($spending['categories'] as $row) {
            if ($row['available'] !== null && $row['available'] < -0.005) {
                $problems[] = $this->problem(sprintf('Il capitolo «%s» supera il previsto di %s €.', $row['name'], $this->money(-$row['available'])), 'riepilogo');
            }
        }

        if (($spending['totals']['available'] ?? 0.0) < -0.005) {
            $problems[] = $this->problem(sprintf('Le spese impegnate superano il totale di %s €.', $this->money(-(float) $spending['totals']['available'])), 'riepilogo');
        }

        foreach ($compass['rules'] as $rule) {
            if (! $rule['satisfied'] && ! $rule['not_evaluated']) {
                $problems[] = $this->problem(trim($rule['message'].' '.(string) $rule['detail']), 'regole');
            }
        }

        $open = $application->expenses()->whereIn('status', array_column(ExpenseStatus::pending(), 'value'))->get();
        $uncategorized = $open->whereNull('grant_expense_category_id')->count();

        if ($uncategorized > 0) {
            $problems[] = $this->problem($uncategorized === 1 ? 'Una spesa non ha il capitolo.' : "{$uncategorized} spese non hanno il capitolo.", 'spese');
        }

        $unpaid = count($compass['payments']['unpaid']);

        if ($unpaid > 0) {
            $problems[] = $this->problem($unpaid === 1 ? 'Una fattura non risulta pagata del tutto.' : "{$unpaid} fatture non risultano pagate del tutto.", 'pagamenti');
        }

        $expenses = $application->expenses()->count();

        return [
            'state' => $this->state($application, $spending, $expenses),
            'problems' => $problems,
            'next' => match (true) {
                ! $spending['has_plan'] => $this->next('Manca il piano di investimenti: è il riferimento per tutti i controlli.', 'Apri il piano', 'piano'),
                $expenses === 0 && (float) $spending['totals']['planned'] <= 0.0 => $this->next('Il piano è vuoto: scrivi le voci con gli importi.', 'Apri il piano', 'piano'),
                $expenses === 0 => $this->next('Non ci sono ancora spese: registra la prima fattura.', 'Registra una spesa', 'spese'),
                $uncategorized > 0 => $this->next('Assegna il capitolo alle spese che non ce l\'hanno.', 'Vai alle spese', 'spese'),
                $open->isNotEmpty() => $this->next($open->count() === 1 ? 'Controlla e conferma la spesa in verifica.' : "Controlla e conferma le {$open->count()} spese in verifica.", 'Vai alle spese', 'spese'),
                $unpaid > 0 => $this->next('Registra i pagamenti che mancano: senza, le fatture non si rendicontano.', 'Vedi i pagamenti', 'pagamenti'),
                $this->hasUnreported($application) => $this->next('Ci sono spese pagate da rendicontare.', 'Vai alla rendicontazione', 'rendicontazione'),
                default => $this->next('Per ora non c\'è niente da fare sulle spese.', 'Vedi le spese', 'spese'),
            },
        ];
    }

    /**
     * @param  array{totals: array<string, float|null>, has_plan: bool}  $spending
     */
    private function state(GrantApplication $application, array $spending, int $expenses): string
    {
        $totals = $spending['totals'];

        return match (true) {
            ! $spending['has_plan'] => 'Il piano di investimenti non c\'è ancora.',
            $expenses === 0 && (float) $totals['committed'] === 0.0 && (float) $totals['planned'] <= 0.0 => 'Il piano di investimenti è vuoto: mancano le voci con gli importi.',
            $expenses === 0 && (float) $totals['committed'] === 0.0 => 'Piano pronto, nessuna spesa registrata.',
            default => sprintf('Impegnati %s € su %s € previsti, pagati %s €.', $this->money((float) $totals['committed']), $this->money((float) $totals['planned']), $this->money((float) $totals['paid'])),
        };
    }

    private function hasUnreported(GrantApplication $application): bool
    {
        return $application->expenses()->where('status', ExpenseStatus::Confermata->value)->with('payments')->get()
            ->contains(fn (Expense $expense): bool => $expense->isFullyPaid());
    }

    /**
     * @return array{text: string, view: string}
     */
    private function problem(string $text, string $view): array
    {
        return ['text' => $text, 'view' => $view];
    }

    /**
     * @return array{text: string, label: string, view: string}
     */
    private function next(string $text, string $label, string $view): array
    {
        return ['text' => $text, 'label' => $label, 'view' => $view];
    }

    private function money(float $value): string
    {
        return number_format($value, 2, ',', '.');
    }
}
