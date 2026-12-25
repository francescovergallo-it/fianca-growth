<?php

namespace App\Services\Grants\Reading;

use App\Models\GrantProgramDocument;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Come si leggono i documenti di un bando, e quanto costa: si decide tutto
 * prima della prima chiamata, così non si spende per una lettura a metà.
 *
 * Il testo pesa circa un quinto dello stesso PDF. Le scansioni partono in PDF;
 * l'avviso e le rettifiche anche, ma solo per la domanda sugli importi, dove
 * le percentuali stanno in tabelle che nel testo perdono le colonne.
 */
class GrantReadingPlanner
{
    /** Sotto i 20 MB per richiesta che accetta l'hub. */
    private const BATCH_BYTES = 18 * 1024 * 1024;

    /** Oltre, la risposta non arriva nel tempo che si aspetta. */
    private const BATCH_TOKENS = 200_000;

    /** Un documento solo può pesare di più, da solo nella sua richiesta. */
    private const DOCUMENT_TOKENS = 400_000;

    private const BATCH_FILES = 12;

    private const MAX_BATCHES = 3;

    /** I file tenuti in memoria tutti insieme. */
    private const TOTAL_BYTES = 54 * 1024 * 1024;

    /** Misurati sulla prima lettura vera: 53 pagine, 178.000 token. */
    private const PDF_PAGE_TOKENS = 3_400;

    private const CHARS_PER_TOKEN = 3;

    /** Le istruzioni e gli elenchi che accompagnano ogni richiesta. */
    private const PROMPT_TOKENS = 4_000;

    /** Un po' sopra il costo misurato: meglio chiedere che fermarsi a metà. */
    private const EUR_PER_MILLION_TOKENS = 3.2;

    private const EUR_PER_ANSWER = 0.08;

    /** Il massimo che l'hub concede a un lavoro. */
    public const HUB_MAX_EUR = 20.0;

    public function __construct(private readonly PdfText $text) {}

    /** Il tetto da chiedere per una spesa stimata, con un margine. */
    public static function limitFor(float $cost): float
    {
        return min(self::HUB_MAX_EUR, ceil($cost * 1.25));
    }

    /** Il costo di una richiesta sola, istruzioni comprese. */
    public static function costOf(int $tokens): float
    {
        return round(($tokens + self::PROMPT_TOKENS) / 1_000_000 * self::EUR_PER_MILLION_TOKENS + self::EUR_PER_ANSWER, 2);
    }

    /**
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @param  array<int, array<int, string>>  $questions  i gruppi di campi di ogni domanda
     * @return array{
     *     questions: array<int, array{groups: array<int, string>, batches: array<int, array{documents: Collection<int, GrantProgramDocument>, contents: array<int, string|array<int, string>>}>}>,
     *     pages: array<int, array{status: string, pages: array<int, string>, texts: array<int, string>, count: int|null}>,
     *     left: array<int, array{title: string, reason: string}>,
     *     cost: float
     * }
     */
    public function plan(Collection $documents, array $questions): array
    {
        $rank = array_flip(array_keys(GrantProgramDocument::KINDS));
        $documents = $documents->sortBy(fn (GrantProgramDocument $document): int => $rank[$document->kind] ?? 9)->values();
        ['pages' => $pages, 'files' => $files, 'left' => $left] = $this->load($documents);
        $plan = [];
        $cost = 0.0;

        foreach ($questions as $groups) {
            ['batches' => $batches, 'left' => $skipped, 'cost' => $price] = $this->batches($documents, in_array('importi', $groups, true), $pages, $files);
            $plan[] = ['groups' => $groups, 'batches' => $batches];
            $left += $skipped;
            $cost += $price;
        }

        return ['questions' => $plan, 'pages' => $pages, 'left' => array_values($left), 'cost' => round($cost, 2)];
    }

