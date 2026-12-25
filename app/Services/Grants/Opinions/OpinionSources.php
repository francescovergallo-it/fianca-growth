<?php

namespace App\Services\Grants\Opinions;

use App\Models\Expense;
use App\Models\ExpenseOpinion;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\GrantProgramField;
use App\Services\Grants\Reading\PdfText;
use App\Services\Grants\SpendingLimitCheck;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Che cosa dicono le regole e i PDF del bando su una spesa.
 *
 * Non decide niente e non usa l'AI: raccoglie i passaggi, con documento e
 * pagina, perché chi risponde possa andarli a leggere.
 *
 * @phpstan-type Source array{label: string, text: string, document_id: int|null, page: int|null}
 */
class OpinionSources
{
    /** Oltre, aprire i PDF rallenta senza aggiungere niente. */
    private const MAX_DOCUMENTS = 8;

    private const MAX_PASSAGES = 5;

    private const PASSAGE_CHARS = 700;

    /** Parole che stanno in ogni fattura e in ogni bando. */
    private const COMMON = [
        'acquisto', 'fornitura', 'servizio', 'servizi', 'prestazione', 'fattura', 'importo', 'totale', 'spesa', 'spese', 'questa', 'questo',
        'ammissibile', 'ammissibili', 'bando', 'numero', 'della', 'delle', 'degli', 'dello', 'nella', 'nelle', 'altro', 'altri', 'anche',
        'come', 'sono', 'essere', 'possiamo', 'vorremmo', 'buongiorno', 'grazie', 'relativo', 'relativi', 'relative', 'euro', 'codice',
    ];

    public function __construct(private readonly SpendingLimitCheck $limits, private readonly PdfText $pdf) {}

    /** @return list<Source> */
    public function for(ExpenseOpinion $opinion): array
    {
        $program = $opinion->program;
        $expense = $opinion->expense;

        if ($program === null) {
            return [];
        }

        $category = $expense === null ? null : self::chapterOf($expense);
        $sources = [];

        if ($category !== null) {
            $sources[] = $this->source("Capitolo «{$category->label()}»", $this->describe($category));
        }

        if ($expense !== null && $opinion->application !== null) {
            $checked = (clone $expense);
            $checked->grant_expense_category_id = $category?->id;

            foreach ($this->limits->expense($opinion->application, $checked) as $notice) {
                $sources[] = $this->source('Controllo: '.$notice['title'], $notice['text']);
            }
        }

        foreach (['excluded_expenses' => 'Spese non ammesse', 'reporting_rules' => 'Regole di rendicontazione', 'notes' => 'Note del bando'] as $field => $label) {
            if (filled($program->{$field})) {
                $sources[] = $this->source($label.' (scheda del bando)', Str::limit((string) $program->{$field}, 1500));
            }
        }

        return [...$sources, ...$this->passages($program, $this->keywords($opinion, $category))];
    }

    /** Il capitolo confermato, o quello indicato: per una bozza basta. */
    public static function chapterOf(Expense $expense): ?GrantExpenseCategory
    {
        return $expense->category ?? $expense->suggestedCategory;
    }

    private function describe(GrantExpenseCategory $category): string
    {
        $limits = $category->limitsFor(0.0);
        $lines = array_filter([
            $category->description,
            $category->max_share_percent === null ? null : 'Al massimo il '.$this->number($category->max_share_percent).'% del totale.',
            $limits['max'] === null ? null : 'Al massimo '.$this->number($limits['max']).' €.',
            $category->validation_state?->isValidated() ? null : 'Dato da validare: controllalo sul bando.',
        ]);

        return $lines === [] ? 'È fra i capitoli di spesa del bando.' : implode(' ', $lines);
    }

