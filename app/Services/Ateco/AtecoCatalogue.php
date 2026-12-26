<?php

namespace App\Services\Ateco;

use Illuminate\Support\Str;
use RuntimeException;

/**
 * La classificazione ATECO ufficiale, com'è pubblicata da Istat: codici e
 * titoli 2025 e 2022, corrispondenze fra le due, note e indice delle attività.
 *
 * I dati stanno in `resources/data/ateco` e si rifanno con `build.py` quando
 * Istat pubblica un aggiornamento.
 */
class AtecoCatalogue
{
    public const V2025 = '2025';

    public const V2022 = '2022';

    private const MAX_RESULTS = 40;

    /** @var array<string, mixed> */
    private array $files = [];

    /** @var array<int|string, array<int|string, array<int, string>>>|null versione => codice => codici dell'altra versione */
    private ?array $links = null;

    public function title(string $code, ?string $version = null): ?string
    {
        $title = $version === null
            ? $this->codes(self::V2025)[$code] ?? $this->codes(self::V2022)[$code] ?? null
            : $this->codes($version)[$code] ?? null;

        // I titoli dei livelli alti del 2022 sono tutti in maiuscolo.
        return $title !== null && $title === mb_strtoupper($title) ? Str::ucfirst(mb_strtolower($title)) : $title;
    }

    /** @return array<int, string> */
    public function versionsOf(string $code): array
    {
        return array_values(array_filter([self::V2025, self::V2022], fn (string $version): bool => isset($this->codes($version)[$code])));
    }

    public function exists(string $code): bool
    {
        return $this->versionsOf($code) !== [];
    }

    /**
     * Quale classificazione usa un elenco. Null se i codici valgono in entrambe
     * e il testo citato non basta a dirlo.
     *
     * @param  array<int, string>  $codes
     */
    public function versionOf(array $codes, string $text = ''): ?string
    {
        $only = [self::V2025 => 0, self::V2022 => 0];
        $text = Str::slug($text);

        foreach ($codes as $code) {
            $versions = $this->versionsOf($code);

            if (count($versions) === 1) {
                $only[$versions[0]]++;

                continue;
            }

            [$new, $old] = [Str::slug((string) $this->title($code, self::V2025)), Str::slug((string) $this->title($code, self::V2022))];

            if ($versions !== [] && $new !== $old) {
                $isNew = str_contains($text, $new);
                $isOld = str_contains($text, $old);
                // Un titolo può contenere l'altro: vale quello più lungo.
                $only[self::V2025] += (int) ($isNew && ! ($isOld && str_contains($old, $new)));
                $only[self::V2022] += (int) ($isOld && ! ($isNew && str_contains($new, $old)));
            }
        }

        return match (true) {
            $only[self::V2025] > 3 * $only[self::V2022] => self::V2025,
            $only[self::V2022] > 3 * $only[self::V2025] => self::V2022,
            default => null,
        };
    }

    /**
     * @param  array<int, string>  $codes
     * @return array<int, array{code: string, title: string|null}>
     */
    public function names(array $codes, ?string $version = null): array
    {
        return array_map(fn (string $code): array => [
            'code' => $code,
            'title' => ($version === null ? null : $this->title($code, $version)) ?? $this->title($code),
        ], array_values($codes));
    }

    /**
     * I codici diversi che nell'altra classificazione coprono le stesse attività.
     *
     * @return array<int, string>
     */
    public function linked(string $code, ?string $from = null): array
    {
        if ($this->links === null) {
            $this->links = [self::V2025 => [], self::V2022 => []];

            foreach ($this->file('codes')['links'] as [$new, $old]) {
                if ($new !== $old) {
                    $this->links[self::V2025][$new][] = $old;
                    $this->links[self::V2022][$old][] = $new;
                }
            }
        }

        return array_values(array_unique($from === null
            ? [...$this->links[self::V2025][$code] ?? [], ...$this->links[self::V2022][$code] ?? []]
            : $this->links[$from][$code] ?? []));
    }

