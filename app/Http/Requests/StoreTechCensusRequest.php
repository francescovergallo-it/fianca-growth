<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesProjectWrite;
use App\Http\Requests\Concerns\NormalizesItalianInput;
use Illuminate\Foundation\Http\FormRequest;

class StoreTechCensusRequest extends FormRequest
{
    use AuthorizesProjectWrite;
    use NormalizesItalianInput;

    protected function prepareForValidation(): void
    {
        $this->normalizeMoneyInput(['startup_cost', 'maintenance_cost']);
    }

    public function rules(): array
    {
        return [
            'planning_stage' => ['nullable', 'in:as_is,innovation,communication'],
            'tool_category' => ['required', 'in:crm,erp,marketing_automation,analytics,ai_tools,ads_platform,ecommerce,email_marketing,project_management,accounting,hr_system,other'],
            'asset_domain' => ['nullable', 'in:software,hardware,hybrid'],
            'tool_name' => ['nullable', 'string', 'max:255'],
            'service_type' => ['nullable', 'string', 'max:255'],
            'startup_cost' => ['nullable', 'numeric', 'min:0'],
            'maintenance_cost' => ['nullable', 'numeric', 'min:0'],
            'commercial_contact' => ['nullable', 'string', 'max:255'],
            'vendor_company' => ['nullable', 'string', 'max:255'],
            'existing_software' => ['nullable', 'string'],
            'existing_hardware' => ['nullable', 'string'],
            'backup_systems' => ['nullable', 'string'],
            'cloud_external_services' => ['nullable', 'string'],
            'quote_file' => ['nullable', 'file', 'mimes:pdf,xlsx,xls,doc,docx,png,jpg,jpeg', 'max:20480'],
            'is_present' => ['nullable', 'boolean'],
            'is_configured' => ['nullable', 'boolean'],
            'is_actively_used' => ['nullable', 'boolean'],
            'integration_with' => ['nullable', 'string'],
            'criticality_reference' => ['nullable', 'string'],
            'gap_notes' => ['nullable', 'string'],
            'recommendation' => ['nullable', 'string'],
        ];
    }
}
