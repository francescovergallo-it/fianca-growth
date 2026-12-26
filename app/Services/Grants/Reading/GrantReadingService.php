<?php

namespace App\Services\Grants\Reading;

use App\Exceptions\DocumentChangesNeedConfirmation;
use App\Jobs\ReadGrantProgram;
use App\Models\DocumentType;
use App\Models\GrantProgram;
use App\Models\GrantProgramDocument;
use App\Models\GrantProgramField;
use App\Models\GrantProgramReading;
use App\Models\User;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Ateco\AtecoCatalogue;
use App\Services\Grants\Documents\DocumentChangeApproval;
use App\Support\SecretSanitizer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * La lettura dei documenti di un bando, dall'avvio alla conferma.
 *
 * Il modello propone e una persona decide: finché nessuno conferma, sul bando
 * non cambia niente. Quello che è già stato confermato o corretto non lo tocca
 * nessuna lettura successiva.
 */
class GrantReadingService
{
    /** Fermano anche le domande dopo: riprovarle subito non serve. */
    private const STOPS = ['hub_cap_reached', 'hub_credit_exhausted', 'hub_not_enabled', 'hub_delegation_invalid', 'hub_no_person', 'not_configured'];

    /** Tre domande invece di una: la risposta ha una lunghezza massima. */
    private const QUESTIONS = [
        ['generale', 'tempi', 'destinatari', 'classificazione'],
        ['importi', 'spese'],
        ['documenti', 'rendicontazione'],
    ];

    public function __construct(
        private readonly GrantDocumentStore $store,
        private readonly GrantDocumentReader $reader,
        private readonly GrantFieldCatalog $fields,
        private readonly GrantFieldApplier $applier,
        private readonly PdfText $text,
        private readonly GrantReadingPlanner $planner,
        private readonly ReadingEvidence $evidence,
        private readonly AtecoCatalogue $ateco,
    ) {}

    /**
     * Mette in coda la lettura, a nome di chi la chiede.
     *
     * @param  float|null  $limit  euro autorizzati da chi la chiede; altrimenti vale il limite di sempre
     * @return bool falso se ce n'è già una in corso
     */
    public function start(GrantProgram $program, User $actor, bool $download = true, ?float $limit = null): bool
    {
        $limit ??= self::defaultLimit();
        $started = DB::transaction(function () use ($program, $actor): bool {
            GrantProgram::query()->withoutGlobalScopes()->whereKey($program->id)->lockForUpdate()->first();
            $reading = $this->readingOf($program->id);

            if ($reading?->isRunning()) {
                return false;
            }

            $reading ??= new GrantProgramReading(['tenant_id' => $program->tenant_id, 'grant_program_id' => $program->id]);
            $reading->fill(['status' => GrantProgramReading::QUEUED, 'error' => null, 'problems' => null, 'estimated_cost' => null, 'requested_by' => $actor->id, 'finished_at' => null]);
            $reading->updated_at = Carbon::now();
            $reading->save();

            return true;
        });

        if ($started) {
            dispatch((new ReadGrantProgram($program->id, $download, $limit))->conAiDiChiLoChiede($limit));
        }

        return $started;
    }

    public static function defaultLimit(): float
    {
        return (float) config('fianca.grant_reading.max_eur', 2.0);
    }

    private static function euro(float $value): string
    {
        return number_format($value, 2, ',', '.');
    }

    /** Il lavoro in coda. Va chiamato nello studio del bando. */
    public function run(GrantProgram $program, bool $download, float $limit): void
    {
        $reading = $this->readingOf($program->id);

        if ($reading === null) {
            return;
        }

        $problems = [];

        try {
            if ($download) {
                $reading->update(['status' => GrantProgramReading::DOWNLOADING]);
                $problems = $this->store->collect($program);
                $reading->update(['problems' => $problems]);
            }

            $this->read($program, $reading, $problems, $limit);
        } catch (Throwable $exception) {
            $this->fail($program->id, match (true) {
                $exception instanceof AiGatewayException => $exception->userMessage(),
                $exception instanceof RuntimeException && $exception::class === RuntimeException::class => $exception->getMessage(),
                default => 'La lettura si è interrotta per un errore imprevisto. I documenti scaricati restano in archivio.',
            });

            if (! $exception instanceof AiGatewayException && $exception::class !== RuntimeException::class) {
                report($exception);
            }
        }
    }

    public function fail(int $programId, string $reason): void
    {
        $this->readingOf($programId)?->update([
            'status' => GrantProgramReading::FAILED,
            'error' => SecretSanitizer::sanitize($reason),
            'finished_at' => Carbon::now(),
        ]);
    }