    /**
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @return array{pages: array<int, array{status: string, pages: array<int, string>, texts: array<int, string>, count: int|null}>, files: array<int, string>, left: array<int, array{title: string, reason: string}>}
     */
    private function load(Collection $documents): array
    {
        $pages = [];
        $files = [];
        $left = [];
        $bytes = 0;

        foreach ($documents as $document) {
            $content = Storage::disk($document->disk)->get($document->path);

            if ($content === null) {
                $left[$document->id] = ['title' => $document->label(), 'reason' => 'Il file non è più sul server: caricalo di nuovo.'];

                continue;
            }

            $read = $this->text->read($content);

            // Il file serve solo se il testo non basta, o per le tabelle degli importi.
            if (strlen($content) <= self::BATCH_BYTES && $bytes + strlen($content) <= self::TOTAL_BYTES
                && (! $this->text->isReliable($read) || $this->hasTables($document))) {
                $files[$document->id] = $content;
                $bytes += strlen($content);
            } elseif (! $this->text->isReliable($read)) {
                $left[$document->id] = ['title' => $document->label(), 'reason' => 'Troppo grande per la lettura automatica: resta in archivio, va letto a mano.'];

                continue;
            }

            $pages[$document->id] = $read;
        }

        return compact('pages', 'files', 'left');
    }

    /**
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @param  array<int, array{status: string, pages: array<int, string>, texts: array<int, string>, count: int|null}>  $pages
     * @param  array<int, string>  $files
     * @return array{batches: array<int, array{documents: Collection<int, GrantProgramDocument>, contents: array<int, string|array<int, string>>}>, left: array<int, array{title: string, reason: string}>, cost: float}
     */
    private function batches(Collection $documents, bool $tables, array $pages, array $files): array
    {
        $batches = [];
        $left = [];
        $tokens = [];
        $bytes = 0;

        foreach ($documents as $document) {
            $read = $pages[$document->id] ?? null;

            if ($read === null) {
                continue;
            }

            $file = $files[$document->id] ?? null;
            $asFile = $file !== null && (! $this->text->isReliable($read) || ($tables && $this->pdfTokens($read, $file) <= self::BATCH_TOKENS));
            $content = $asFile ? $file : $read['texts'];
            $weight = $asFile ? $this->pdfTokens($read, $file) : intdiv(array_sum(array_map(mb_strlen(...), $read['texts'])), self::CHARS_PER_TOKEN);
            $size = $asFile ? strlen($file) : 0;

            if ($weight > self::DOCUMENT_TOKENS) {
                $left[$document->id] = ['title' => $document->label(), 'reason' => 'Troppo lungo per la lettura automatica: resta in archivio, va letto a mano.'];

                continue;
            }

            $last = array_key_last($batches);

            if ($last === null || $tokens[$last] + $weight > self::BATCH_TOKENS || $bytes + $size > self::BATCH_BYTES
                || $batches[$last]['documents']->count() >= self::BATCH_FILES) {
                if (count($batches) >= self::MAX_BATCHES) {
                    $left[$document->id] = ['title' => $document->label(), 'reason' => 'I documenti sono troppi per una lettura sola: questo non è stato letto, o solo in parte.'];

                    continue;
                }

                $last = count($batches);
                $batches[$last] = ['documents' => collect(), 'contents' => []];
                $tokens[$last] = 0;
                $bytes = 0;
            }

            $batches[$last]['documents']->push($document);
            $batches[$last]['contents'][$document->id] = $content;
            $tokens[$last] += $weight;
            $bytes += $size;
        }

        $cost = (array_sum($tokens) + count($batches) * self::PROMPT_TOKENS) / 1_000_000 * self::EUR_PER_MILLION_TOKENS
            + count($batches) * self::EUR_PER_ANSWER;

        return compact('batches', 'left', 'cost');
    }

    private function hasTables(GrantProgramDocument $document): bool
    {
        return in_array($document->kind, [GrantProgramDocument::AVVISO, GrantProgramDocument::RETTIFICA], true);
    }

    /** @param  array{count: int|null}  $read */
    private function pdfTokens(array $read, string $file): int
    {
        // Pagine che non si contano: una scansione pesa più o meno 100 KB a pagina.
        return ($read['count'] ?? max(10, intdiv(strlen($file), 100 * 1024))) * self::PDF_PAGE_TOKENS;
    }
}
