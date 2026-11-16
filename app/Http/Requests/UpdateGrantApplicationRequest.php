<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

/**
 * In modifica l'azienda non si cambia.
 *
 * Spostare una pratica da un cliente a un altro porterebbe con sé documenti,
 * spese e piano investimenti dell'azienda originaria: il risultato sarebbe
 * una pratica che mescola i dati di due clienti. Se serve davvero, si crea
 * una pratica nuova.
 */
class UpdateGrantApplicationRequest extends StoreGrantApplicationRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        $application = $this->route('grantApplication');

        $rules['client_id'] = [
            'required',
            'integer',
            Rule::in([$application?->client_id]),
        ];

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'client_id.in' => "L'azienda di una pratica non si può cambiare: crea una pratica nuova.",
        ];
    }
}
