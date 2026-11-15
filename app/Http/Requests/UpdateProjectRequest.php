<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProjectRequest extends FormRequest
{
    use AuthorizesProjectWrite;

    protected function prepareForValidation(): void
    {
        $this->merge([
            'total_investment_amount' => $this->normalizeAmount($this->input('total_investment_amount')),
            'intervention_amount' => $this->normalizeAmount($this->input('intervention_amount')),
        ]);
    }

    public function rules(): array
    {
        return [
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

        $normalized = preg_replace('/[^0-9,.\-]/', '', $raw) ?? '';

        $hasComma = str_contains($normalized, ',');
        $dotCount = substr_count($normalized, '.');

        if ($hasComma) {
            $normalized = str_replace('.', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        } elseif ($dotCount > 1) {
            $normalized = str_replace('.', '', $normalized);
        } elseif ($dotCount === 1) {
            [$left, $right] = explode('.', $normalized, 2);
            if (strlen($right) === 3 && strlen($left) <= 3) {
                $normalized = $left.$right;
            }
        }

        return $normalized === '' ? null : $normalized;
    }
}
