<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use App\Http\Requests\Concerns\NormalizesItalianInput;
use App\Models\Project;
use App\Rules\FourDigitYear;
use App\Rules\InOwnCatalogue;
use Illuminate\Foundation\Http\FormRequest;

class StoreProjectRequest extends FormRequest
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
        // Importi all'italiana con la stessa regola di tutti gli altri form:
        // niente più normalizzatore locale (leggeva «0.500» come 500 e
        // accettava «1,234.56», al contrario del rule condiviso).
        $this->normalizeMoneyInput(self::MONEY_FIELDS);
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
            'contract_document' => ['nullable', 'file', 'mimes:pdf,doc,docx,txt', 'max:20480'],
            'contract_context_notes' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
