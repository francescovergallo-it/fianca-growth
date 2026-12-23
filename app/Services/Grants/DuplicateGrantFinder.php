<?php

namespace App\Services\Grants;

use App\Models\GrantProgram;
use Illuminate\Support\Str;

/**
 * Bandi del catalogo che potrebbero essere quello che si sta per creare.
 *
 * Stesso link ufficiale, stesso codice, oppure stesso titolo ed edizione. Il
 * titolo si confronta intero: «Misura» e «Misura JTF» sono due bandi diversi.
 * Con due edizioni scritte e diverse, titolo e link non bastano: molti enti
 * pubblicano ogni edizione sulla stessa pagina.
 */
class DuplicateGrantFinder
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    public function find(array $data): array
    {
        $url = $this->url($data['official_url'] ?? null);
        $code = $this->text($data['code'] ?? null);
        $name = $this->text($data['name'] ?? null);
        $edition = $this->text($data['edition'] ?? null);

        $found = [];

        $programs = GrantProgram::query()->orderBy('name')
            ->get(['id', 'name', 'edition', 'code', 'territory', 'official_url']);

        foreach ($programs as $program) {
            $otherEdition = $this->text($program->edition);
            $sameEdition = $edition === '' || $otherEdition === '' || $edition === $otherEdition;

            $reason = match (true) {
                $code !== '' && $code === $this->text($program->code) && $sameEdition => 'stesso codice',
                $url !== '' && $url === $this->url($program->official_url) && $sameEdition => 'stesso link ufficiale',
                $name !== '' && $name === $this->text($program->name) && $sameEdition => 'stesso titolo',
                default => null,
            };

            if ($reason !== null) {
                $found[] = [
                    'id' => $program->id,
                    'name' => $program->name,
                    'edition' => $program->edition,
                    'territory' => $program->territory,
                    'reason' => $reason,
                ];
            }
        }

        return $found;
    }

    private function text(mixed $value): string
    {
        return is_scalar($value) ? Str::slug((string) $value) : '';
    }

    /**
     * Lo stesso indirizzo scritto in modi diversi: protocollo, www, barra
     * finale, ancora e parametri di tracciamento.
     */
    private function url(mixed $value): string
    {
        $parts = is_string($value) ? parse_url(trim($value)) : false;

        if (! is_array($parts) || ! isset($parts['host'])) {
            return '';
        }

        parse_str($parts['query'] ?? '', $query);
        $query = array_filter($query, fn ($key): bool => ! str_starts_with((string) $key, 'utm_'), ARRAY_FILTER_USE_KEY);
        ksort($query);

        return preg_replace('/^www\./', '', strtolower($parts['host']))
            .rtrim($parts['path'] ?? '', '/')
            .($query === [] ? '' : '?'.http_build_query($query));
    }
}
