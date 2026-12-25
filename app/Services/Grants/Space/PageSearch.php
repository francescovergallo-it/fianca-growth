<?php

namespace App\Services\Grants\Space;

/**
 * Quali pagine mandare al modello per una domanda.
 *
 * È una ricerca per parole, senza AI e senza costo. Una parola rara pesa più
 * di una che sta ovunque; se tutto entra nello spazio, si manda tutto.
 *
 * @phpstan-type Page array{ref: string, page: int, text: string}
 */
class PageSearch
{
    public const CHARS_PER_TOKEN = 3;

    private const MAX_TERMS = 30;

    /** Le pagine migliori si portano dietro la seguente: un articolo va a capo. */
    private const WITH_NEXT = 4;

    /** Chi chiede se può partecipare deve vedere anche i requisiti generali, spesso scritti in un allegato. */
    private const ELIGIBILITY = '/(*UCP)\\b(?:partecipa|beneficiar|requisit|adesion|aderi|proponent|candidar|(?:può|possono|posso)\\b.*\\b(?:accedere|presentare|richiedere))/u';

    private const REQUIREMENTS = 'requisiti soggetti beneficiari proponenti contabilità ordinaria bilanci approvati iscrizione registro';

    private const REQUIREMENT_PAGES = 5;

    private const COMMON = [
        'alla', 'alle', 'agli', 'allo', 'anche', 'avviso', 'bando', 'come', 'cosa', 'dalla', 'dalle', 'dagli', 'della', 'delle', 'degli', 'dello',
        'deve', 'devono', 'dice', 'dove', 'essere', 'fare', 'hanno', 'nella', 'nelle', 'negli', 'nello', 'ogni', 'oppure', 'perché', 'possono',
        'puoi', 'qual', 'quale', 'quali', 'quando', 'quanto', 'quanti', 'quella', 'quello', 'questa', 'questo', 'sono', 'sulla', 'sulle', 'tutti', 'tutte',
    ];

    /** Radici che stanno in quasi ogni domanda su un bando: da sole non dicono di che cosa si parla. */
    private const GENERIC = '/\\\\b(?:spes|ammess|ammiss|ammett|ammonta|preved|previst|contribut|impres|aziend|domand|bandi|requisit|richied|richiest|investiment|progett|finanzia|possibil|può|posso)/u';

    private const GENERIC_WEIGHT = 0.25;

    /**
     * @param  list<Page>  $pages
     * @return list<Page> nell'ordine in cui stanno nei documenti
     */
    public function select(array $pages, string $question, int $maxTokens): array
    {
        $weights = array_map(fn (array $page): int => intdiv(mb_strlen($page['text']), self::CHARS_PER_TOKEN) + 10, $pages);

        if (array_sum($weights) <= $maxTokens) {
            return $pages;
        }

        $scores = $this->scores($pages, $question);
        arsort($scores);
        $order = array_keys(array_filter($scores, fn (float $score): bool => $score > 0));
        $wanted = preg_match(self::ELIGIBILITY, mb_strtolower($question)) === 1 ? $this->requirementPages($pages) : [];

        foreach ($order as $position => $index) {
            $wanted[] = $index;

            if ($position < self::WITH_NEXT && ($pages[$index + 1]['ref'] ?? null) === $pages[$index]['ref']) {
                $wanted[] = $index + 1;
            }
        }

        // Finite le pagine che c'entrano, si riempie dall'inizio: lì ci sono definizioni e indice.
        $chosen = [];
        $used = 0;

        foreach (array_unique([...$wanted, ...array_keys($pages)]) as $index) {
            if ($used + $weights[$index] <= $maxTokens) {
                $chosen[] = $index;
                $used += $weights[$index];
            }
        }

        sort($chosen);

        return array_map(fn (int $index): array => $pages[$index], $chosen);
    }

    /**
     * La migliore di ogni documento: un allegato non deve sparire dietro l'Avviso.
     *
     * @param  list<Page>  $pages
     * @return list<int>
     */
    private function requirementPages(array $pages): array
    {
        $scores = array_filter($this->scores($pages, self::REQUIREMENTS), fn (float $score): bool => $score > 0);
        arsort($scores);
        $best = [];

        foreach (array_keys($scores) as $index) {
            $best[$pages[$index]['ref']] ??= $index;
        }

        return array_slice(array_values($best), 0, self::REQUIREMENT_PAGES);
    }

    /**
     * @param  list<Page>  $pages
     * @return array<int, float>
     */
    private function scores(array $pages, string $question): array
    {
        $scores = array_fill(0, count($pages), 0.0);
        $texts = array_map(fn (array $page): string => mb_strtolower($page['text']), $pages);

        foreach ($this->patterns($question) as $pattern) {
            $hits = array_filter(array_map(fn (string $text): int => (int) preg_match_all($pattern, $text), $texts));

            if ($hits === []) {
                continue;
            }

            $rarity = log(1 + count($pages) / count($hits));

            foreach ($hits as $index => $count) {
                // La decima ripetizione non vale quanto la prima.
                $scores[$index] += $rarity * $count / ($count + 1.5);
            }
        }

        return $scores;
    }

    /**
     * Quanto due domande dicono la stessa cosa, da 0 a 1: la parte di parole
     * in comune, dove «consulenza» conta più di «spese» e «ammesse».
     */
    public function likeness(string $one, string $other): float
    {
        [$first, $second] = [$this->patterns($one), $this->patterns($other)];

        if ($first === [] || $second === []) {
            return 0.0;
        }

        $weigh = fn (array $patterns): float => array_sum(array_map(
            fn (string $pattern): float => preg_match(self::GENERIC, $pattern) === 1 ? self::GENERIC_WEIGHT : 1.0, $patterns
        ));
        $in = fn (array $patterns, string $text): float => $weigh(array_filter($patterns, fn (string $pattern): bool => preg_match($pattern, mb_strtolower($text)) === 1));

        return ($in($first, $other) + $in($second, $one)) / ($weigh($first) + $weigh($second));
    }

    /** @return list<string> */
    private function patterns(string $question): array
    {
        $question = mb_strtolower($question);
        $patterns = [];

        // «articolo 7» e «art. 7» sono la stessa cosa.
        preg_match_all('/\b(?:art(?:icolo|\.)?|allegato)\s*(\d+)/u', $question, $references, PREG_SET_ORDER);

        foreach ($references as $reference) {
            $patterns[] = str_starts_with($reference[0], 'all')
                ? '/\ballegato\s+(?:n\.?\s*)?'.$reference[1].'\b/u'
                : '/\bart(?:icolo|\.)?\s*'.$reference[1].'\b/u';
        }

        foreach (preg_split('/[^\p{L}\p{N}.]+/u', $question) ?: [] as $word) {
            $word = trim($word, '.');

            if (in_array($word, self::COMMON, true)) {
                continue;
            }

            if (preg_match('/^\d[\d.]+$/', $word) === 1) {
                $patterns[] = '/(?<!\d)'.preg_quote($word, '/').'(?!\d)/u';
            } elseif (mb_strlen($word) >= 3) {
                // Singolare e plurale, maschile e femminile: basta la radice.
                $root = mb_strlen($word) > 5 ? mb_substr($word, 0, mb_strlen($word) - 1) : $word;
                $patterns[] = '/(*UCP)\b'.preg_quote($root, '/').'/u';
            }
        }

        return array_slice(array_values(array_unique($patterns)), 0, self::MAX_TERMS);
    }
}