    /**
     * I passaggi dei PDF ufficiali che parlano della stessa cosa.
     *
     * @param  list<string>  $keywords
     * @return list<Source>
     */
    private function passages(GrantProgram $program, array $keywords): array
    {
        $found = [];

        // Prima quelli già trovati leggendo il bando.
        $fields = GrantProgramField::query()->where('grant_program_id', $program->id)->whereIn('field', ['excluded_expenses', 'expense_categories'])->get();

        foreach ($fields as $field) {
            foreach ($field->candidates ?? [] as $candidate) {
                $score = $this->score((string) ($candidate['passage'] ?? ''), $keywords);

                if ($score > 0) {
                    $found[] = [$score + 1, $this->source((string) $candidate['document'], '«'.$candidate['passage'].'»', (int) $candidate['document_id'], (int) $candidate['page'])];
                }
            }
        }

        $documents = $keywords === [] ? [] : $program->officialDocuments()->where('is_current', true)->limit(self::MAX_DOCUMENTS)->get()
            ->filter(fn (GrantProgramDocument $document): bool => $document->isPdf());

        foreach ($documents as $document) {
            $content = Storage::disk($document->disk)->get($document->path);
            $pages = is_string($content) ? $this->pdf->read($content)['texts'] : [];

            foreach ($pages as $page => $text) {
                foreach ($this->chunks($text) as $chunk) {
                    $score = $this->score($chunk, $keywords);

                    if ($score > 0) {
                        $found[] = [$score, $this->source($document->label(), '«'.$chunk.'»', $document->id, $page)];
                    }
                }
            }
        }

        usort($found, fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return array_values(array_slice(array_column($found, 1), 0, self::MAX_PASSAGES));
    }

    /** @return list<string> */
    private function chunks(string $text): array
    {
        $chunks = [];
        $current = '';

        foreach (preg_split('/(?<=[.;:])\s+|\n\s*\n/u', $text) ?: [] as $sentence) {
            $sentence = trim((string) preg_replace('/\s+/u', ' ', $sentence));

            if ($current !== '' && mb_strlen($current) + mb_strlen($sentence) > self::PASSAGE_CHARS) {
                $chunks[] = $current;
                $current = '';
            }

            $current = trim($current.' '.mb_substr($sentence, 0, self::PASSAGE_CHARS));
        }

        return array_values(array_filter([...$chunks, $current], fn (string $chunk): bool => mb_strlen($chunk) >= 30));
    }

    /**
     * Quante parole diverse in comune; un passaggio che dice «ammesso» o
     * «escluso» vale di più, ma da solo non basta.
     *
     * @param  list<string>  $keywords
     */
    private function score(string $text, array $keywords): int
    {
        $text = mb_strtolower($text);
        $hits = count(array_filter($keywords, fn (string $word): bool => preg_match('/(*UCP)\b'.preg_quote($word, '/').'/u', $text) === 1));

        return $hits === 0 ? 0 : $hits * 2 + (preg_match('/(ammissibil|ammess|esclus)/u', $text) === 1 ? 1 : 0);
    }

    /** @return list<string> le radici delle parole: «computer», «macchinar» */
    private function keywords(ExpenseOpinion $opinion, ?GrantExpenseCategory $category): array
    {
        $text = implode(' ', array_filter([
            $opinion->expense?->lines()->pluck('description')->implode(' '),
            $category?->name,
            // Quello che il cliente ha aggiunto a mano, non i dati della fattura.
            Str::after((string) $opinion->thread?->messages()->orderBy('id')->value('body'), ExpenseOpinionService::MESSAGE_SEPARATOR),
        ]));
        $words = array_filter(
            preg_split('/[^\p{L}]+/u', mb_strtolower($text)) ?: [],
            fn (string $word): bool => mb_strlen($word) >= 5 && ! in_array($word, self::COMMON, true),
        );

        return array_slice(array_values(array_unique(array_map(
            fn (string $word): string => mb_strlen($word) > 6 ? mb_substr($word, 0, mb_strlen($word) - 1) : $word,
            $words,
        ))), 0, 25);
    }

    /** @return Source */
    private function source(string $label, string $text, ?int $documentId = null, ?int $page = null): array
    {
        return ['label' => $label, 'text' => $text, 'document_id' => $documentId, 'page' => $page];
    }

    private function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
    }
}
