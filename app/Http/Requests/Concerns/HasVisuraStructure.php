<?php

namespace App\Http\Requests\Concerns;

use App\Models\Client;
use App\Rules\FourDigitYear;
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
            'employees_count' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'employees_counted_on' => ['nullable', 'date_format:Y-m-d', new FourDigitYear, 'before_or_equal:today'],
            'employees_source' => ['nullable', 'in:'.Client::HEADCOUNT_VISURA.','.Client::HEADCOUNT_MANUAL],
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

    /**
     * Da dove vengono gli addetti: «visura» solo se il file è qui, e un
     * salvataggio che non li cambia non ne cambia l'origine.
     *
     * @return array<string, mixed>
     */
    public function headcount(?Client $client = null): array
    {
        if (! $this->has('employees_count')) {
            return [];
        }

        $count = $this->validated('employees_count');
        $count = $count === null ? null : (int) $count;
        $on = $count === null ? null : $this->validated('employees_counted_on');

        if ($client !== null && $count === $client->employees_count && $on === $client->employees_counted_on?->toDateString()) {
            return [];
        }

        $read = $this->validated('employees_source') === Client::HEADCOUNT_VISURA && $this->hasFile('visura');

        return [
            'employees_count' => $count,
            'employees_counted_on' => $on,
            'employees_source' => $count === null ? null : ($read ? Client::HEADCOUNT_VISURA : Client::HEADCOUNT_MANUAL),
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'employees_count.integer' => 'Gli addetti si scrivono come numero intero.',
            'employees_counted_on.before_or_equal' => 'La data degli addetti non può essere nel futuro.',
            'owners.*.percent.required_if' => 'Di una società socia serve la quota.',
            'owners.*.percent.numeric' => 'La quota si scrive come 33,33.',
            'owners.*.percent.max' => 'Una quota non supera il 100%.',
            'owners.*.name.required' => 'Manca il nome di un socio o amministratore.',
        ];
    }
}