    /**
     * Conferma un valore letto dai documenti.
     *
     * @param  array<int, int>  $picked  posizioni scelte fra le proposte
     * @param  bool  $fromNew  scegli fra le differenze trovate dall'ultima lettura
     * @param  string|null  $purpose  per che cosa serve la perizia, scritto da chi conferma
     */
    public function confirm(
        GrantProgram $program,
        string $key,
        array $picked,
        User $actor,
        bool $fromNew = false,
        ?DocumentChangeApproval $approval = null,
        ?string $purpose = null,
    ): void {
        DB::transaction(function () use ($program, $key, $picked, $actor, $fromNew, $approval, $purpose): void {
            $field = $this->lockedField($program, $key);
            $list = ($fromNew ? $field->new_candidates : $field->candidates) ?? [];
            $chosen = array_values(array_intersect_key($list, array_flip($picked)));
            $rows = $this->fields->isRows($key);

            if ($chosen === [] || (! $rows && count($chosen) > 1 && ! $this->fields->adds($key) && ! $this->varies($key, $chosen)) || count($chosen) !== count(array_unique($picked))) {
                throw ValidationException::withMessages(['field' => 'Scegli un valore fra quelli trovati.']);
            }

            if ($rows) {
                $names = array_map(fn (array $candidate): string => $this->fields->rowKey($key, $candidate['value']), $chosen);

                if (count($names) !== count(array_unique($names))) {
                    throw ValidationException::withMessages(['field' => 'Hai scelto due versioni della stessa voce: tienine una.']);
                }
            }

            $change = $this->change($key, $chosen);

            if (is_string($change['value']) && mb_strlen($change['value']) > 5000) {
                throw ValidationException::withMessages(['field' => 'Insieme sono troppo lunghe: scegline meno, oppure scrivi una sintesi con «Correggi».']);
            }

            $this->applier->apply($program, [$key => ['condition' => $purpose ?? $change['condition'] ?? null] + $change], $actor, $approval);
            $this->decide($field, GrantProgramField::CONFIRMED, $actor);
        });
    }

    /** Una persona scrive il valore giusto al posto di quello proposto. */
    public function correct(GrantProgram $program, string $key, mixed $raw, User $actor, ?string $purpose = null): void
    {
        if ($this->fields->isRows($key)) {
            throw ValidationException::withMessages(['field' => 'Gli elenchi si correggono dal modulo del bando.']);
        }

        ['value' => $value, 'issue' => $issue] = $this->fields->normalize($key, $raw);

        if ($value === null || $issue !== null) {
            throw ValidationException::withMessages(['field' => $this->fields->type($key) === 'ateco'
                ? 'Scrivi solo codici ATECO numerici, separati da virgola: per esempio 10.71, 25.62.'
                : 'Il valore non è valido: controlla come è scritto.']);
        }

        DB::transaction(function () use ($program, $key, $value, $actor, $purpose): void {
            $field = $this->lockedField($program, $key);
            $this->applier->apply($program, [$key => ['value' => $value, 'source' => null, 'passage' => null, 'condition' => $purpose]], $actor);
            $this->decide($field, GrantProgramField::CORRECTED, $actor);
        });
    }

    /** La lettura nuova dice altro, ma vale quello che c'è. */
    public function keepCurrent(GrantProgram $program, string $key): void
    {
        DB::transaction(function () use ($program, $key): void {
            $field = $this->lockedField($program, $key);

            // Resta fra i valori visti: la prossima lettura non lo richiede.
            $field->update(['candidates' => [...($field->candidates ?? []), ...($field->new_candidates ?? [])], 'new_candidates' => null]);
        });
    }

    /**
     * Conferma insieme i campi trovati senza dubbi.
     *
     * @return array{confirmed: int, problems: array<int, string>}
     */
    public function confirmClear(GrantProgram $program, User $actor): array
    {
        $clear = array_filter($this->rows($program), fn (array $row): bool => $row['clear']);
        $confirmed = 0;
        $problems = [];

        foreach ($clear as $row) {
            try {
                $this->confirm($program->fresh() ?? $program, $row['key'], array_column($row['candidates'], 'index'), $actor);
                $confirmed++;
            } catch (ValidationException $exception) {
                $problems[] = $row['label'].': '.$exception->validator->errors()->first();
            } catch (DocumentChangesNeedConfirmation) {
                $problems[] = $row['label'].': cambiano pratiche già aperte, confermali da soli per vedere l\'anteprima.';
            }
        }

        return ['confirmed' => $confirmed, 'problems' => $problems];
    }

    /**
     * I documenti trovati nei PDF che aspettano ancora una decisione, per
     * proporli nel modulo del bando.
     *
     * @return array<int, array{id: int, is_mandatory: bool, client_instructions: string}>
     */
    public function suggestedDocuments(GrantProgram $program): array
    {
        $field = $program->readFields()->where('field', 'document_requirements')->first();

        if (! $field instanceof GrantProgramField) {
            return [];
        }

        // Fra i documenti già decisi, quelli non scelti sono stati scartati.
        $found = collect($field->isDecided() ? $field->new_candidates : [...($field->candidates ?? []), ...($field->new_candidates ?? [])])
            ->pluck('value')
            ->filter(fn (array $value): bool => $value['type'] !== null)
            ->unique('type')
            ->keyBy('type');

        return DocumentType::query()->active()->whereIn('code', $found->keys())->get(['id', 'code'])
            ->map(fn (DocumentType $type): array => [
                'id' => $type->id,
                'is_mandatory' => $found[$type->code]['mandatory'],
                'client_instructions' => (string) $found[$type->code]['notes'],
            ])->all();
    }

