<?php

namespace App\Services\Grants\Reading;

use App\Models\GrantProgramDocument;
use App\Services\Ateco\AtecoCatalogue;
use App\Services\Grants\Space\DocumentPages;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Quello che il testo dei PDF dice da solo, senza AI e senza costo.
 *
 * Non propone valori nuovi: confronta una lettura con il testo conservato e
 * dice dove non torna. Vale per ogni bando, anche per quelli già letti.
 */
class ReadingEvidence
{
    /** Le divisioni ATECO che esistono: un numero qualunque non è un codice. */
    private const DIVISIONS = '(?:0[1-35-9]|[12]\d|3[0-35-9]|4[1-35-79]|5[0-35-689]|6[0-689]|7[0-57-9]|8[0-24-8]|9[0-9])';

    /** Meno codici di così in una pagina sono citazioni, non un elenco. */
    private const MIN_CODES = 3;

    private const EXCEPTION = '/(*UCP)\b(esclus|eccett|eccezion|tranne|salvo|non\s+ammess)/iu';

    /** Dove il testo parla di un obbligo che la lettura non ha trovato. */
    private const MENTIONS = [
        'requires_cup_in_invoice' => '/(*UCP)(fattur[^.]{0,120}\b(cup|codice\s+unico)\b|\b(cup|codice\s+unico)\b[^.]{0,120}fattur)/iu',
        'requires_cup_in_payment_reason' => '/(*UCP)((causale|bonific)[^.]{0,120}\b(cup|codice\s+unico)\b|\b(cup|codice\s+unico)\b[^.]{0,120}(causale|bonific))/iu',
        'requires_cig' => '/(*UCP)\b(cig|codice\s+identificativo\s+(di\s+)?gara)\b/iu',
        'requires_supplier_release' => '/(*UCP)\bliberatori[ae]\b/iu',
        'sworn_appraisal' => '/(*UCP)\bperizi[ae]\b/iu',
    ];

    private const MAX_APPRAISALS = 12;

    private const EXAMPLE = '/(*UCP)(\besemp\w+\s+(di\s+)?(calcolo|numeric\w+|pratic\w+)|\besempio\s+(n\.?\s*)?\d|^\s*esempio\b)/imu';

    /** @var array<int, array<int, string>> */
    private array $texts = [];

    public function __construct(
        private readonly DocumentPages $pages,
        private readonly AtecoCatalogue $ateco,
    ) {}

    /**
     * L'elenco dei codici ATECO com'è scritto nel testo, se non coincide con
     * quello letto. Null se torna tutto, o se il testo non basta per dirlo.
     *
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @param  array<int, string>  $read
     * @return array{codes: array<int, string>, document_id: int, document: string, from: int, to: int, missing: array<int, string>, broad: array<int, string>, unseen: array<int, string>, exceptions: bool}|null
     */
    public function atecoMismatch(Collection $documents, array $read, int $documentId, int $page): ?array
    {
        $list = $this->atecoList($documents, $read, $documentId, $page);

        if ($list === null) {
            return null;
        }

        $under = fn (string $code, string $parent): bool => str_starts_with($code, $parent);
        $any = fn (array $codes, callable $test): bool => array_filter($codes, $test) !== [];

        $list['missing'] = array_values(array_filter($list['codes'], fn (string $code): bool => ! $any($read, fn (string $own): bool => $under($code, $own))));
        $list['broad'] = array_values(array_filter($read, fn (string $own): bool => ! in_array($own, $list['codes'], true) && $any($list['codes'], fn (string $code): bool => $under($code, $own))));
        // In una tabella a colonne il numero della divisione resta solo sulla sua riga.
        $alone = $list['alone'];
        unset($list['alone']);
        $list['unseen'] = array_values(array_filter($read, fn (string $own): bool => ! in_array($own, $alone, true) && ! $any($list['codes'], fn (string $code): bool => $under($code, $own) || $under($own, $code))));

        return $list['missing'] === [] && $list['broad'] === [] && $list['unseen'] === [] ? null : $list;
    }

