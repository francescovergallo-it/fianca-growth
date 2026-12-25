<?php

namespace App\Services\Grants\Sources;

use App\Services\Grants\Reading\DownloadRefused;
use App\Services\Grants\Reading\PublicFileClient;

/**
 * Quello che un sito chiede ai programmi automatici (robots.txt).
 *
 * Un divieto si rispetta e si riferisce. Se il file manca non c'è divieto.
 */
class RobotsRules
{
    /** @var array<string, array<int, array{0: bool, 1: string}>> */
    private array $rules = [];

    public function __construct(private readonly PublicFileClient $client) {}

    public function allows(string $url): bool
    {
        $parts = parse_url($url) ?: [];
        $origin = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '');
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');

        $this->rules[$origin] ??= $this->read($origin);
        $best = [true, ''];

        // Vale la regola più lunga; a pari lunghezza il permesso.
        foreach ($this->rules[$origin] as [$allow, $prefix]) {
            if (preg_match($this->pattern($prefix), $path) === 1
                && (strlen($prefix) > strlen($best[1]) || (strlen($prefix) === strlen($best[1]) && $allow))) {
                $best = [$allow, $prefix];
            }
        }

        return $best[0];
    }

    /** @return array<int, array{0: bool, 1: string}> */
    private function read(string $origin): array
    {
        try {
            $text = $this->client->get($origin.'/robots.txt')['response']->body();
        } catch (DownloadRefused) {
            return [];
        }

        $groups = ['*' => [], 'fiancaradar' => []];
        $agents = [];
        $inRules = false;

        foreach (preg_split('/\R/', mb_substr(mb_scrub($text), 0, 100_000)) ?: [] as $line) {
            if (preg_match('/^\s*(user-agent|allow|disallow)\s*:\s*([^#]*)/i', $line, $m) !== 1) {
                continue;
            }

            $value = trim($m[2]);

            if (strtolower($m[1]) === 'user-agent') {
                $agents = $inRules ? [] : $agents;
                $agents[] = strtolower($value);
                $inRules = false;

                continue;
            }

            $inRules = true;

            // Alcuni portali scrivono l'indirizzo intero invece del percorso.
            $value = str_starts_with($value, $origin) ? substr($value, strlen($origin)) : $value;

            if ($value === '') {
                continue;
            }

            foreach (array_intersect($agents, array_keys($groups)) as $agent) {
                $groups[$agent][] = [strtolower($m[1]) === 'allow', $value];
            }
        }

        return $groups['fiancaradar'] !== [] ? $groups['fiancaradar'] : $groups['*'];
    }

    private function pattern(string $prefix): string
    {
        $end = str_ends_with($prefix, '$');
        $pattern = str_replace('\*', '.*', preg_quote($end ? substr($prefix, 0, -1) : $prefix, '~'));

        return '~^'.$pattern.($end ? '$' : '').'~';
    }
}
