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

    /** Un codice ammesso solo in parte: «limitatamente a», «ad esclusione di». */
    private const LIMIT = '/(*UCP)\b(limitatament|esclusivament|unicament|solo\s+(se|per|le|gli|i|la|il)\b|purch[eé]|a\s+condizione|esclus|eccett|eccezion|tranne|salvo|non\s+ammess)/iu';

    private const MAX_LIMITS = 40;

    /** Dove comincia una voce: in certi PDF il codice completo è attaccato al nome, «10.13.00Produzione». */
    private const ENTRY = '/^(?=\s*'.self::DIVISIONS.'(?:\.\d{1,2}\.\d{1,2}\s*[-–.:]?\s*|(?:\.\d{1,2})?\s*[-–.:]?\s+)\p{L})|(?<=\s)(?='.self::DIVISIONS.'\.\d{2}\.\d{2}\p{Lu})/mu';

    /** Parole corte che non distinguono due voci: «PMI» e «R&S» invece sì. */
    private const SMALL_WORDS = ['ad', 'ai', 'al', 'che', 'col', 'con', 'da', 'dai', 'dal', 'dei', 'del', 'di', 'ed', 'fra', 'gli', 'il', 'in', 'la', 'le', 'lo', 'nei', 'nel', 'non', 'per', 'piu', 'su', 'sui', 'sul', 'tra', 'un', 'una', 'uno'];

    /** Dove il testo parla di un obbligo che la lettura non ha trovato. */
    private const MENTIONS = [
        'requires_supplier_release' => '/(*UCP)\bliberatori[ae]\b/iu',
        'sworn_appraisal' => '/(*UCP)\bperizi[ae]\b/iu',
    ];

    /** Dove il testo parla di CUP e CIG: la regola si sceglie sulla pratica, il testo aiuta a decidere. */
    private const CODES = [
        'requires_cup_in_invoice' => '/(*UCP)(fattur[^.]{0,120}\b(cup|codice\s+unico)\b|\b(cup|codice\s+unico)\b[^.]{0,120}fattur)/iu',
        'requires_cup_in_payment_reason' => '/(*UCP)((causale|bonific)[^.]{0,120}\b(cup|codice\s+unico)\b|\b(cup|codice\s+unico)\b[^.]{0,120}(causale|bonific))/iu',
        'requires_cig' => '/(*UCP)\b(cig|codice\s+identificativo\s+(di\s+)?gara)\b/iu',
    ];

    /** Una frase che impone qualcosa dice di più di una che nomina il codice. */
    private const DUTY = '/(*UCP)(obbligator|\bobblig|\bdev(e|ono)\b|\bdovr|\bpena\b|inammissibil|\bnecessari|\brichiest)/iu';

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
     * @return array{codes: array<int, string>, document_id: int, document: string, from: int, to: int, missing: array<int, string>, broad: array<int, string>, unseen: array<int, string>, titles: array<int, string>, limits: array<int, array{code: string, page: int, text: string}>, exceptions: bool}|null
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
        $list['unseen'] = array_values(array_filter($read, fn (string $own): bool => ! in_array($own, [...$alone, ...$list['titles']], true) && ! $any($list['codes'], fn (string $code): bool => $under($code, $own) || $under($own, $code))));

        return $list['missing'] === [] && $list['broad'] === [] && $list['unseen'] === [] && array_diff($list['titles'], $read) === [] ? null : $list;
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
     * La frase dei documenti che parla di ciascun codice, se c'è: la prima che
     * suona come un obbligo, altrimenti la prima.
     *
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @param  array<int, string>  $keys
     * @return array<string, array{document_id: int, document: string, page: int, passage: string}>
     */
    public function codeMentions(Collection $documents, array $keys): array
    {
        $found = [];

        foreach (array_intersect_key(self::CODES, array_flip($keys)) as $key => $pattern) {
            foreach ($documents as $document) {
                foreach ($this->texts($document) as $page => $text) {
                    $text = (string) preg_replace('/\s+/u', ' ', $text);
                    preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);

                    foreach ($matches[0] as [, $offset]) {
                        $passage = $this->sentence($text, $offset);
                        $duty = preg_match(self::DUTY, $passage) === 1;

                        if ($duty || ! isset($found[$key])) {
                            $found[$key] = ['document_id' => $document->id, 'document' => $document->label(), 'page' => $page, 'passage' => $passage];
                        }

                        if ($duty) {
                            continue 4;
                        }
                    }
                }
            }
        }

        return $found;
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
                    // «la fornitura oggetto di perizia» descrive il documento, non dice quando serve.
                    if (preg_match('/(*UCP)\boggetto\s+(di|della)\s+$/iu', substr($text, 0, $offset)) === 1) {
                        continue;
                    }

                    $passage = $this->sentence($text, $offset);

                    // Tagliata all'inizio: se riprende una frase già trovata, comincia da quella.
                    foreach (str_starts_with($passage, '…') ? $found : [] as $known) {
                        $joined = $known['page'] === $page && $known['document_id'] === $document->id && ! str_starts_with($known['passage'], '…')
                            ? $this->continued(rtrim($known['passage'], ' .;…'), mb_substr($passage, 1)) : null;

                        if ($joined !== null) {
                            $passage = $joined;
                            break;
                        }
                    }

                    $found[Str::slug($passage)] ??= ['document_id' => $document->id, 'document' => $document->label(), 'page' => $page, 'passage' => $passage];
                }
            }
        }

        // Una frase già compresa in un'altra non aggiunge niente. Se è tagliata in fondo, l'ultima parola può essere a metà.
        $found = array_filter($found, fn (array $one, string $slug): bool => array_filter(
            $found, fn (array $other, string $longer): bool => $longer !== $slug && $other['page'] === $one['page']
                && $other['document_id'] === $one['document_id'] && str_contains('-'.$longer.'-', '-'.$slug.(str_ends_with($one['passage'], '…') ? '' : '-')), ARRAY_FILTER_USE_BOTH
        ) === [], ARRAY_FILTER_USE_BOTH);

        return array_slice(array_values($found), 0, self::MAX_APPRAISALS);
    }

    /**
     * La frase già trovata seguita da ciò che aggiunge il passaggio tagliato:
     * lui può contenerla tutta o cominciare a metà di lei. Null se non si toccano.
     */
    private function continued(string $known, string $passage): ?string
    {
        $at = mb_strpos($passage, $known);

        if ($at !== false) {
            return mb_substr($passage, $at);
        }

        // Poche parole in comune possono essere un caso.
        $opening = mb_substr($passage, 0, 40);

        for ($from = 0; mb_strlen($opening) === 40 && ($from = mb_strpos($known, $opening, $from)) !== false; $from++) {
            if (str_starts_with($passage, mb_substr($known, $from))) {
                return mb_substr($known, 0, $from).$passage;
            }
        }

        return null;
    }

    /** La frase intorno a una posizione. «Art. 5» e «lett. a)» non la chiudono. */
    private function sentence(string $text, int $offset): string
    {
        $before = mb_substr(substr($text, 0, $offset), -450);
        // Il taglio non deve lasciare mezza parola.
        $cut = mb_strlen($before) === 450;
        $before = $cut ? (string) preg_replace('/^\S*\s+/u', '', $before) : $before;
        $after = mb_substr(substr($text, $offset), 0, 350);
        $end = '(?<!\bart|\blett|\bn|\bco|\bcomma|\bpar|\ball|\bcfr|\bpag|\bp|\bs|\bD|\bL|\bnr|\bdott|\bing|\bss|\bmm|\bii|\bsmi)\.(?=\s+(?-i:[\p{Lu}•\-–]))|;|(?<=\s)[•▪](?=\s)';

        $parts = preg_split('/(*UCP)'.$end.'/iu', $before) ?: [$before];
        $start = (string) end($parts);
        // Dopo la frase può cominciare il punto seguente: «d) Le spese…».
        $next = '(?<=[.:,])\s+(?=[a-z](?:\)\s|\.\s+\p{L}))|\s(?=[a-z]\)\s+(?-i:\p{Lu}))';
        $tail = (preg_split('/(*UCP)'.$end.'|'.$next.'/iu', $after) ?: [$after])[0];

        // «…; per questi serve la perizia»: di che cosa si parla sta nel pezzo prima.
        if (count($parts) > 1 && preg_match('/^\s*\p{Ll}/u', $start.$tail) === 1 && preg_match('/^\s*[a-z]\)/u', $start.$tail) !== 1) {
            $previous = trim((string) $parts[count($parts) - 2]);
            $start = (count($parts) === 2 && $cut ? '…' : '').$previous.'; '.ltrim($start);
        }

        // Il punto dell'elenco comincia qui: quello che c'era prima è un'altra frase.
        $points = preg_split('/(?<=[.:])\s+(?=[a-z](?:\)\s|\.\s+\p{L}))/u', $start) ?: [$start];
        $start = (string) end($points);

        return trim((count($parts) === 1 && $cut ? '…' : '').trim($start).(str_ends_with($start, ' ') ? ' ' : '').$tail.(mb_strlen($tail) === 350 ? '…' : ''));
    }

    /** Una percentuale presa da un esempio di calcolo non è la regola. */
    public function isExample(?GrantProgramDocument $document, int $page): bool
    {
        return $document !== null && preg_match(self::EXAMPLE, $this->texts($document)[$page] ?? '') === 1;
    }

    /**
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @param  array<int, string>  $read
     * @return array{codes: array<int, string>, document_id: int, document: string, from: int, to: int, titles: array<int, string>, limits: array<int, array{code: string, page: int, text: string}>, exceptions: bool, alone: array<int, string>}|null
     */
    private function atecoList(Collection $documents, array $read, int $documentId, int $page): ?array
    {
        $divisions = array_unique(array_map(fn (string $code): string => substr($code, 0, 2), $read));
        $best = null;

        foreach ($documents as $document) {
            foreach ($this->regions($this->texts($document)) as $region) {
                $shared = count(array_intersect($divisions, array_map(fn (string $code): string => substr($code, 0, 2), [...$region['codes'], ...$region['titles']])));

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
     * @return array<int, array{codes: array<int, string>, from: int, to: int, titles: array<int, string>, limits: array<int, array{code: string, page: int, text: string}>, exceptions: bool, alone: array<int, string>}>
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
                $regions[] = ['codes' => [], 'from' => $page, 'to' => $page, 'exceptions' => false, 'alone' => [], 'titles' => [], 'limits' => []];
                $last = array_key_last($regions);
            }

            $regions[$last]['codes'] = [...$regions[$last]['codes'], ...$codes, ...$divisions];
            $regions[$last]['to'] = $page;
            $regions[$last]['titles'] = [...$regions[$last]['titles'], ...$divisions];
            $regions[$last]['limits'] = [...$regions[$last]['limits'], ...$this->limits($text, $page)];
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

            // Dove l'elenco scende ai codici, un titolo rimasto senza può valere
            // intero o essere solo un titolo: lo dice una persona.
            $titles = array_values(array_intersect($codes, $region['titles']));
            $detailed = array_unique(array_map(fn (string $code): string => substr($code, 0, 2), array_filter($codes, fn (string $code): bool => strlen($code) > 2)));
            $titles = count($titles) < count($detailed) ? $titles : [];

            return ['codes' => array_values(array_diff($codes, $titles)), 'titles' => $titles, 'limits' => array_slice($region['limits'], 0, self::MAX_LIMITS)] + $region;
        }, $regions);
    }

    /**
     * I codici ammessi solo in parte, con la frase che lo dice. Conta quello
     * che c'è in più del nome ufficiale, che a volte dice già «esclusi».
     *
     * @return array<int, array{code: string, page: int, text: string}>
     */
    private function limits(string $text, int $page): array
    {
        $parts = preg_split(self::ENTRY, $text) ?: [];
        $limits = [];

        foreach ($parts as $part) {
            $part = trim((string) preg_replace('/\s+/u', ' ', $part));

            if (preg_match('/^'.self::DIVISIONS.'(?:\.\d{1,2}){0,2}/', $part, $code) !== 1 || ! $this->ateco->exists($code[0])) {
                continue;
            }

            $names = array_map(fn (string $version): int => preg_match_all(self::LIMIT, (string) $this->ateco->title($code[0], $version)), $this->ateco->versionsOf($code[0]));

            if (preg_match_all(self::LIMIT, $part) > max([0, ...$names])) {
                $name = preg_replace('/^[\s\-–.:]+/u', '', substr($part, strlen($code[0])));
                $limits[] = ['code' => $code[0], 'page' => $page, 'text' => Str::limit($code[0].' '.$name, 300, '…')];
            }
        }

        return $limits;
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

    /**
     * Le sigle di una voce: «Innovazione delle PMI» non è «Innovazione dei processi».
     *
     * @return array<int, string>
     */
    public static function marks(?string $name): array
    {
        return array_values(array_unique(array_filter(explode('-', Str::slug((string) $name)), fn (string $word): bool => in_array(strlen($word), [2, 3], true)
            && ! is_numeric($word) && ! in_array($word, self::SMALL_WORDS, true))));
    }

    /** Le parole che distinguono una voce di spesa: «Aiuti alla formazione» è «Formazione». */
    public static function stems(?string $name): array
    {
        $words = array_filter(explode('-', Str::slug((string) $name)), fn (string $word): bool => strlen($word) >= 4
            && preg_match('/^(spes|invest|aiut|cost|progett|interv|dell|nell|alla|alle|agli|sull|altr|relativ|favore|attivit)/', $word) !== 1);

        return array_values(array_unique(array_map(fn (string $word): string => substr($word, 0, max(4, strlen($word) - 1)), $words)));
    }
}