    /**
     * Il primo punto in cui il testo parla di un obbligo.
     *
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @return array{document_id: int, document: string, page: int, passage: string}|null
     */
    public function mention(string $key, Collection $documents): ?array
    {
        if (! isset(self::MENTIONS[$key])) {
            return null;
        }

        foreach ($documents as $document) {
            foreach ($this->texts($document) as $page => $text) {
                $text = (string) preg_replace('/\s+/u', ' ', $text);

                if (preg_match(self::MENTIONS[$key], $text, $match, PREG_OFFSET_CAPTURE) === 1) {
                    $start = max(0, mb_strlen(substr($text, 0, $match[0][1])) - 80);

                    return ['document_id' => $document->id, 'document' => $document->label(), 'page' => $page,
                        'passage' => trim(mb_substr($text, $start, 80 + min(240, mb_strlen($match[0][0]) + 80)))];
                }
            }
        }

        return null;
    }

    /**
     * Quale classificazione ATECO usano le pagine citate.
     *
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  array<int, string>  $codes
     */
    public function atecoVersion(Collection $documents, array $candidates, array $codes): ?string
    {
        $text = collect($candidates)->map(function (array $candidate) use ($documents): string {
            $document = $documents->get($candidate['document_id']);

            return $candidate['passage']."\n".($document === null ? '' : $this->texts($document)[$candidate['page']] ?? '');
        })->unique()->implode("\n");

        return $this->ateco->versionOf($codes, $text);
    }

    /**
     * Tutti i punti in cui i documenti parlano di una perizia, con la frase
     * intera: è lì che si legge per che cosa serve.
     *
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @return array<int, array{document_id: int, document: string, page: int, passage: string}>
     */
    public function appraisals(Collection $documents): array
    {
        $found = [];

        foreach ($documents as $document) {
            foreach ($this->texts($document) as $page => $text) {
                $text = (string) preg_replace('/\s+/u', ' ', $text);
                preg_match_all(self::MENTIONS['sworn_appraisal'], $text, $matches, PREG_OFFSET_CAPTURE);

                foreach ($matches[0] as [, $offset]) {
                    $passage = $this->sentence($text, $offset);
                    $found[Str::slug($passage)] ??= ['document_id' => $document->id, 'document' => $document->label(), 'page' => $page, 'passage' => $passage];
                }
            }
        }

        return array_slice(array_values($found), 0, self::MAX_APPRAISALS);
    }

    /** La frase intorno a una posizione. «Art. 5» e «lett. a)» non la chiudono. */
    private function sentence(string $text, int $offset): string
    {
        $before = mb_substr(substr($text, 0, $offset), -450);
        $after = mb_substr(substr($text, $offset), 0, 350);
        $end = '(?<!\bart|\blett|\bn|\bco|\bcomma|\bpar|\ball|\bcfr|\bpag|\bp|\bs|\bD|\bL|\bnr|\bdott|\bing|\bss|\bmm|\bii|\bsmi)\.(?=\s+[\p{Lu}•\-–])|;|(?<=\s)[•▪](?=\s)';

        $parts = preg_split('/(*UCP)'.$end.'/iu', $before) ?: [$before];
        $start = (string) end($parts);
        $tail = (preg_split('/(*UCP)'.$end.'/iu', $after) ?: [$after])[0];

        return trim((count($parts) === 1 && mb_strlen($before) === 450 ? '…' : '').trim($start).(str_ends_with($start, ' ') ? ' ' : '').$tail.(mb_strlen($tail) === 350 ? '…' : ''));
    }

    /** Una percentuale presa da un esempio di calcolo non è la regola. */
    public function isExample(?GrantProgramDocument $document, int $page): bool
    {
        return $document !== null && preg_match(self::EXAMPLE, $this->texts($document)[$page] ?? '') === 1;
    }

    /**
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @param  array<int, string>  $read
     * @return array{codes: array<int, string>, document_id: int, document: string, from: int, to: int, exceptions: bool, alone: array<int, string>}|null
     */
    private function atecoList(Collection $documents, array $read, int $documentId, int $page): ?array
    {
        $divisions = array_unique(array_map(fn (string $code): string => substr($code, 0, 2), $read));
        $best = null;

        foreach ($documents as $document) {
            foreach ($this->regions($this->texts($document)) as $region) {
                $shared = count(array_intersect($divisions, array_map(fn (string $code): string => substr($code, 0, 2), $region['codes'])));

                // Un altro elenco: per esempio quello dei settori esclusi.
                if ($shared * 2 < count($divisions)) {
                    continue;
                }

                $cited = $document->id === $documentId && $page >= $region['from'] && $page <= $region['to'];

                if ($best === null || [$cited, count($region['codes'])] > [$best['cited'], count($best['codes'])]) {
                    $best = $region + ['cited' => $cited, 'document_id' => $document->id, 'document' => $document->label()];
                }
            }
        }

        if ($best === null) {
            return null;
        }

        unset($best['cited']);

        return $best;
    }

