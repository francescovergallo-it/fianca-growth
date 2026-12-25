<?php

namespace App\Services\Grants;

use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\IntegrationRequest;

/** Che cosa resta in sospeso prima di rendicontare o di chiudere. */
class ClosingCheck
{
    /**
     * @return list<string>
     */
    public function missing(GrantApplication $application): array
    {
        $missing = [];
        $expenses = $application->expenses()->where('status', '!=', ExpenseStatus::Scartata->value)->with('payments')->get();
        $name = fn (Expense $expense): string => 'fattura '.($expense->invoice_number ?? 'senza numero').($expense->invoice_date === null ? '' : ' del '.$expense->invoice_date->format('d/m/Y'));

        $groups = [
            'Spese ancora da confermare' => $expenses->filter(fn (Expense $e): bool => in_array($e->status, ExpenseStatus::pending(), true)),
            'Spese confermate ma non rendicontate' => $expenses->filter(fn (Expense $e): bool => $e->status === ExpenseStatus::Confermata),
            'Fatture non pagate del tutto' => $expenses->reject(fn (Expense $e): bool => $e->isFullyPaid()),
        ];

        foreach ($groups as $label => $rows) {
            if ($rows->isNotEmpty()) {
                $missing[] = $this->line($label, $rows->map($name)->values()->all());
            }
        }

        $documents = $application->documents()->required()->where('is_mandatory', true)->get()
            ->reject(fn (GrantApplicationDocument $document): bool => $document->isSatisfied())
            ->map(fn (GrantApplicationDocument $document): string => $document->displayTitle())->unique()->values()->all();

        if ($documents !== []) {
            $missing[] = $this->line('Documenti obbligatori', $documents);
        }

        $integrations = IntegrationRequest::query()->where('grant_application_id', $application->id)->openRequests()->count();

        if ($integrations > 0) {
            $missing[] = "Richieste di integrazione ancora aperte: {$integrations}.";
        }

        $replies = $application->communications()->awaitingReply()->pluck('subject')->all();

        if ($replies !== []) {
            $missing[] = $this->line('Comunicazioni senza risposta', $replies);
        }

        return $missing;
    }

    /**
     * @param  array<int, string>  $names
     */
    private function line(string $label, array $names): string
    {
        $rest = count($names) - 10;

        return $label.' ('.count($names).'): '.implode(', ', array_slice($names, 0, 10)).($rest > 0 ? " e altri {$rest}" : '').'.';
    }
}
