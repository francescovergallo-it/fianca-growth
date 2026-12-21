<?php

namespace App\Http\Requests\Concerns;

use App\Support\ItalianNumber;

/**
 * Importi scritti all'italiana, per le richieste che li accettano.
 *
 * Una sola normalizzazione in un posto solo: se vivesse nel singolo form, un
 * «180.000» arrivato da un altro form (o da fuori) verrebbe letto 180. Qui
 * vale per tutti gli endpoint che usano il trait. Per l'anno delle date c'è
 * invece la regola condivisa App\Rules\FourDigitYear, da mettere fra le rules.
 */
trait NormalizesItalianInput
{
    /**
     * Normalizza i campi importo in prepareForValidation, prima di `numeric`.
     *
     * Accetta anche percorsi annidati con «*» (es. «items.*.planned_amount»).
     *
     * @param  array<int, string>  $fields
     */
    protected function normalizeMoneyInput(array $fields): void
    {
        $this->merge(ItalianNumber::normalizeMoneyIn($this->all(), $fields));
    }
}
