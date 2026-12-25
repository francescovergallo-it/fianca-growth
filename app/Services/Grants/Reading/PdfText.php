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
     * @return array{status: string, pages: array<int, string>, count: int|null} pagine numerate da 1, testo già ridotto
     */
    public function read(string $content): array
    {
        $unknown = ['status' => GrantProgramDocument::TEXT_UNKNOWN, 'pages' => [], 'count' => null];

        if (strlen($content) > self::MAX_BYTES) {
            return $unknown;
        }

        try {
            $config = new Config;
            $config->setRetainImageContent(false);
            $pages = [];

            foreach (array_values((new Parser([], $config))->parseContent($content)->getPages()) as $index => $page) {
                try {
                    $pages[$index + 1] = $this->reduce($page->getText());
                } catch (Throwable) {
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
            'count' => count($pages),
        ];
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

    /** Solo lettere e cifre: spazi, a capo e trattini nei PDF non sono affidabili. */
    private function reduce(string $text): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower(mb_scrub($text)));
    }
}
