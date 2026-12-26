<?php

namespace App\Services\Clients;

use App\Models\Client;
use App\Models\ClientAtecoCode;
use App\Models\ClientParticipation;
use App\Models\ClientPerson;
use App\Models\User;
use App\Services\Ateco\AtecoCatalogue;
use App\Services\Grants\Fit\CompanyTraits;
use App\Support\FiscalCode;
use App\Support\ItalianNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Quello che una visura dice oltre all'anagrafica: tutti i codici ATECO, il
 * settore, chi amministra, chi possiede, di che cosa si occupa l'azienda.
 *
 * Prima propone, poi salva quello che una persona ha lasciato spuntato. Una
 * lettura incompleta non deve togliere niente: chi non è in visura resta, e si
 * segnala.
 */
class VisuraStructure
{
    public const PERSON = 'persona';

    public const COMPANY = 'societa';

    private const MAX_OWNERS = 100;

    public function __construct(private readonly AtecoCatalogue $ateco) {}

    /**
     * @param  array<array-key, mixed>  $census  la risposta dell'AI
     * @return array{sector: string|null, activity_summary: string|null, ateco: array<int, array{code: string, title: string|null}>, unknown_ateco: array<int, string>, owners: array<int, array<string, mixed>>, absent: array<int, string>, employees_count: int|null, employees_counted_on: string|null}
     */
    public function propose(array $census, ?Client $client = null): array
    {
        $primary = $this->code($census['ateco_code'] ?? null);
        $codes = collect($this->list($census['altri_codici_ateco'] ?? null))
            ->map(fn (mixed $code): string => $this->code(is_array($code) ? ($code['codice'] ?? null) : $code))
            ->filter()->unique()->reject(fn (string $code): bool => $code === $primary)->values();
        [$known, $unknown] = $codes->partition($this->ateco->exists(...));

        $capital = ItalianNumber::toDecimalString($this->text($census['share_capital'] ?? null));
        $owners = $this->owners($this->list($census['persone_e_soci'] ?? null), is_numeric($capital) ? (float) $capital : 0.0);

        return [
            'sector' => $this->sector($primary),
            'activity_summary' => mb_substr($this->text($census['ambito_attivita'] ?? null), 0, 3000) ?: null,
            'ateco' => $this->ateco->names($known->values()->all()),
            'unknown_ateco' => $unknown->values()->all(),
            'owners' => $owners,
            'absent' => $client?->exists && $owners !== [] ? $this->absent($client, $owners) : [],
            ...$this->headcount($census),
        ];
    }

    /**
     * Addetti e data solo se scritti: un numero dubbio vale come assente.
     *
     * @param  array<array-key, mixed>  $census
     * @return array{employees_count: int|null, employees_counted_on: string|null}
     */
    private function headcount(array $census): array
    {
        $written = $this->text($census['addetti_totale'] ?? null);
        $count = preg_match('/^(\d{1,7}|\d{1,3}(\.\d{3})+)$/', $written) === 1 ? (int) str_replace('.', '', $written) : null;
        $date = $this->text($census['addetti_data'] ?? null);
        $date = preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $part) === 1
            && checkdate((int) $part[2], (int) $part[3], (int) $part[1])
            && $date <= now()->toDateString() ? $date : null;

