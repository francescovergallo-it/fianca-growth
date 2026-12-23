<?php

namespace App\Rules;

use App\Models\GrantProgram;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Il bando esiste ed è nel catalogo del proprio studio.
 *
 * `exists:grant_programs,id` interroga la tabella e salta il filtro per
 * studio: accetterebbe l'id di un bando altrui scritto a mano nella richiesta.
 */
class InOwnCatalogue implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_numeric($value) || ! GrantProgram::query()->whereKey((int) $value)->exists()) {
            $fail('Il bando scelto non è nel vostro catalogo.');
        }
    }
}
