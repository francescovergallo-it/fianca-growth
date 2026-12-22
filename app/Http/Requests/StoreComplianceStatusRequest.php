<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use App\Rules\FourDigitYear;
use Illuminate\Foundation\Http\FormRequest;

class StoreComplianceStatusRequest extends FormRequest
{
    use AuthorizesProjectWrite;

    public function rules(): array
    {
        return [
            'normative_id' => ['nullable', 'integer', 'exists:normative_references,id'],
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