    /**
     * Cerca per codice o per attività: «62.10», «programmazione informatica».
     *
     * @return array{results: array<int, array<string, mixed>>, more: bool}
     */
    public function search(string $query): array
    {
        $query = trim($query);
        $found = [];

        if (preg_match('/^\d{2}(\.?\d){0,4}\.?$/', $query) === 1) {
            $prefix = $this->normalize($query);

            foreach ([self::V2025, self::V2022] as $version) {
                foreach (array_keys($this->codes($version)) as $code) {
                    if (str_starts_with((string) $code, $prefix)) {
                        $found[(string) $code] ??= [];
                    }
                }
            }

            ksort($found, SORT_STRING);
        } elseif (($words = self::words($query)) !== []) {
            $score = [];

            foreach ([self::V2025, self::V2022] as $version) {
                foreach ($this->codes($version) as $code => $title) {
                    if (strlen((string) $code) > 1 && self::contains($title, $words)) {
                        $found[(string) $code] ??= [];
                        // Prima i codici in vigore, poi quelli completi.
                        $score[(string) $code] ??= ($version === self::V2025 ? 0 : 200) + (strlen((string) $code) === 8 ? 0 : 50) + min(40, intdiv(mb_strlen($title), 5));
                    }
                }
            }

            foreach ($this->file('index') as [$entry, $code]) {
                if (self::contains($entry, $words)) {
                    $found[$code][] = $entry;
                    $score[$code] = min($score[$code] ?? 999, 20 + min(40, intdiv(mb_strlen($entry), 5)));
                }
            }

            uksort($found, fn (int|string $a, int|string $b): int => [$score[$a], (string) $a] <=> [$score[$b], (string) $b]);
        }

        return [
            'results' => array_map(
                fn (int|string $code, array $entries): array => $this->card((string) $code) + ['entries' => array_slice($entries, 0, 5)],
                array_slice(array_keys($found), 0, self::MAX_RESULTS),
                array_slice(array_values($found), 0, self::MAX_RESULTS),
            ),
            'more' => count($found) > self::MAX_RESULTS,
        ];
    }

    /** «6210» e «62.10.» sono «62.10». */
    public function normalize(string $code): string
    {
        return implode('.', str_split((string) preg_replace('/\D/', '', $code), 2));
    }

    /** @return array<string, mixed> */
    private function card(string $code): array
    {
        $versions = $this->versionsOf($code);
        [$new, $old] = [$this->title($code, self::V2025), $this->title($code, self::V2022)];
        $links = [];

        foreach ($versions as $version) {
            $other = $version === self::V2025 ? self::V2022 : self::V2025;
            $links[] = ['version' => $other, 'codes' => $this->names($this->linked($code, $version), $other)];
        }

        return [
            'code' => $code,
            'title' => $new ?? $old,
            // Lo stesso numero può voler dire un'altra cosa nella versione precedente.
            'old_title' => $new !== null && $old !== null && Str::slug($new) !== Str::slug($old) ? $old : null,
            'versions' => $versions,
            'links' => array_values(array_filter($links, fn (array $link): bool => $link['codes'] !== [])),
            'notes' => $this->file('notes')[$code] ?? null,
        ];
    }

    /** @return array<int, string> parole tronche, per trovare anche plurali e femminili */
    private static function words(string $text): array
    {
        $words = array_filter(explode('-', Str::slug($text)), fn (string $word): bool => strlen($word) >= 3);

        return array_values(array_map(fn (string $word): string => strlen($word) > 4 ? substr($word, 0, -1) : $word, $words));
    }

    /** @param  array<int, string>  $words */
    private static function contains(string $text, array $words): bool
    {
        $text = '-'.Str::slug($text);

        foreach ($words as $word) {
            if (! str_contains($text, '-'.$word)) {
                return false;
            }
        }

        return true;
    }

    /** @return array<int|string, string> */
    private function codes(string $version): array
    {
        return $this->file('codes')[$version];
    }

    /** @return array<int|string, mixed> */
    private function file(string $name): array
    {
        return $this->files[$name] ??= json_decode(
            file_get_contents(resource_path("data/ateco/{$name}.json")) ?: throw new RuntimeException("Archivio ATECO mancante: {$name}."),
            true, flags: JSON_THROW_ON_ERROR
        );
    }
}
