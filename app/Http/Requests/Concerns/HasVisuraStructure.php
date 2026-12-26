<?php

namespace App\Http\Requests\Concerns;

use App\Services\Clients\VisuraStructure;
use Closure;

/**
 * Codici ATECO secondari, soci e amministratori: gli stessi campi quando la
 * scheda nasce e quando si modifica.
 */
trait HasVisuraStructure
{
    /** «33,33» è come si scrive una quota in Italia. */
    protected function prepareOwners(): void
    {
        if (is_array($this->input('owners'))) {
            $this->merge(['owners' => array_map(fn (mixed $owner): mixed => is_array($owner) && is_string($owner['percent'] ?? null)
                ? ['percent' => VisuraStructure::toPercent($owner['percent'])] + $owner
                : $owner, $this->input('owners'))]);
        }
    }

    /** @return array<string, array<int, mixed>> */
    protected function structureRules(): array
    {
        return [
            'activity_summary' => ['nullable', 'string', 'max:3000'],
            'secondary_ateco' => ['nullable', 'string', 'max:2000', function (string $attribute, mixed $value, Closure $fail): void {
                $unknown = app(VisuraStructure::class)->unknownIn((string) $value);

                if ($unknown !== []) {
                    $fail('Non sono codici ATECO dell\'archivio Istat: '.implode(', ', $unknown).'.');
                }
            }],
            'owners' => ['nullable', 'array', 'max:100'],
            'owners.*.kind' => ['required', 'in:'.VisuraStructure::PERSON.','.VisuraStructure::COMPANY],
            'owners.*.name' => ['required', 'string', 'max:255'],
            'owners.*.percent' => ['nullable', 'numeric', 'min:0', 'max:100', 'required_if:owners.*.kind,'.VisuraStructure::COMPANY],
            'owners.*.is_administrator' => ['nullable', 'boolean'],
            'owners.*.is_legal_representative' => ['nullable', 'boolean'],
            'owners.*.is_shareholder' => ['nullable', 'boolean'],
            'owners.*.role_title' => ['nullable', 'string', 'max:255'],
            'owners.*.fiscal_code' => ['nullable', 'string', 'max:16'],
            'owners.*.vat_number' => ['nullable', 'string', 'max:32'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'owners.*.percent.required_if' => 'Di una società socia serve la quota.',
            'owners.*.percent.numeric' => 'La quota si scrive come 33,33.',
            'owners.*.percent.max' => 'Una quota non supera il 100%.',
            'owners.*.name.required' => 'Manca il nome di un socio o amministratore.',
        ];
    }
}