    /**
     * I campi da mostrare, nell'ordine del catalogo.
     *
     * @return array<int, array<string, mixed>>
     */
    public function rows(GrantProgram $program): array
    {
        $program->load(['expenseCategories', 'aidIntensities.expenseCategory', 'documentRequirements.documentType']);
        $saved = $program->readFields()->with('reviewer')->get()->keyBy('field');
        $documents = $program->officialDocuments()->get()->keyBy('id');

        $rows = [];

        foreach ($this->fields->keys() as $key) {
            $field = $saved->get($key);

            if ($field instanceof GrantProgramField) {
                $rows[] = $this->row($program, $field, $documents);
            }
        }

        return $rows;
    }

    /**
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @return array<string, mixed>
     */
    private function row(GrantProgram $program, GrantProgramField $field, Collection $documents): array
    {
        $key = $field->field;
        $isRows = $this->fields->isRows($key);
        $current = $this->fields->current($program, $key);
        $describe = fn (?array $list): array => array_map(
            fn (array $candidate, int $index): array => $this->candidateRow($key, $candidate, $index, $documents),
            $list ?? [], array_keys($list ?? [])
        );

        $candidates = $describe($field->candidates);
        $names = array_map(fn (array $candidate): string => $this->fields->rowKey($key, $candidate['value']), $field->candidates ?? []);
        $waiting = $field->new_candidates ?? ($field->isDecided() ? [] : $field->candidates ?? []);
        $varies = $this->varies($key, $waiting);
        $conflict = $field->status === GrantProgramField::PROPOSED && ! $varies
            && match (true) {
                $isRows => count($names) !== count(array_unique($names)),
                // Voci dello stesso documento si sommano: il disaccordo è fra documenti diversi.
                $this->fields->isSet($key) => count(array_unique(array_column($candidates, 'document_id'))) > 1,
                // Un allegato completa l'avviso; una rettifica può sostituirlo.
                $this->fields->adds($key) => in_array(true, array_column($candidates, 'preferred'), true),
                default => count($candidates) > 1,
            };

        if ($key === 'aid_intensities') {
            $candidates = $this->flagIntensities($candidates, $field->candidates ?? [], $documents);
        } elseif ($this->fields->canVary($key) && count($candidates) === 1 && ($field->candidates[0]['condition'] ?? null) !== null) {
            $candidates[0]['issue'] ??= 'Ho trovato l\'importo solo per queste imprese: per le altre controlla l\'Avviso.';
        }

        // L'elenco letto può essere incompleto: lo dice il testo, senza AI.
        $list = $key === 'ateco_included' && $waiting !== []
            ? $this->evidence->atecoMismatch($documents, $this->fields->union($key, array_filter($waiting, fn (array $candidate): bool => $candidate['document_id'] === $waiting[0]['document_id'])), (int) $waiting[0]['document_id'], (int) $waiting[0]['page'])
            : null;

        $shown = $field->isDecided() ? $describe($field->new_candidates) : $candidates;
        $version = null;

        if ($this->fields->type($key) === 'ateco') {
            $all = [...($field->candidates ?? []), ...($field->new_candidates ?? [])];
            $version = $this->evidence->atecoVersion($documents, $all, [...$this->fields->union($key, $all), ...($list['codes'] ?? [])]);
            [$candidates, $shown] = [$this->withTitles($candidates, $version), $this->withTitles($shown, $version)];
        }

        $combines = $this->fields->adds($key) && count($waiting) > 1;
        $purpose = $this->fields->needsPurpose($key, $waiting[0]['value'] ?? null);

        // Sostituirebbe qualcosa che una persona ha già scritto sul bando.
        $overwrites = ! $isRows && $current !== null && ! $this->fields->isDefault($key, $current) && $candidates !== []
            && $this->fields->canonical($key, $current) !== $this->fields->canonical($key, match (true) {
                $this->fields->adds($key) => $this->fields->union($key, $field->candidates ?? []),
                $varies && ! $field->isDecided() => $this->fields->widest($key, array_column($waiting, 'value')),
                default => $field->candidates[0]['value'],
            });

        return [
            'key' => $key,
            'label' => $this->fields->label($key),
            'group' => $this->fields->group($key),
            'type' => $this->fields->type($key),
            'options' => $this->fields->options($key),
            'rows' => $isRows,
            'status' => $field->status,
            'status_label' => GrantProgramField::LABELS[$field->status] ?? $field->status,
            'issue' => $this->fields->readableIssue($field->issue, $this->chapterNames($program, $field)),
            'issue_source' => $this->issueSource($field->issue, $documents),
            'conflict' => $conflict,
            'same_document' => $conflict && count(array_unique(array_column($field->candidates ?? [], 'document_id'))) === 1,
            'varies' => $varies,
            'combines' => $combines,
            'text_list' => $list === null ? null : $list + ['names' => $this->ateco->names($list['codes'], $version)],
            'ateco_version' => $version,
            'current_names' => $this->fields->type($key) === 'ateco' && $current !== null ? $this->ateco->names($current, $version) : [],
            'appraisals' => $key === 'sworn_appraisal' ? $this->evidence->appraisals($documents) : [],
            'purpose' => $key === 'sworn_appraisal' ? $this->purpose($program, $waiting, $documents) : null,
            'mention' => $field->status === GrantProgramField::NOT_FOUND && ($current === null || $this->fields->isDenial($key, $current)) ? $this->evidence->mention($key, $documents) : null,
            'denied' => $this->fields->isDenial($key, $current),
            'overwrites' => $overwrites,
            'candidates' => $candidates,
            'new_candidates' => $field->isDecided() || $field->new_candidates !== null ? $shown : [],
            'current_text' => trim($this->currentText($key, $current)."\n".$this->fields->noteFor($program, $key)) ?: null,
            'current_value' => $isRows ? null : $current,
            'reviewer' => $field->reviewer?->name,
            'reviewed_at' => $field->reviewed_at?->toDateTimeString(),
            'clear' => $field->status === GrantProgramField::PROPOSED && $field->issue === null && ! $conflict && ! $overwrites && $candidates !== [] && ! $varies && $list === null
                && ! ($combines && ! $this->fields->isSet($key)) && ! $purpose
                && ($isRows ? $current === null : true)
                && collect($candidates)->every(fn (array $row): bool => $row['found'] !== false && $row['issue'] === null && ! $row['new_term'] && $row['usable']),
        ];
    }

