<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use App\Models\NormativeReference;
use App\Models\Project;
use App\Rules\FourDigitYear;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreComplianceStatusRequest extends FormRequest
{
    use AuthorizesProjectWrite;

    public function rules(): array
    {
        /** @var Project $project */
        $project = $this->route('project');

        return [
            // Solo le norme comuni o dello studio della commessa.
            'normative_id' => ['nullable', 'integer', Rule::exists('normative_references', 'id')
                ->whereIn('tenant_id', [NormativeReference::PLATFORM, $project->tenant_id])],
            'custom_norm_code' => ['nullable', 'string', 'max:50'],
            'custom_norm_name' => ['nullable', 'string', 'max:255'],
            'custom_norm_category' => ['nullable', 'in:legge_italiana,standard_iso,standard_uni,direttiva_eu,altro'],
            'status' => ['required', 'in:compliant,partial,non_compliant,not_applicable,to_verify'],
            'evidence' => ['nullable', 'string'],
            'document_links' => ['nullable', 'string'],
            'coverage_type' => ['nullable', 'in:existing,upload_needed,integration_needed,new_implementation'],
            'evidence_status' => ['nullable', 'in:missing,partial,complete'],
            'gap_description' => ['nullable', 'string'],
            'recommended_action' => ['nullable', 'string'],
            'priority' => ['nullable', 'in:low,medium,high,critical'],
            'phase_detected' => ['nullable', 'in:ascolto,analisi,azioni,assistenza'],
            'owner' => ['nullable', 'string', 'max:255'],
            'due_date' => ['nullable', 'date', new FourDigitYear],
        ];
    }
}