        return ['employees_count' => $count, 'employees_counted_on' => $count === null ? null : $date];
    }

    /** Un dato scritto a mano non si tocca; quello di una visura cede solo a uno più recente. */
    private function newerHeadcount(Client $client, ?int $count, ?string $on): bool
    {
        if ($count === null || $client->employees_count === null) {
            return $count !== null;
        }

        return $client->employees_source === Client::HEADCOUNT_VISURA && $on !== null
            && ($client->employees_counted_on === null || $on > $client->employees_counted_on->toDateString());
    }

    /** «41 Costruzione di edifici…»: la divisione dice il settore meglio del codice intero. */
    public function sector(?string $code): ?string
    {
        $division = substr($this->code($code), 0, 2);
        $title = $division === '' ? null : $this->ateco->title($division);

        return $title === null ? null : mb_strimwidth($title, 0, 100, '…');
    }

    /** @return array<int, string> */
    public function codesIn(?string $text): array
    {
        return collect(preg_split('/[\s,;]+/', (string) $text) ?: [])->map($this->code(...))->filter()->unique()->values()->all();
    }

    /** @return array<int, string> i codici che non esistono in nessuna delle due classificazioni */
    public function unknownIn(?string $text): array
    {
        return array_values(array_filter($this->codesIn($text), fn (string $code): bool => ! $this->ateco->exists($code)));
    }

    /**
     * I codici secondari dell'azienda. Quelli delle unità locali non si toccano.
     *
     * @param  array<int, string>  $codes
     */
    public function saveCodes(Client $client, array $codes, bool $replace = true, string $source = ClientAtecoCode::SOURCE_VISURA): void
    {
        $codes = array_values(array_diff($codes, [$this->code($client->ateco_code)]));
        $own = $client->atecoCodes()->whereNull('client_site_id')->get();

        DB::transaction(function () use ($client, $codes, $own, $replace, $source): void {
            if ($replace) {
                $own->reject(fn (ClientAtecoCode $row): bool => in_array($this->code($row->code), $codes, true))->each->delete();
            }

            foreach (array_diff($codes, $own->map(fn (ClientAtecoCode $row): string => $this->code($row->code))->all()) as $code) {
                $client->atecoCodes()->create([
                    'tenant_id' => $client->tenant_id, 'code' => $code,
                    'description' => mb_strimwidth((string) $this->ateco->title($code), 0, 255, '…') ?: null,
                    'is_primary' => false, 'source' => $source,
                ]);
            }
        });

        $client->unsetRelation('atecoCodes');
    }

    /**
     * Aggiunge o aggiorna, non toglie: i documenti d'identità e i dati scritti
     * a mano restano dov'erano.
     *
     * @param  array<int, array<string, mixed>>  $owners
     * @return int quanti ne sono stati salvati
     */
    public function saveOwners(Client $client, array $owners, ?User $actor, ?int $documentId = null): int
    {
        return DB::transaction(function () use ($client, $owners, $actor, $documentId): int {
            $people = $client->people()->get();
            $companies = $client->participations()->where('direction', ClientParticipation::DIRECTION_IN)->get();
            $saved = 0;

            foreach ($owners as $owner) {
                $percent = is_numeric($owner['percent'] ?? null) ? round((float) $owner['percent'], 4) : null;

                if (($owner['kind'] ?? self::PERSON) === self::COMPANY) {
                    // Senza la quota una società socia non dice niente sul gruppo.
                    if ($percent === null) {
                        continue;
                    }

                    $this->saveCompany($client, $companies, $owner, $percent, $actor, $documentId);
                } else {
                    $this->savePerson($client, $people, $owner, $percent, $actor, $documentId);
                }

                $saved++;
            }

            return $saved;
        });
    }

    /**
     * Quello che arriva senza una persona davanti (la visura su Drive): entra
     * solo dove non c'è niente di scritto.
     *
     * @param  array<array-key, mixed>  $census
     */
    public function fillEmpty(Client $client, array $census, ?User $actor = null): void
    {
        $read = $this->propose($census, $client);

        $client->update(array_filter([
            'sector' => blank($client->sector) ? $read['sector'] : null,
            'activity_summary' => blank($client->activity_summary) ? $read['activity_summary'] : null,
        ]));

        if ($this->newerHeadcount($client, $read['employees_count'], $read['employees_counted_on'])) {
            $client->update([
                'employees_count' => $read['employees_count'],
                'employees_counted_on' => $read['employees_counted_on'],
                'employees_source' => Client::HEADCOUNT_VISURA,
            ]);
        }

        $this->saveCodes($client, array_column($read['ateco'], 'code'), replace: false);

        if ($client->people()->doesntExist() && $client->participations()->where('direction', ClientParticipation::DIRECTION_IN)->doesntExist()) {
            $this->saveOwners($client, $read['owners'], $actor);
        }
    }

    /**
     * @param  Collection<int, ClientPerson>  $people
     * @param  array<string, mixed>  $owner
     */
    private function savePerson(Client $client, Collection $people, array $owner, ?float $percent, ?User $actor, ?int $documentId): void
    {
        $code = FiscalCode::parse($owner['fiscal_code'] ?? null)?->value();
        // Due omonimi con codici diversi sono due persone.
        $person = $people->first(fn (ClientPerson $known): bool => $code !== null && filled($known->fiscal_code)
            ? strtoupper($known->fiscal_code) === $code
            : self::nameKey($known->full_name) === self::nameKey($owner['name']));
        $isNew = $person === null;
        $person ??= new ClientPerson(['full_name' => trim((string) $owner['name']), 'source' => ClientPerson::SOURCE_VISURA]);

        foreach (['is_administrator', 'is_legal_representative', 'is_shareholder'] as $role) {
            $person->{$role} = $person->{$role} || (bool) ($owner[$role] ?? false);
        }

        if ($person->is_shareholder && $percent !== null) {
            $person->ownership_percent = $percent;
        }

        $person->fiscal_code = $person->fiscal_code ?: $code;
        $person->role_title = $owner['role_title'] ?? null ?: $person->role_title;
        $person->source_document_id = $documentId ?? $person->source_document_id;
        $person->updated_by = $actor->id ?? $person->updated_by;

        if ($isNew) {
            $person->client_id = $client->id;
            $person->tenant_id = $client->tenant_id;
            $person->created_by = $actor?->id;
            $people->push($person);
        }

        $person->save();
    }

    /**
     * @param  Collection<int, ClientParticipation>  $companies
     * @param  array<string, mixed>  $owner
     */
    private function saveCompany(Client $client, Collection $companies, array $owner, float $percent, ?User $actor, ?int $documentId): void
    {
        $vat = CompanyTraits::digits($owner['vat_number'] ?? null) ?: null;
        $company = $companies->first(fn (ClientParticipation $known): bool => ($vat !== null && CompanyTraits::digits($known->participated_vat_number) === $vat)
            || self::nameKey($known->participated_name) === self::nameKey($owner['name']));

        if ($company === null) {
            $company = new ClientParticipation([
                'direction' => ClientParticipation::DIRECTION_IN, 'participated_name' => trim((string) $owner['name']),
                'source' => ClientParticipation::SOURCE_VISURA,
            ]);
            $company->owner_client_id = $client->id;
            $company->tenant_id = $client->tenant_id;
            $company->created_by = $actor?->id;
            $companies->push($company);
        }

        $company->participated_vat_number ??= $vat;
        $company->ownership_percent = $percent;
        $company->source_document_id = $documentId ?? $company->source_document_id;
        $company->updated_by = $actor->id ?? $company->updated_by;

        // Se la socia è già fra i clienti che questa persona vede, i suoi
        // bilanci entrano nel calcolo della dimensione.
        if ($company->participated_client_id === null && $vat !== null && $actor !== null) {
            $linked = Client::query()->visibleTo($actor)->whereKeyNot($client->id)->where('vat_number', $vat)->value('id');
            $taken = $linked !== null && $client->participations()->where('participated_client_id', $linked)->exists();
            $company->participated_client_id = $taken ? null : $linked;
        }

        $company->save();
    }

    /**
     * Una riga per persona: chi amministra e possiede sta in una sola.
     *
     * @param  array<int, mixed>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function owners(array $rows, float $capital): array
    {
        $owners = [];

        foreach (array_slice($rows, 0, self::MAX_OWNERS) as $row) {
            $name = is_array($row) ? mb_substr($this->text($row['nome'] ?? null), 0, 255) : '';

            if ($name === '') {
                continue;
            }

            $roles = array_map(fn (mixed $role): string => mb_strtolower($this->text($role)), $this->list($row['ruoli'] ?? null));
            $kind = ($row['tipo'] ?? null) === self::COMPANY ? self::COMPANY : self::PERSON;
            [$percent, $computed] = $this->percent($row, $capital);
            $shareholder = in_array('socio', $roles, true) || $percent !== null;
            $key = $kind.self::nameKey($name);
            $known = $owners[$key] ?? null;

            $owners[$key] = [
                'kind' => $kind,
                'name' => $known['name'] ?? $name,
                'is_administrator' => ($known['is_administrator'] ?? false) || in_array('amministratore', $roles, true),
                'is_legal_representative' => ($known['is_legal_representative'] ?? false) || in_array('legale_rappresentante', $roles, true),
                'is_shareholder' => ($known['is_shareholder'] ?? false) || $shareholder,
                'role_title' => ($known['role_title'] ?? null) ?? (mb_substr($this->text($row['carica'] ?? null), 0, 255) ?: null),
                'percent' => ($known['percent'] ?? null) ?? $percent,
                'percent_computed' => ($known['percent'] ?? null) === null ? $computed : $known['percent_computed'],
                'vat_number' => $kind === self::COMPANY ? (CompanyTraits::digits($this->text($row['codice_fiscale'] ?? null)) ?: null) : null,
                'fiscal_code' => ($known['fiscal_code'] ?? null) ?? ($kind === self::PERSON ? FiscalCode::parse($this->text($row['codice_fiscale'] ?? null))?->value() : null),
            ];
        }

        return array_values($owners);
    }

    /**
     * La percentuale scritta, o quella che viene dal valore della quota.
     *
     * @param  array<array-key, mixed>  $row
     * @return array{0: float|null, 1: bool}
     */
    private function percent(array $row, float $capital): array
    {
        $valid = fn (?float $percent): bool => $percent !== null && $percent > 0 && $percent <= 100;

        $written = self::toPercent($this->text($row['percentuale'] ?? null));

        if (is_numeric($written) && $valid((float) $written)) {
            return [round((float) $written, 4), false];
        }

        $nominal = ItalianNumber::toDecimalString($this->text($row['valore_quota'] ?? null));
        $computed = is_numeric($nominal) && $capital > 0 ? round((float) $nominal / $capital * 100, 4) : null;

        return $valid($computed) ? [$computed, true] : [null, false];
    }

    /**
     * Chi è in scheda come socio o amministratore e la visura non nomina.
     *
     * @param  array<int, array<string, mixed>>  $owners
     * @return array<int, string>
     */
    private function absent(Client $client, array $owners): array
    {
        $read = array_map(fn (array $owner): string => self::nameKey($owner['name']), $owners);

        return $client->people()->where(fn ($query) => $query->where('is_administrator', true)->orWhere('is_legal_representative', true)->orWhere('is_shareholder', true))
            ->pluck('full_name')
            ->concat($client->participations()->where('direction', ClientParticipation::DIRECTION_IN)->pluck('participated_name'))
            ->reject(fn (string $name): bool => in_array(self::nameKey($name), $read, true))
            ->values()->all();
    }

    /** «ROSSI MARIO» e «Mario Rossi» sono la stessa persona; «S.R.L.» e «srl» la stessa forma. */
    private static function nameKey(?string $name): string
    {
        $words = explode(' ', trim(CompanyTraits::words(str_replace('.', '', (string) $name))));
        sort($words);

        return implode(' ', $words);
    }

    /** «33,333%» e «33.333» sono un terzo: in una quota il punto non separa le migliaia. */
    public static function toPercent(string $value): string
    {
        return str_replace([',', '%', ' '], ['.', '', ''], $value);
    }

    private function code(mixed $code): string
    {
        $code = is_scalar($code) ? $this->ateco->normalize((string) $code) : '';

        return preg_match('/^\d{2}(\.\d{1,2}){0,2}$/', $code) === 1 ? $code : '';
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** @return array<int, mixed> */
    private function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }
}
