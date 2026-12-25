<?php

namespace App\Services\Grants;

use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\GrantApplication;

/**
 * Il CUP e il CIG in fattura, quando il bando li vuole.
 *
 * Avvisa e basta: non approva la spesa, non la blocca e non scrive al cliente.
 * Che cosa farne lo decide chi segue la pratica.
 */
class InvoiceCodeCheck
{
    /**
     * @return list<array{code: string, problem: string, text: string}>
     */
    public function problems(Expense $expense, GrantApplication $application): array
    {
        // Una spesa scartata non serve più; una rendicontata non si può più cambiare.
        if (in_array($expense->status, [ExpenseStatus::Scartata, ExpenseStatus::Rendicontata], true)) {
            return [];
        }

        $program = $application->program;
        $found = [];

        // Null è «non si sa»: si avvisa solo se il bando lo chiede davvero.
        if ($program?->requires_cup_in_invoice === true) {
            $found[] = $this->compare('CUP', $expense->cup, $application->cup);
        }

        if ($program?->requires_cig === true) {
            $found[] = $this->compare('CIG', $expense->cig, $application->cig);
        }

        return array_values(array_filter($found));
    }

    /**
     * Quello che riguarda il cliente: un codice da scrivere sulla pratica è lavoro dello studio.
     *
     * @return list<array{code: string, problem: string, text: string}>
     */
    public function forClient(Expense $expense, GrantApplication $application): array
    {
        return array_values(array_filter(
            $this->problems($expense, $application),
            fn (array $problem): bool => $problem['problem'] !== 'unknown'
        ));
    }

    /**
     * @return array{code: string, problem: string, text: string}|null
     */
    private function compare(string $code, ?string $onInvoice, ?string $onApplication): ?array
    {
        $invoice = $this->codes($onInvoice);
        $application = $this->codes($onApplication);

        return match (true) {
            $invoice === [] => ['code' => $code, 'problem' => 'missing', 'text' => "Il bando vuole il {$code} in fattura e qui non risulta."],
            $application === [] => ['code' => $code, 'problem' => 'unknown', 'text' => "La pratica non ha ancora il {$code}: scrivilo lì per confrontarlo con la fattura."],
            array_intersect($invoice, $application) === [] => [
                'code' => $code,
                'problem' => 'different',
                'text' => sprintf('Il %s in fattura (%s) non è quello della pratica (%s).', $code, implode(', ', $invoice), implode(', ', $application)),
            ],
            default => null,
        };
    }

    /**
     * Una fattura può riportare più codici, scritti con spazi o trattini.
     *
     * @return list<string>
     */
    private function codes(?string $value): array
    {
        $parts = preg_split('/[,;\/\n]+/', (string) $value) ?: [];
        $clean = array_map(fn (string $part): string => mb_strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $part)), $parts);

        return array_values(array_unique(array_filter($clean)));
    }
}