    /**
     * Il nome accanto al codice, e un avviso se Istat quel codice non ce l'ha.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function withTitles(array $rows, ?string $version): array
    {
        return array_map(function (array $row) use ($version): array {
            $names = $this->ateco->names($row['value'], $version);
            $unknown = array_column(array_filter($names, fn (array $name): bool => $name['title'] === null), 'code');

            if ($unknown !== []) {
                $row['issue'] ??= 'Non sono fra i codici Istat, né 2025 né 2022: '.implode(', ', $unknown).'. Apri la pagina e controlla.';
            }

            return count($names) === 1
                ? ['text' => rtrim($names[0]['code'].' · '.$names[0]['title'], ' ·'), 'names' => []] + $row
                : ['names' => $names] + $row;
        }, $rows);
    }

    /**
     * Per che cosa serve la perizia: quello che c'è già, poi la frase intera
     * del documento, che dice di quali spese parla.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  Collection<int, GrantProgramDocument>  $documents
     */
    private function purpose(GrantProgram $program, array $candidates, Collection $documents): ?string
    {
        if (filled($program->sworn_appraisal_condition)) {
            return $program->sworn_appraisal_condition;
        }

        $texts = [];

        foreach ($candidates as $candidate) {
            $needle = Str::slug($candidate['passage']);
            $texts[] = $candidate['condition'] ?? collect($this->evidence->appraisals($documents))
                ->first(fn (array $mention): bool => $needle !== '' && str_contains(Str::slug($mention['passage']), $needle))['passage']
                ?? $candidate['passage'];
        }

        return $texts === [] ? null : Str::limit(implode("\n", array_unique($texts)), 1900);
    }

    /** @return array<int, string> */
    private function chapterNames(GrantProgram $program, GrantProgramField $field): array
    {
        return [
            ...$program->expenseCategories->pluck('name')->all(),
            ...($field->field === 'aid_intensities' ? array_filter(array_column(array_column($field->candidates ?? [], 'value'), 'chapter')) : []),
        ];
    }

    /**
     * La pagina di cui parla un avviso, per aprirla con un clic.
     *
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @return array{document_id: int, document: string, page: int}|null
     */
    private function issueSource(?string $issue, Collection $documents): ?array
    {
        if ($issue === null || preg_match('/\((?<document>.+), pagina (?<page>\d+)\)/u', $issue, $match) !== 1) {
            return null;
        }

        $document = $documents->first(fn (GrantProgramDocument $document): bool => str_ends_with($match['document'], $document->label()));

        return $document === null ? null : ['document_id' => $document->id, 'document' => $document->label(), 'page' => (int) $match['page']];
    }

    /**
     * Lo stesso importo, diverso per tipo d'impresa: non è un disaccordo.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     */
    private function varies(string $key, array $candidates): bool
    {
        $conditions = array_map(fn (array $candidate): string => $this->fields->conditionKey($candidate['condition'] ?? null), $candidates);

        return count($candidates) > 1 && $this->fields->canVary($key)
            && ! in_array('', $conditions, true) && count(array_unique($conditions)) === count($conditions);
    }

