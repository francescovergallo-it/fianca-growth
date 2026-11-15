<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use App\Models\Project;
use Illuminate\Foundation\Http\FormRequest;

class StoreProjectRequest extends FormRequest
{
    use AuthorizesProjectWrite;

    protected function prepareForValidation(): void
    {
        $this->merge([
            'total_investment_amount' => $this->normalizeAmount($this->input('total_investment_amount')),
            'intervention_amount' => $this->normalizeAmount($this->input('intervention_amount')),
        ]);
    }

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', Project::class);
    }

    public function rules(): array
    {
        return [
            // Il cliente e l'eventuale commessa padre devono essere visibili
            // all'utente: non basta che esistano.
            'client_id' => ['required', 'integer', $this->visibleClientIdRule()],
            'parent_project_id' => ['nullable', 'integer', $this->visibleProjectIdRule()],
            'grant_reference_id' => ['nullable', 'integer', 'exists:grant_references,id'],
            'name' => ['required', 'string', 'max:255'],
            'cig_code' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string'],
            'total_investment_amount' => ['nullable', 'numeric', 'min:0'],
            'intervention_amount' => ['nullable', 'numeric', 'min:0'],
            'final_reporting_due_date' => ['nullable', 'date'],
            'current_phase' => ['nullable', 'in:ascolto,analisi,azioni,assistenza'],
            'status' => ['nullable', 'in:draft,active,paused,completed,archived'],
            'start_date' => ['nullable', 'date'],
            'expected_end_date' => ['nullable', 'date'],
            'actual_end_date' => ['nullable', 'date'],
            'new_grant_reference_name' => ['nullable', 'string', 'max:255'],
            'new_grant_funding_entity' => ['nullable', 'string', 'max:255'],
            'new_grant_description' => ['nullable', 'string'],
            'new_grant_drive_folder_id' => ['nullable', 'string', 'max:255'],
            'new_grant_awarded_file_id' => ['nullable', 'string', 'max:255'],
            'new_grant_closed_file_id' => ['nullable', 'string', 'max:255'],
            'contract_document' => ['nullable', 'file', 'mimes:pdf,doc,docx,txt', 'max:20480'],
            'contract_context_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }

    private function normalizeAmount(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        // Accetta sia formato italiano sia formato "tecnico" con punto decimale.
        $normalized = preg_replace('/[^0-9,.\-]/', '', $raw) ?? '';

        $hasComma = str_contains($normalized, ',');
        $dotCount = substr_count($normalized, '.');

        if ($hasComma) {
            // Formato italiano: 1.850.500,25 -> 1850500.25
            $normalized = str_replace('.', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        } elseif ($dotCount > 1) {
            // Più punti senza virgola: quasi certamente separatori migliaia.
            $normalized = str_replace('.', '', $normalized);
        } elseif ($dotCount === 1) {
            [$left, $right] = explode('.', $normalized, 2);
            // Un solo punto con 3 cifre a destra: trattalo come separatore migliaia.
            if (strlen($right) === 3 && strlen($left) <= 3) {
                $normalized = $left.$right;
            }
        }

        return $normalized === '' ? null : $normalized;
    }
}
