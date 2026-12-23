<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use App\Http\Requests\Concerns\NormalizesItalianInput;
use App\Rules\FourDigitYear;
use App\Rules\InOwnCatalogue;
use Illuminate\Foundation\Http\FormRequest;

class UpdateProjectRequest extends FormRequest
{
    use AuthorizesProjectWrite;
    use NormalizesItalianInput;

    /**
     * @var array<int, string>
     */
    protected const MONEY_FIELDS = [
        'total_investment_amount',
        'intervention_amount',
    ];

    protected function prepareForValidation(): void
    {
        $this->normalizeMoneyInput(self::MONEY_FIELDS);
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', 'integer', $this->visibleClientIdRule()],
            'parent_project_id' => ['nullable', 'integer', $this->visibleProjectIdRule()],
            'grant_reference_id' => ['nullable', 'integer', new InOwnCatalogue],
            'name' => ['required', 'string', 'max:255'],
            'cig_code' => ['nullable', 'string', 'max:20'],
            'description' => ['nullable', 'string'],
            'total_investment_amount' => ['nullable', 'numeric', 'min:0'],
            'intervention_amount' => ['nullable', 'numeric', 'min:0'],
            'final_reporting_due_date' => ['nullable', 'date', new FourDigitYear],
            'current_phase' => ['nullable', 'in:ascolto,analisi,azioni,assistenza'],
            'status' => ['nullable', 'in:draft,active,paused,completed,archived'],
            'start_date' => ['nullable', 'date', new FourDigitYear],
            'expected_end_date' => ['nullable', 'date', new FourDigitYear],
            'actual_end_date' => ['nullable', 'date', new FourDigitYear],
            'new_grant_reference_name' => ['nullable', 'string', 'max:255'],
            'new_grant_funding_entity' => ['nullable', 'string', 'max:255'],
            'new_grant_description' => ['nullable', 'string'],
            'new_grant_drive_folder_id' => ['nullable', 'string', 'max:255'],
            'new_grant_awarded_file_id' => ['nullable', 'string', 'max:255'],
            'new_grant_closed_file_id' => ['nullable', 'string', 'max:255'],
        ];
    }
}
