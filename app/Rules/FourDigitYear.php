<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * L'anno di una data dev'essere di quattro cifre e dal 1900 in poi.
 *
 * Un campo data lasciato libero accetta «20300» (scadenze nel 20300) e «0026»
 * (quattro cifre ma anno 26): entrambi mandano a gambe all'aria i calcoli a
 * ritroso sulle scadenze. Una regola sola, usata nei form con date o fatture.
 */
class FourDigitYear implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        // Solo le date in forma ISO (AAAA-MM-GG, anche seguite dall'ora): se non
        // lo è, se ne occupa la regola `date`.
        if (preg_match('/^(\d+)-\d{1,2}-\d{1,2}(?:[T ].*)?$/', $value, $m) !== 1) {
            return;
        }

        if (strlen($m[1]) !== 4 || (int) $m[1] < 1900) {
            $fail('L\'anno deve avere quattro cifre e partire dal 1900.');
        }
    }
}
