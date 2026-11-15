<?php

namespace App\Http\Requests;

use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;

class StoreClientRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', Client::class);
    }

    public function rules(): array
    {
        return [
            'company_name' => ['required', 'string', 'max:255'],
            'vat_number' => ['nullable', 'string', 'max:20'],
            'fiscal_code' => ['nullable', 'string', 'max:20'],
            'sector' => ['nullable', 'string', 'max:100'],
            'company_size' => ['required', 'in:micro,piccola,media,startup'],
            'legal_form' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string'],
            'city' => ['nullable', 'string', 'max:100'],
            'province' => ['nullable', 'string', 'max:5'],
            'is_multi_site' => ['nullable', 'boolean'],
            'sites_count' => ['nullable', 'integer', 'min:1'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'notification_email' => ['nullable', 'email', 'max:255'],
            'sdi_code' => ['nullable', 'string', 'max:20'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'notes' => ['nullable', 'string'],
            'google_drive_folder_id' => ['nullable', 'string', 'max:255'],
            // Serve per inviare documenti interi (visure, bilanci) a un
            // provider AI: senza consenso l'estrazione non viene eseguita.
            'ai_processing_consent' => ['nullable', 'boolean'],
        ];
    }
}
