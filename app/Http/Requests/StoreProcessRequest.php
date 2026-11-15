<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProcessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'org_chart_id' => ['required', 'integer', 'exists:project_org_charts,id'],
            'operator_id' => ['required', 'integer', 'exists:client_operators,id'],
            'kind' => ['required', 'in:process,procedure'],
            'code' => [
                Rule::requiredIf($this->isMethod('post')),
                'nullable',
                'string',
                'max:50',
            ],
            'parent_process_id' => [
                Rule::requiredIf($this->input('kind') === 'procedure'),
                'nullable',
                'integer',
                'exists:processes,id',
            ],
            'area' => ['required', 'in:direzione,commerciale,marketing,operativo,amministrazione,hr,qualita,it_sicurezza,logistica,other'],
            'name' => ['required', 'string', 'max:255'],
            'operator_name' => ['nullable', 'string', 'max:255'],
            'functional_area' => ['nullable', 'string', 'max:255'],
            'geographic_area' => ['nullable', 'string', 'max:255'],
            'target_customers' => ['nullable', 'string'],
            'requests_summary' => ['nullable', 'string'],
            'recurring_tasks' => ['nullable', 'string'],
            'trigger_event' => ['nullable', 'string'],
            'participants_by_step' => ['nullable', 'string'],
            'documents_modules' => ['nullable', 'string'],
            'improvement_opportunities' => ['nullable', 'string'],
            'description' => ['nullable', 'string'],
            'owner_role' => ['nullable', 'string', 'max:255'],
            'has_written_procedure' => ['nullable', 'in:yes,no,partial'],
            'input_description' => ['nullable', 'string'],
            'output_description' => ['nullable', 'string'],
            'tools_used' => ['nullable', 'string'],
            'criticalities' => ['nullable', 'string'],
            'site_id' => ['nullable', 'integer', 'exists:client_sites,id'],
            'is_centralized' => ['nullable', 'boolean'],
            'consultant_observations' => ['nullable', 'string'],
        ];
    }
}