    /**
     * Le percentuali prese da un esempio e quelle già proposte si segnalano:
     * restano visibili, ma non spuntate.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @return array<int, array<string, mixed>>
     */
    private function flagIntensities(array $rows, array $candidates, Collection $documents): array
    {
        foreach ($candidates as $index => $candidate) {
            if ($this->evidence->isExample($documents->get($candidate['document_id']), (int) $candidate['page'])) {
                $rows[$index]['issue'] ??= 'Viene da una pagina con un esempio di calcolo: usa la percentuale scritta nella regola.';
            }
        }

        foreach ($candidates as $index => $candidate) {
            foreach (array_slice($candidates, 0, $index, true) as $earlier => $other) {
                if ($rows[$index]['issue'] === null && $rows[$earlier]['issue'] === null && $this->sameIntensity($candidate, $other)) {
                    $rows[$index]['issue'] = 'Sembra già proposta sopra, come «'.Str::limit($rows[$earlier]['text'], 100).'»: tienine una.';
                }
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $one
     * @param  array<string, mixed>  $other
     */
    private function sameIntensity(array $one, array $other): bool
    {
        [$a, $b] = [$one['value'], $other['value']];

        if ([$a['company_size'], (float) $a['percentage'], (float) $a['max_amount']] !== [$b['company_size'], (float) $b['percentage'], (float) $b['max_amount']]) {
            return false;
        }

        [$first, $second] = [ReadingEvidence::stems($a['chapter']), ReadingEvidence::stems($b['chapter'])];

        // «Innovazione delle PMI» e «Innovazione dei processi» hanno una parola
        // in comune, ma ognuna ha qualcosa che l'altra non dice: sono due regole.
        $contained = fn (array $small, array $large, array $a, array $b): bool => array_diff($small, $large) === []
            && (array_diff($large, $small) === [] || array_diff(ReadingEvidence::marks($a['chapter']), ReadingEvidence::marks($b['chapter'])) === []);

        // Note diverse sullo stesso capitolo possono essere due casi veri: decide una persona.
        return ($one['passage'] === $other['passage'] && $one['document_id'] === $other['document_id'])
            || ($first !== [] && $second !== [] && ($contained($first, $second, $a, $b) || $contained($second, $first, $b, $a)))
            || ($a['chapter'] === null && $b['chapter'] === null && $a['notes'] === $b['notes']);
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @return array<string, mixed>
     */
    private function candidateRow(string $key, array $candidate, int $index, Collection $documents): array
    {
        $document = $documents->get($candidate['document_id']);

        return [
            'index' => $index,
            'name' => $this->fields->rowKey($key, $candidate['value']),
            'text' => $this->fields->display($key, $candidate['value']).(($candidate['condition'] ?? null) === null ? '' : ($this->fields->canVary($key) ? ', ' : ': ').$candidate['condition']),
            'value' => $this->fields->isRows($key) ? null : $candidate['value'],
            'document_id' => $candidate['document_id'],
            'document' => $candidate['document'],
            'available' => $document !== null,
            'outdated' => $document !== null && ! $document->is_current,
            'page' => $candidate['page'],
            'passage' => $candidate['passage'],
            'found' => $candidate['found'],
            'preferred' => $candidate['preferred'],
            // Anche sulle letture già fatte, senza rileggere.
            'issue' => $candidate['issue'] ?? (($candidate['condition'] ?? null) === null || ! $this->fields->canVary($key) ? $this->fields->doubt($key, $candidate['value'], $candidate['passage']) : null),
            'new_term' => $candidate['new_term'],
            // Un documento fuori dai tipi di Growth si legge, ma non si può chiedere al cliente.
            'usable' => $this->fields->type($key) !== 'requirements' || $candidate['value']['type'] !== null,
        ];
    }

    private function currentText(string $key, mixed $current): ?string
    {
        if ($current === null || $this->fields->isDefault($key, $current)) {
            return null;
        }

        return $this->fields->isRows($key)
            ? implode("\n", array_map(fn (mixed $row): string => $this->fields->display($key, $row), $current))
            : $this->fields->display($key, $current);
    }

    /**
     * @param  array<int, array{title: string, url?: string|null, reason: string}>  $problems
     */
    private function read(GrantProgram $program, GrantProgramReading $reading, array $problems, float $limit): void
    {
        [$documents, $unread] = $program->officialDocuments()->where('is_current', true)->get()
            ->partition(fn (GrantProgramDocument $document): bool => $document->isWorthReading());

        foreach ($unread as $document) {
            $problems[] = ['title' => $document->label(), 'url' => $document->source_url, 'reason' => 'Non è un PDF: è in archivio ma non l\'ho letto. Se contiene regole, caricalo in PDF.'];
        }

        $reading->update(['problems' => $problems]);

        if ($documents->isEmpty()) {
            throw new RuntimeException('Non ho trovato PDF da leggere. Carica tu l\'avviso, poi la lettura riparte da sola.');
        }

        if (! (bool) config('fianca.grant_reading.ai_enabled', true)) {
            throw new RuntimeException('La lettura automatica è spenta: i documenti sono in archivio e i dati si scrivono a mano.');
        }

        $reading->update(['status' => GrantProgramReading::READING]);
        ['questions' => $questions, 'pages' => $pages, 'left' => $left, 'cost' => $cost] = $this->planner->plan($documents, self::QUESTIONS);
        $reading->update(['problems' => [...$problems, ...$left]]);

        if ($pages === []) {
            throw new RuntimeException('Nessuno dei documenti si può leggere: guarda qui sotto il motivo.');
        }

        // Prima di spendere: una lettura fermata a metà dal tetto si paga e non serve.
        if ($cost > $limit) {
            $reading->update(['estimated_cost' => $cost]);

            throw new RuntimeException(sprintf(
                'Non ho ancora letto niente e non ho speso niente: i documenti sono molti e la lettura costerebbe circa %s €, oltre il limite di %s €.%s',
                self::euro($cost), self::euro($limit),
                $cost > GrantReadingPlanner::HUB_MAX_EUR ? ' È troppo per una lettura sola: i dati si scrivono a mano.' : ' Decidi tu se avviarla.'
            ));
        }

        $failure = null;
        $missed = [];

        foreach ($questions as ['groups' => $groups, 'batches' => $batches]) {
            $keys = $this->fields->keys(...$groups);
            $found = [];

            try {
                if ($failure instanceof AiGatewayException && in_array($failure->reason(), self::STOPS, true)) {
                    throw $failure;
                }

                if ($batches === []) {
                    throw new RuntimeException('Nessun documento si può leggere per intero.');
                }

                foreach ($batches as $batch) {
                    $answer = $this->reader->read($program, $batch['documents'], $batch['contents'], $keys, $reading->requester);
                    $this->rememberDates($batch['documents'], $answer['documents']);
                    $found = [...$found, ...$answer['fields']];
                    $reading->touch();
                }
            } catch (AiGatewayException|RuntimeException $exception) {
                // Una domanda persa non butta l'altra. I suoi campi non sono «non trovati»: non si sa.
                $failure = $exception;
                $missed = [...$missed, ...array_intersect_key(GrantFieldCatalog::GROUPS, array_flip($groups))];

                continue;
            }

            $this->propose($program, $keys, $found, $documents->keyBy('id'), $pages);
        }

        if ($failure !== null) {
            $why = $failure instanceof AiGatewayException ? $failure->userMessage() : $failure->getMessage();

            throw new RuntimeException($why.' Parti non lette: '.mb_strtolower(implode(', ', $missed)).'.');
        }

        $reading->update(['status' => GrantProgramReading::TO_CONFIRM, 'error' => null, 'finished_at' => Carbon::now()]);
    }

    /**
     * La data scritta sul documento dice quale rettifica è la più recente.
     *
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @param  array<int, array<string, mixed>>  $declared
     */
    private function rememberDates(Collection $documents, array $declared): void
    {
        foreach ($declared as $row) {
            $document = $documents->firstWhere('id', $row['document_id']);
            $date = $this->fields->normalize('window_opens_at', $row['data'] ?? null)['value'];
            $kind = $row['tipo'] ?? null;

            // Il tipo si precisa solo dove il link non diceva niente.
            $document?->update(array_filter([
                'issued_on' => $document->issued_on === null ? $date : null,
                'kind' => $document->kind === GrantProgramDocument::ALLEGATO && in_array($kind, [GrantProgramDocument::RETTIFICA, GrantProgramDocument::AVVISO, GrantProgramDocument::FAQ], true) ? $kind : null,
            ]));
        }
    }

    /**
     * @param  array<int, string>  $keys
     * @param  array<int, array<string, mixed>>  $found
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @param  array<int, array{status: string, pages: array<int, string>, count: int|null}>  $pages
     */
    private function propose(GrantProgram $program, array $keys, array $found, Collection $documents, array $pages): void
    {
        $byKey = array_fill_keys($keys, []);
        $issues = [];
        $budgetChanges = [];

        foreach ($found as $raw) {
            $key = is_string($raw['campo'] ?? null) ? $raw['campo'] : '';
            $budgetChange = $key === GrantDocumentReader::BUDGET_CHANGE && isset($byKey['total_budget']);

            if ((! isset($byKey[$key]) && ! $budgetChange) || ($raw['valore'] ?? null) === null || $raw['valore'] === '') {
                continue;
            }

            $document = $documents->get($raw['document_id']);
            $source = $document === null ? null : $this->source($raw, $document, $pages[$document->id]);

            // Senza fonte non è un dato: è un'ipotesi.
            if ($source === null) {
                continue;
            }

            if ($budgetChange) {
                $budgetChanges[$source['passage']] ??= $source;

                continue;
            }

            ['value' => $value, 'issue' => $issue] = $this->fields->normalize($key, $raw['valore']);

            // Un «no» che il testo non dice è un silenzio, non un dato.
            if ($this->fields->isDenial($key, $value) && $this->fields->doubt($key, $value, $source['passage']) !== null) {
                continue;
            }

            // Un bisogno fuori elenco diventa un tag da approvare.
            if ($value === null && $key === 'need_categories') {
                $key = 'tags';
                ['value' => $value, 'issue' => $issue] = $this->fields->normalize($key, $raw['valore']);
            }

            if ($value === null) {
                $issues[$key][] = $issue.' ('.$source['document'].', pagina '.$source['page'].')';

                continue;
            }

            $condition = $this->fields->condition($key, $raw['valore']);

            $byKey[$key][] = ['value' => $value, 'issue' => $issue] + ($condition === null ? [] : ['condition' => $condition]) + $source + [
                'preferred' => false,
                'new_term' => $key === 'tags' && ! in_array($value, $this->fields->platformTags(), true),
            ];
        }

        foreach (array_intersect(['ateco_included', 'ateco_excluded'], $keys) as $key) {
            $byKey[$key] = $this->joined($byKey[$key]);
        }

        if (isset($byKey['sworn_appraisal'])) {
            $byKey['sworn_appraisal'] = $this->joinedPurposes($byKey['sworn_appraisal']);
        }

        $warning = $this->budgetWarning(array_values($budgetChanges));
        $issues = array_map(fn (array $all): string => $all[0].match (count(array_unique($all))) {
            1 => '',
            2 => ' Un\'altra voce ha un problema simile.',
            default => ' Altre '.(count(array_unique($all)) - 1).' voci hanno problemi simili.',
        }, $issues);

        DB::transaction(function () use ($program, $byKey, $issues, $documents, $warning): void {
            $program = GrantProgram::query()->withoutGlobalScopes()->whereKey($program->id)->lockForUpdate()->firstOrFail();

            foreach ($byKey as $key => $candidates) {
                $this->save($program, $key, $this->ordered($key, $candidates, $documents), $issues[$key] ?? null, $key === 'total_budget' ? $warning : null);
            }
        });
    }

    /**
     * Un elenco lungo arriva a pezzi, una voce per pagina: nello stesso
     * documento sono un elenco solo, non versioni che si contraddicono.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array<string, mixed>>
     */
    private function joined(array $candidates): array
    {
        $lists = [];

        foreach ($candidates as $candidate) {
            $id = $candidate['document_id'];

            if (! isset($lists[$id])) {
                $lists[$id] = $candidate;

                continue;
            }

            $lists[$id]['value'] = array_values(array_unique([...$lists[$id]['value'], ...$candidate['value']]));
            $lists[$id]['issue'] ??= $candidate['issue'];
            // Un pezzo che non si ritrova nel PDF rende incerto tutto l'elenco.
            $lists[$id]['found'] = in_array(false, [$lists[$id]['found'], $candidate['found']], true) ? false : ($lists[$id]['found'] ?? $candidate['found']);
        }

        return array_values($lists);
    }

    /**
     * Una perizia può servire per più spese: con la stessa risposta i casi si
     * tengono tutti, non solo il primo.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @return array<int, array<string, mixed>>
     */
    private function joinedPurposes(array $candidates): array
    {
        $byValue = [];

        foreach ($candidates as $candidate) {
            $known = $byValue[$candidate['value']] ?? null;

            if ($known === null) {
                $byValue[$candidate['value']] = $candidate;
            } elseif (($candidate['condition'] ?? null) !== null) {
                $lines = array_filter([...explode("\n", $known['condition'] ?? ''), $candidate['condition']]);
                $byValue[$candidate['value']]['condition'] = implode("\n", array_unique($lines));
            }
        }

        return array_values($byValue);
    }

    /**
     * Gli atti che cambiano la dotazione, con le loro parole: il conto lo fa
     * una persona, perché due atti possono parlare della stessa riduzione.
     *
     * @param  array<int, array{document: string, page: int, passage: string, found: bool|null}>  $changes
     */
    private function budgetWarning(array $changes): ?string
    {
        if ($changes === []) {
            return null;
        }

        $quotes = array_map(fn (array $change): string => sprintf(
            '«%s» (%s, pagina %d%s)', Str::limit($change['passage'], 130), Str::limit($change['document'], 50), $change['page'],
            $change['found'] === false ? ', da controllare' : ''
        ), array_slice($changes, 0, 2));
        $more = count($changes) - count($quotes);

        return 'La dotazione risulta modificata, il totale non è ricalcolato: '.implode('; ', $quotes)
            .($more === 0 ? '.' : ($more === 1 ? '; e un altro passaggio.' : "; e altri {$more} passaggi."));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array{status: string, pages: array<int, string>, count: int|null}  $text
     * @return array{document_id: int, document: string, page: int, passage: string, found: bool|null}|null
     */
    private function source(array $raw, GrantProgramDocument $document, array $text): ?array
    {
        $passage = is_scalar($raw['passaggio'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', (string) $raw['passaggio'])) : '';
        $page = is_numeric($raw['pagina'] ?? null) ? (int) $raw['pagina'] : 0;

        if ($passage === '' || $page < 1) {
            return null;
        }

        $readable = $text['status'] === GrantProgramDocument::TEXT_READABLE;
        $located = $readable ? $this->text->locate($passage, $page, $text['pages']) : null;

        if ($located === null && $text['count'] !== null && $page > $text['count']) {
            return null;
        }

        return [
            'document_id' => $document->id,
            'document' => $document->label(),
            'page' => $located ?? $page,
            'passage' => mb_substr($passage, 0, 300),
            // Null: è una scansione, non si può controllare.
            'found' => $readable ? $located !== null : null,
        ];
    }

    /**
     * Prima la rettifica più recente, poi l'avviso, poi il resto. I doppioni cadono.
     *
     * @param  array<int, array<string, mixed>>  $candidates
     * @param  Collection<int, GrantProgramDocument>  $documents
     * @return array<int, array<string, mixed>>
     */
    private function ordered(string $key, array $candidates, Collection $documents): array
    {
        $rank = array_flip(array_keys(GrantProgramDocument::KINDS));
        $weight = function (array $candidate) use ($documents, $rank): array {
            $document = $documents->get($candidate['document_id']);

            if ($document === null) {
                return [9, 0];
            }

            return [$rank[$document->kind] ?? 9, -(int) ($document->issued_on ?? $document->acquired_at)?->timestamp];
        };

        usort($candidates, fn (array $a, array $b): int => $weight($a) <=> $weight($b));
        $unique = [];

        foreach ($candidates as $candidate) {
            $unique[$this->identity($key, $candidate)] ??= $candidate;
        }

        $seen = [];
        $counts = array_count_values(array_map(fn (array $candidate): string => $this->fields->rowKey($key, $candidate['value']), $unique));

        return array_values(array_map(function (array $candidate) use ($key, $documents, $counts, &$seen): array {
            $name = $this->fields->rowKey($key, $candidate['value']);
            $first = ! isset($seen[$name]);
            $seen[$name] = true;

            return ['preferred' => $first && $counts[$name] > 1
                && $documents->get($candidate['document_id'])?->kind === GrantProgramDocument::RETTIFICA] + $candidate;
        }, $unique));
    }

    /** @param  array<string, mixed>  $candidate */
    private function identity(string $key, array $candidate): string
    {
        return $this->fields->rowKey($key, $candidate['value']).'='.$this->fields->canonical($key, $candidate['value'])
            .'|'.($this->fields->canVary($key) ? $this->fields->conditionKey($candidate['condition'] ?? null) : '');
    }

    /** @param  array<int, array<string, mixed>>  $candidates */
    private function save(GrantProgram $program, string $key, array $candidates, ?string $issue, ?string $warning = null): void
    {
        $field = GrantProgramField::query()->withoutGlobalScopes()
            ->firstOrNew(['grant_program_id' => $program->id, 'field' => $key], ['tenant_id' => $program->tenant_id]);
        $issue = trim($warning.' '.$issue) ?: null;

        if (! $field->exists || ! $field->isDecided()) {
            $field->fill([
                'status' => $candidates === [] ? GrantProgramField::NOT_FOUND : GrantProgramField::PROPOSED,
                'candidates' => $candidates === [] ? null : $candidates,
                'issue' => $issue === null ? null : mb_substr($issue, 0, 500),
            ])->save();

            return;
        }

        // Già deciso: si mostra solo quello che è nuovo rispetto al bando e a quanto già visto.
        $current = $this->fields->current($program, $key);
        $current = $current === null ? [] : ($this->fields->isRows($key) ? $current : [$current]);
        $known = array_map(fn (mixed $value): string => $this->identity($key, ['value' => $value]), $current);
        $known = [...$known, ...array_map(fn (array $candidate): string => $this->identity($key, $candidate), $field->candidates ?? [])];
        $new = array_values(array_filter($candidates, fn (array $candidate): bool => ! in_array($this->identity($key, $candidate), $known, true)));

        // Le stesse scelte, divise in modo diverso, non sono una novità.
        if ($new !== [] && $current !== [] && $this->fields->adds($key)
            && $this->fields->canonical($key, $this->fields->union($key, $candidates)) === $this->fields->canonical($key, $current[0])) {
            $new = [];
        }

        // Se cambia l'importo di un tipo d'impresa si rivedono tutti: la nota si riscrive intera.
        // E chi aggiunge una voce a un elenco deve vedere anche quelle di prima: la scelta lo riscrive.
        if ($new !== [] && ($this->varies($key, $candidates) || $this->fields->adds($key))) {
            $new = $candidates;
        }

        $field->update(['new_candidates' => $new === [] ? null : $new, 'issue' => $warning === null ? null : mb_substr($warning, 0, 500)]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $chosen
     * @return array{value: mixed, source: string|null, passage: string|null, note?: string|null, condition?: string|null}
     */
    private function change(string $key, array $chosen): array
    {
        if ($this->fields->isRows($key)) {
            return ['value' => array_column($chosen, 'value'), 'source' => null, 'passage' => null];
        }

        $conditional = $this->fields->canVary($key) && ($chosen[0]['condition'] ?? null) !== null;
        $sources = array_unique(array_map(fn (array $candidate): string => $candidate['document'].', pagina '.$candidate['page'], $chosen));

        return [
            'value' => match (true) {
                $conditional => $this->fields->widest($key, array_column($chosen, 'value')),
                $this->fields->adds($key) => $this->fields->union($key, $chosen),
                default => $chosen[0]['value'],
            },
            'note' => $conditional ? $this->fields->amountNote($key, $chosen) : null,
            'condition' => $key === 'sworn_appraisal' ? $chosen[0]['condition'] ?? null : null,
            'source' => $this->fields->adds($key) ? Str::limit(implode('; ', $sources), 490) : $sources[0],
            'passage' => $chosen[0]['passage'],
        ];
    }

    private function decide(GrantProgramField $field, string $status, User $actor): void
    {
        $field->update([
            'status' => $status,
            'candidates' => [...($field->candidates ?? []), ...($field->new_candidates ?? [])] ?: null,
            'new_candidates' => null,
            'issue' => null,
            'reviewed_by' => $actor->id,
            'reviewed_at' => Carbon::now(),
        ]);
    }

    private function lockedField(GrantProgram $program, string $key): GrantProgramField
    {
        $field = $program->readFields()->where('field', $key)->lockForUpdate()->first();

        return $field instanceof GrantProgramField
            ? $field
            : throw ValidationException::withMessages(['field' => 'Questo campo non è ancora stato letto.']);
    }

    private function readingOf(int $programId): ?GrantProgramReading
    {
        return GrantProgramReading::query()->withoutGlobalScopes()->where('grant_program_id', $programId)->first();
    }
}
