<?php

namespace App\Rules;

use App\Models\DocumentType;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Un tipo di documento comune, o aggiunto dal proprio studio.
 *
 * `exists:document_types,id` non passa dal modello e accetterebbe anche i tipi
 * aggiunti da un altro studio.
 */
class AvailableDocumentType implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_numeric($value) || ! DocumentType::query()->whereKey((int) $value)->exists()) {
            $fail('Il tipo di documento scelto non è disponibile.');
        }
    }
}