    /**
     * Pagine vicine piene di codici sono lo stesso elenco.
     *
     * @param  array<int, string>  $texts
     * @return array<int, array{codes: array<int, string>, from: int, to: int, exceptions: bool, alone: array<int, string>}>
     */
    private function regions(array $texts): array
    {
        $regions = [];
        $mentions = false;

        foreach ($texts as $page => $text) {
            $mentions = $mentions || preg_match('/(*UCP)\bateco\b/iu', $text) === 1;
            [$codes, $divisions] = $this->codes($text);

            // «10.12» può essere un comma: senza la parola ATECO non è un elenco.
            if (! $mentions || count($codes) + count($divisions) < self::MIN_CODES || $codes === []) {
                continue;
            }

            $last = array_key_last($regions);

            if ($last === null || $regions[$last]['to'] !== $page - 1) {
                $regions[] = ['codes' => [], 'from' => $page, 'to' => $page, 'exceptions' => false, 'alone' => []];
                $last = array_key_last($regions);
            }

            $regions[$last]['codes'] = [...$regions[$last]['codes'], ...$codes, ...$divisions];
            $regions[$last]['to'] = $page;
            preg_match_all('/^\\s*('.self::DIVISIONS.')\\s*$/mu', $text, $alone);
            $regions[$last]['alone'] = [...$regions[$last]['alone'], ...$alone[1]];
            $regions[$last]['exceptions'] = $regions[$last]['exceptions'] || preg_match(self::EXCEPTION, $text) === 1;
        }

        return array_map(function (array $region): array {
            $codes = array_values(array_unique($region['codes']));

            // Un titolo («52 Magazzinaggio») con sotto i suoi codici non vale per intero.
            $codes = array_values(array_filter($codes, fn (string $code): bool => array_filter(
                $codes, fn (string $other): bool => $other !== $code && str_starts_with($other, $code)
            ) === []));
            sort($codes, SORT_STRING);

            return ['codes' => $codes] + $region;
        }, $regions);
    }

    /** @return array{0: array<int, string>, 1: array<int, string>} i codici, e le divisioni scritte come titolo */
    private function codes(string $text): array
    {
        $codes = [];
        $divisions = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            preg_match_all('/(?<![\d.,\/])'.self::DIVISIONS.'\.\d{1,2}(?:\.\d{1,2})?(?![\d\/]|[.,]\d|\s*(?:%|€|euro))/u', $line, $found, PREG_OFFSET_CAPTURE);

            foreach ($found[0] as [$code, $offset]) {
                // «ad esclusione di 35.11»: nominato, ma non ammesso.
                if ($this->ateco->exists($code) && preg_match(self::EXCEPTION, substr($line, 0, $offset)) !== 1) {
                    $codes[] = $code;
                }
            }

            if (preg_match('/^\s*('.self::DIVISIONS.')\s*[-–.:]?\s+\p{Lu}\p{L}{2}/u', $line, $title) === 1) {
                $divisions[] = $title[1];
            }
        }

        return [array_values(array_unique($codes)), array_values(array_unique($divisions))];
    }

    /** @return array<int, string> solo il testo già conservato: aprire un PDF qui rallenterebbe la pagina */
    private function texts(GrantProgramDocument $document): array
    {
        return $this->texts[$document->id] ??= $document->is_current && $this->pages->isStored($document) ? $this->pages->texts($document) : [];
    }

    /** Le parole che distinguono una voce di spesa: «Aiuti alla formazione» è «Formazione». */
    public static function stems(?string $name): array
    {
        $words = array_filter(explode('-', Str::slug((string) $name)), fn (string $word): bool => strlen($word) >= 4
            && preg_match('/^(spes|invest|aiut|cost|progett|interv|dell|nell|alla|alle|agli|sull|altr|relativ|favore|attivit)/', $word) !== 1);

        return array_values(array_unique(array_map(fn (string $word): string => substr($word, 0, max(4, strlen($word) - 1)), $words)));
    }
}
