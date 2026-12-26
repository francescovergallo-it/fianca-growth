<?php

namespace App\Services\Grants\Fit;

use App\Enums\CompanySizeClass;
use App\Models\Client;
use App\Services\Ateco\AtecoCatalogue;
use Illuminate\Support\Str;

/**
 * Quello che di un'azienda si confronta con un bando: dimensione, codici
 * ATECO, luoghi.
 */
class CompanyTraits
{
    public function __construct(private readonly AtecoCatalogue $ateco) {}

    /**
     * Quella CALCOLATA dai bilanci vince: la dichiarata ammette anche
     * «startup», che non è una dimensione.
     */
    public function size(Client $client): ?CompanySizeClass
    {
        return CompanySizeClass::tryFrom((string) $client->company_size_computed)
            ?? CompanySizeClass::tryFrom((string) $client->company_size);
    }

    /**
     * Visura, effettivo, secondari, unità locali.
     *
     * Le società non aggiornano il codice quando l'attività cambia: con il
     * solo codice della visura si scarterebbero misure adatte.
     *
     * @return array<int, string>
     */
    public function atecoCodes(Client $client): array
    {
        return collect([$client->ateco_code, $client->ateco_effective_code])
            ->concat($client->atecoCodes->pluck('code'))
            ->concat($client->sites->pluck('ateco_code'))
            ->filter(fn (mixed $code): bool => self::digits($code) !== '')
            ->map(fn (mixed $code): string => (string) $code)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Quale codice dell'azienda rientra nell'elenco.
     *
     * Per PREFISSO: i bandi elencano divisioni («10», «25.6») e l'azienda ha
     * il codice completo («10.71.20»).
     *
     * @param  array<int, string>  $codes
     */
    public function matchingAteco(Client $client, array $codes): ?string
    {
        return $this->firstCode($client, $codes, fn (string $own, string $listed): bool => str_starts_with($own, $listed));
    }

    /**
     * Un codice fra quelli esclusi. Se è solo secondario l'azienda può
     * partecipare con l'attività principale: va guardato, non scartato.
     *
     * @param  array<int, string>  $codes
     * @return array{code: string, partial: bool}|null
     */
    public function excludedAteco(Client $client, array $codes): ?array
    {
        $code = $this->matchingAteco($client, $codes);

        if ($code === null) {
            return null;
        }

        $listed = array_filter(array_map(self::digits(...), $codes));
        $free = array_filter($this->atecoCodes($client), fn (string $own): bool => array_filter(
            $listed, fn (string $excluded): bool => str_starts_with(self::digits($own), $excluded)
        ) === []);

        return ['code' => $code, 'partial' => $this->isSecondary($client, $code) && $free !== []];
    }

    public function isSecondary(Client $client, string $code): bool
    {
        return ! in_array($code, [$client->ateco_code, $client->ateco_effective_code], true);
    }

    /**
     * Il codice dell'azienda è più generico di uno in elenco: non si sa se ci rientra.
     *
     * @param  array<int, string>  $codes
     */
    public function vagueAteco(Client $client, array $codes): ?string
    {
        return $this->firstCode($client, $codes, fn (string $own, string $listed): bool => $own !== $listed && str_starts_with($listed, $own));
    }

    /**
     * Il codice dell'azienda e uno in elenco si corrispondono, ma in due
     * classificazioni diverse: 62.01 del 2022 è 62.10 del 2025. La
     * corrispondenza può essere parziale, quindi va guardata.
     *
     * @param  array<int, string>  $codes
     * @return array{own: string, linked: string}|null
     */
    public function linkedAteco(Client $client, array $codes): ?array
    {
        $listed = array_filter(array_map(self::digits(...), $codes));

        foreach ($this->atecoCodes($client) as $own) {
            foreach ($this->ateco->linked($this->ateco->normalize($own)) as $linked) {
                foreach ($listed as $code) {
                    if (str_starts_with($linked, $code) || str_starts_with($code, $linked)) {
                        return ['own' => $own, 'linked' => $linked];
                    }
                }
            }
        }

        return null;
    }

    /**
     * Il luogo dell'azienda nominato nel territorio del bando: «region»,
     * «province» o «city». Nullo se nessuno corrisponde.
     *
     * Contano anche le unità locali: i bandi guardano dove si fa
     * l'investimento, non dove è la sede legale.
     */
    public function placeIn(Client $client, ?string $territory): ?string
    {
        $text = self::words($territory);

        if ($text === '  ') {
            return null;
        }

        $places = $this->places($client);

        $named = fn (array $names): bool => collect($names)->contains(
            // Per parole intere, nei due versi: «ta» non è in «Basilicata».
            fn (string $name): bool => str_contains($text, self::words($name)) || str_contains(self::words($name), $text)
        );

        return match (true) {
            $named($places['city']) => 'city',
            // Le sigle solo in maiuscolo: «le», «al» e «no» sono anche parole.
            collect($places['province'])->contains(fn (string $code): bool => preg_match('/\b'.preg_quote($code, '/').'\b/u', (string) $territory) === 1) => 'province',
            $named($places['region']) => 'region',
            default => null,
        };
    }

    public function hasPlaces(Client $client): bool
    {
        return collect($this->places($client))->flatten()->isNotEmpty();
    }

    /**
     * @return array{region: array<int, string>, province: array<int, string>, city: array<int, string>}
     */
    private function places(Client $client): array
    {
        /** @var array<string, string> $map */
        $map = (array) config('finanza.territory.province_to_region', []);
        $provinces = [$client->province, $client->registered_office_province, ...$client->sites->pluck('province')->all()];
        $codes = array_values(array_unique(array_filter(array_map(fn (mixed $p): string => strtoupper(trim((string) $p)), $provinces))));

        $clean = fn (array $values): array => array_values(array_unique(array_filter(array_map(fn (mixed $v): string => trim((string) $v), $values))));

        return [
            'region' => $clean([...$client->sites->pluck('region')->all(), ...array_map(fn (string $code): ?string => $map[$code] ?? null, $codes)]),
            'province' => $codes,
            'city' => $clean([$client->city, $client->registered_office_city, ...$client->sites->pluck('city')->all()]),
        ];
    }

    /**
     * @param  array<int, string>  $codes
     * @param  callable(string, string): bool  $matches
     */
    private function firstCode(Client $client, array $codes, callable $matches): ?string
    {
        $listed = array_filter(array_map(self::digits(...), $codes));

        foreach ($this->atecoCodes($client) as $own) {
            foreach ($listed as $code) {
                if ($matches(self::digits($own), $code)) {
                    return $own;
                }
            }
        }

        return null;
    }

    public static function digits(mixed $code): string
    {
        return rtrim((string) preg_replace('/[^0-9.]/', '', (string) $code), '.');
    }

    /** « emilia romagna »: senza accenti e segni, con gli spazi ai bordi. */
    public static function words(?string $text): string
    {
        return ' '.trim((string) preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii((string) $text)))).' ';
    }
}
