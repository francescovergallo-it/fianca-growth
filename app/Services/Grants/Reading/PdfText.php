<?php

namespace App\Services\Grants\Reading;

use App\Models\GrantProgramDocument;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;
use Throwable;

/**
 * Il testo di un PDF, pagina per pagina.
 *
 * Non serve a leggere il bando (lo fa il modello, che vede anche le scansioni)
 * ma a controllare che il passaggio citato stia davvero in quella pagina.
 */
class PdfText
{
    /** Oltre, estrarre il testo costa più memoria di quanta ne valga il controllo. */
    private const MAX_BYTES = 12 * 1024 * 1024;

    /** Sotto questa media per pagina non è testo: è il timbro su una fotografia. */
    private const MIN_CHARS_PER_PAGE = 40;

    /** Due parole si trovano ovunque: non provano niente. */
    private const MIN_PASSAGE = 8;

    /**
     * @return array{status: string, pages: array<int, string>, texts: array<int, string>, count: int|null} pagine numerate da 1: `pages` ridotte per il confronto, `texts` come sono scritte
     */
    public function read(string $content): array
    {
        $unknown = ['status' => GrantProgramDocument::TEXT_UNKNOWN, 'pages' => [], 'texts' => [], 'count' => null];

        if (strlen($content) > self::MAX_BYTES) {
            return $unknown;
        }

        try {
            $config = new Config;
            $config->setRetainImageContent(false);
            $pages = [];
            $texts = [];

            foreach (array_values((new Parser([], $config))->parseContent($content)->getPages()) as $index => $page) {
                try {
                    $texts[$index + 1] = trim(mb_scrub($page->getText()));
                    $pages[$index + 1] = $this->reduce($texts[$index + 1]);
                } catch (Throwable) {
                    $texts[$index + 1] = '';
                    $pages[$index + 1] = '';
                }
            }
        } catch (Throwable) {
            return $unknown;
        }

        if ($pages === []) {
            return $unknown;
        }

        $average = array_sum(array_map(strlen(...), $pages)) / count($pages);

        return [
            'status' => $average < self::MIN_CHARS_PER_PAGE ? GrantProgramDocument::TEXT_SCAN : GrantProgramDocument::TEXT_READABLE,
            'pages' => $pages,
            'texts' => $texts,
            'count' => count($pages),
        ];
    }

    /**
     * Il testo può sostituire il PDF? No se qualche pagina è una fotografia, o
     * se le parole escono attaccate o illeggibili.
     *
     * @param  array{status: string, pages: array<int, string>, texts: array<int, string>}  $read
     */
    public function isReliable(array $read): bool
    {
        if ($read['status'] !== GrantProgramDocument::TEXT_READABLE) {
            return false;
        }

        $empty = count(array_filter($read['pages'], fn (string $page): bool => strlen($page) < self::MIN_CHARS_PER_PAGE));
        $text = implode(' ', $read['texts']);
        $words = preg_match_all('/\S+/u', $text);
        $common = preg_match_all('/(*UCP)\b(di|del|della|dei|delle|il|la|le|per|e|in|a|con)\b/iu', $text);

        return $empty <= max(1, intdiv(count($read['pages']), 10)) && $common >= $words * 0.05;
    }

    /** Il testo com'è scritto, per leggerci date e frasi. Null se non si estrae. */
    public function plain(string $content): ?string
    {
        if (strlen($content) > self::MAX_BYTES) {
            return null;
        }

        try {
            $config = new Config;
            $config->setRetainImageContent(false);

            return mb_scrub((new Parser([], $config))->parseContent($content)->getText());
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * In che pagina sta il passaggio. Null se non si ritrova.
     *
     * @param  array<int, string>  $pages
     */
    public function locate(string $passage, int $page, array $pages): ?int
    {
        $needle = $this->reduce($passage);

        if (strlen($needle) < self::MIN_PASSAGE) {
            return null;
        }

        if (str_contains($pages[$page] ?? '', $needle)) {
            return $page;
        }

        $found = array_keys(array_filter($pages, fn (string $text): bool => str_contains($text, $needle)));
        usort($found, fn (int $a, int $b): int => abs($a - $page) <=> abs($b - $page));

        return $found[0] ?? null;
    }

    /**
     * Come `locate`, ma sulle pagine come sono scritte.
     *
     * @param  array<int, string>  $texts
     */
    public function find(string $passage, int $page, array $texts): ?int
    {
        return $this->locate($passage, $page, array_map($this->reduce(...), $texts));
    }

    /** Solo lettere e cifre: spazi, a capo e trattini nei PDF non sono affidabili. */
    private function reduce(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(mb_scrub($text)));
    }
}
