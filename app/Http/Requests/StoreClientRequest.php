<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\HasVisuraStructure;
use App\Models\Client;
use App\Services\Clients\CompanyProfileFields;
use Illuminate\Foundation\Http\FormRequest;

class StoreClientRequest extends FormRequest
{
    use HasVisuraStructure;

    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', Client::class);
    }

    /** «10.000,00» è come si scrive un capitale sociale in Italia. */
    protected function prepareForValidation(): void
    {
        $this->prepareOwners();

        if (is_string($this->input('share_capital'))) {
            $this->merge(['share_capital' => CompanyProfileFields::amount($this->input('share_capital'))]);
        }
    }

    public function rules(): array
    {
        return [
            ...$this->structureRules(),
            'company_name' => ['required', 'string', 'max:255'],
            'vat_number' => ['nullable', 'string', 'max:20'],
            'fiscal_code' => ['nullable', 'string', 'max:20'],
            'sector' => ['nullable', 'string', 'max:100'],
            'company_size' => ['required', 'in:micro,piccola,media,startup'],

            /*
             * Chiusura dell'esercizio, facoltativa.
             *
             * Serve al plafond de minimis della pesca, che si conta su tre
             * esercizi finanziari e non su 36 mesi mobili. Facoltativa perche'
             * quasi tutte le societa' italiane chiudono il 31/12: quando manca
             * il calcolo assume quella data e lo dichiara.
             */
            'fiscal_year_end_month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'fiscal_year_end_day' => ['nullable', 'integer', 'min:1', 'max:31'],
            'rea_number' => ['nullable', 'string', 'max:50'],
            'share_capital' => ['nullable', 'numeric', 'min:0', 'max:9999999999999'],
            'ateco_code' => ['nullable', 'string', 'max:50'],
            'ateco_description' => ['nullable', 'string', 'max:255'],
            'registered_office_address' => ['nullable', 'string', 'max:255'],
            'registered_office_city' => ['nullable', 'string', 'max:100'],
            'registered_office_province' => ['nullable', 'string', 'max:5'],
            'pec' => ['nullable', 'email', 'max:255'],

            // La visura da cui si sono letti i dati: finisce fra i documenti.
            'visura' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.(int) config('finanza.documents.max_file_size_kb', 20480)],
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
