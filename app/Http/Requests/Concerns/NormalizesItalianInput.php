<?php

namespace App\Http\Requests\Concerns;

use App\Support\ItalianNumber;
use Illuminate\Validation\Validator;

/**
 * Importi e date scritti all'italiana, per le richieste che li accettano.
 *
 * Una sola regola in un posto solo: se la normalizzazione vivesse nel singolo
 * form, un «180.000» arrivato da un altro form (o da fuori) verrebbe letto
 * 180. Qui vale per tutti gli endpoint che usano il trait.
 */
trait NormalizesItalianInput
{
    /**
     * Normalizza i campi importo in prepareForValidation, prima di `numeric`.
     *
     * @param  array<int, string>  $fields
     */
    protected function normalizeMoneyInput(array $fields): void
    {
        $merge = [];

        foreach ($fields as $field) {
            if ($this->has($field)) {
                $merge[$field] = ItalianNumber::toDecimalString($this->input($field));
            }
        }

        if ($merge !== []) {
            $this->merge($merge);
        }
    }

    /**
     * L'anno di una data ISO deve avere quattro cifre e partire dal 1900.
     *
     * Un campo libero accetta «20300» (scadenze nel 20300) e «0026» (quattro
     * cifre ma anno 26): entrambi mandano a gambe all'aria i calcoli a ritroso.
     *
     * @param  array<int, string>  $fields
     */
    protected function validateYears(Validator $validator, array $fields): void
    {
        foreach ($fields as $field) {
            $value = $this->input($field);

            if (is_string($value)
                && preg_match('/^(\d+)-\d{1,2}-\d{1,2}$/', $value, $m) === 1
                && (strlen($m[1]) !== 4 || (int) $m[1] < 1900)) {
                $validator->errors()->add(
                    $field,
                    'L\'anno deve avere quattro cifre e partire dal 1900.'
                );
            }
        }
    }
}
