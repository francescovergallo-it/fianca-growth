<?php

namespace App\Services\Grants;

use App\Enums\AuditAction;
use App\Enums\GrantDeadlineType;
use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\ValidationState;
use App\Events\GrantProgramCatalogued;
use App\Exceptions\DocumentChangesNeedConfirmation;
use App\Exceptions\DuplicateGrantProgramException;
use App\Jobs\ProvisionDriveFolders;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\GrantProgramChange;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\Documents\DocumentChangeApproval;
use App\Services\Grants\Documents\DocumentChangePlan;
use App\Services\Grants\Documents\DocumentInheritance;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Punto unico di scrittura del catalogo dei bandi.
 *
 * Il catalogo è la fonte di tutte le regole che la piattaforma verifica: se un
 * massimale è sbagliato qui, è sbagliato su tutte le pratiche collegate, e lo
 * si scopre in rendicontazione. Per questo la scrittura passa da un solo
 * posto, scrive sempre in transazione e registra chi ha toccato cosa.
 *
 * Le righe figlie (capitoli, intensità, regole, documenti) si sincronizzano
 * per chiave stabile — il `code` per i capitoli, l'`id` per le altre — invece
 * di essere cancellate e ricreate: un capitolo ricreato cambierebbe id e
 * staccherebbe le spese già classificate.
 */
class GrantCatalogueService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly DuplicateGrantFinder $duplicates,
        private readonly AlertEngine $alerts,
        private readonly DocumentInheritance $inheritance,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DuplicateGrantProgramException se il catalogo ha già qualcosa che
     *                                        sembra lo stesso bando e nessuno ha confermato
     */
    public function create(array $data, User $actor, bool $confirmDuplicate = false): GrantProgram
    {
        if (! $confirmDuplicate && ($found = $this->duplicates->find($data)) !== []) {
            throw new DuplicateGrantProgramException($found);
        }

        $program = DB::transaction(function () use ($data, $actor): GrantProgram {
            $program = new GrantProgram;
            $program->fill($this->programAttributes($data));
            $program->slug = $this->uniqueSlug($data['slug'] ?? null, (string) $data['name']);
            $program->created_by = $actor->id;
            $program->updated_by = $actor->id;

            // Un bando appena inserito non è un dato verificato.
            $program->validation_state = ValidationState::DaValidare;
            $program->save();

            $this->recordWindow($program, [], $actor);
            $this->alerts->syncProgramDeadline($program);

            $this->syncChildren($program, $data);

            $this->audit->log(
                action: AuditAction::GrantProgramCreated,
                subject: $program,
                meta: [
                    'name' => $program->name,
                    'slug' => $program->slug,
                ],
                actor: $actor,
            );

            return $program->fresh() ?? $program;
        });

        GrantProgramCatalogued::dispatch($program, $actor);
        ProvisionDriveFolders::queueFor(ProvisionDriveFolders::TARGET_PROGRAM, $program->id);

        return $program;
    }

    /**
     * I bandi fra cui scegliere per una pratica, con quello che serve a
     * distinguerne due dal nome simile.
     *
     * Entrano anche le bozze da validare: un operatore le aggiunge mentre crea
     * la pratica. Un bando validato e poi spento no, salvo sia già il suo.
     *
     * @return array<int, array<string, mixed>>
     */
    public function selectable(?int $currentId = null): array
    {
        return GrantProgram::query()
            ->where(fn ($query) => $query
                ->where('is_active', true)
                ->orWhere('validation_state', ValidationState::DaValidare->value)
                ->when($currentId !== null, fn ($inner) => $inner->orWhere('id', $currentId)))
            ->orderBy('name')
            ->orderByDesc('edition')
            ->get()
            ->map(fn (GrantProgram $program): array => $this->option($program))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function option(GrantProgram $program): array
    {
        return $program->windowPayload() + [
            'id' => $program->id,
            'name' => $program->name,
            'code' => $program->code,
            'edition' => $program->edition,
            'measure' => $program->measure,
            'funding_entity' => $program->funding_entity,
            'territory' => $program->territory,
            'requires_cup' => $program->requires_cup_in_payment_reason === true || $program->requires_cup_in_invoice === true,
            'to_validate' => ! ($program->validation_state?->isValidated() ?? false),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws DocumentChangesNeedConfirmation se cambiano i documenti di pratiche
     *                                         aperte e nessuno ha confermato l'anteprima
     */
    public function update(GrantProgram $program, array $data, User $actor, ?DocumentChangeApproval $approval = null): GrantProgram
    {
        return DB::transaction(function () use ($program, $data, $actor, $approval): GrantProgram {
            $before = $this->windowValues($program);
            $this->fillKeepingStatus($program, $this->programAttributes($data));

            if (array_key_exists('slug', $data) || $program->slug === null) {
                $program->slug = $this->uniqueSlug(
                    $data['slug'] ?? null,
                    (string) ($data['name'] ?? $program->name),
                    $program->id
                );
            }

            $program->updated_by = $actor->id;

            // Modificare un bando già validato lo rimette in discussione: i
            // numeri cambiati non sono stati verificati da nessuno.
            if ($program->isDirty() && $program->validation_state->isValidated()) {
                $program->validation_state = ValidationState::DaValidare;
                $program->validated_by = null;
                $program->validated_at = null;
            }

            $program->save();

            $this->recordWindow($program, $before, $actor);
            $this->alerts->syncProgramDeadline($program);

            $documentsBefore = $this->inheritance->snapshot($program);
            $this->syncChildren($program, $data);
            $plan = array_key_exists('document_requirements', $data)
                ? $this->inheritance->propagate($program, $documentsBefore, $actor, $approval)
                : null;
            $this->alerts->syncProgramPhases($program);

            $this->audit->log(
                action: AuditAction::GrantProgramUpdated,
                subject: $program,
                meta: [
                    'name' => $program->name,
                ] + ($plan === null || $plan->involved() === 0 ? [] : [
                    'documents_updated_on' => $plan->involved(),
                    'clients_notified' => $approval?->notice->value,
                ]),
                actor: $actor,
            );

            return $program->fresh() ?? $program;
        });
    }

    /**
     * Aggiunge un documento solo, lasciando il resto del bando com'è.
     *
     * È la strada di «Per tutte le pratiche di questo bando», dalla pratica.
     *
     * @throws DocumentChangesNeedConfirmation
     * @throws RuntimeException se il bando lo chiede già in quella fase
     */
    public function addDocument(
        GrantProgram $program,
        DocumentType $type,
        GrantPhase $phase,
        bool $mandatory,
        ?string $instructions,
        User $actor,
        ?DocumentChangeApproval $approval,
    ): DocumentChangePlan {
        return DB::transaction(function () use ($program, $type, $phase, $mandatory, $instructions, $actor, $approval): DocumentChangePlan {
            GrantProgram::query()->whereKey($program->id)->lockForUpdate()->first();

            $before = $this->inheritance->snapshot($program);
            $same = $program->documentRequirements()->where('document_type_id', $type->id)->get()
                ->filter(fn (GrantDocumentRequirement $r): bool => $r->phase->current() === $phase);

            if ($same->contains('is_active', true)) {
                throw new RuntimeException('Il bando chiede già questo documento nella stessa fase.');
            }

            ($same->firstWhere('phase', $phase) ?? $program->documentRequirements()->make([
                'document_type_id' => $type->id,
                'phase' => $phase,
                'scope' => GrantDocumentRequirement::scopeFor($type),
            ]))->fill([
                'is_mandatory' => $mandatory,
                'client_instructions' => $instructions,
                'sort_order' => (int) $program->documentRequirements()->max('sort_order') + 1,
                'is_active' => true,
            ])->save();

            // Chi chiede un documento smentisce «in questa fase non ne servono».
            $program->update([
                'updated_by' => $actor->id,
                'has_interim_reports' => $program->has_interim_reports || $phase === GrantPhase::InterimReport,
                'phases_without_documents' => array_values(array_diff($program->phases_without_documents ?? [], [$phase->value])),
            ]);

            $plan = $this->inheritance->propagate($program, $before, $actor, $approval);
            $this->alerts->syncProgramPhases($program);

            $this->audit->log(
                action: AuditAction::GrantProgramUpdated,
                subject: $program,
                meta: [
                    'name' => $program->name,
                    'document_added' => $type->name,
                    'documents_updated_on' => $plan->involved(),
                    'clients_notified' => $approval?->notice->value,
                ],
                actor: $actor,
            );

            return $plan;
        });
    }

    /**
     * Dichiara che i dati normativi del bando sono stati verificati su fonte.
     *
     * È un atto con un responsabile: resta scritto chi e quando. Marca anche
     * le righe figlie, perché una regola «da validare» dentro un bando
     * «validato» sarebbe una contraddizione che l'interfaccia non sa mostrare.
     */
    public function markValidated(GrantProgram $program, User $actor): GrantProgram
    {
        return DB::transaction(function () use ($program, $actor): GrantProgram {
            $stamp = [
                'validation_state' => ValidationState::Validata->value,
                'validated_by' => $actor->id,
                'validated_at' => Carbon::now(),
            ];

            $program->forceFill($stamp)->save();

            $program->expenseCategories()->update($stamp);
            $program->aidIntensities()->update($stamp);
            $program->rules()->update($stamp);

            $this->audit->log(
                action: AuditAction::GrantProgramValidated,
                subject: $program,
                meta: [
                    'name' => $program->name,
                ],
                actor: $actor,
            );

            return $program->fresh() ?? $program;
        });
    }

    /**
     * Un bando collegato a commesse o pratiche non si elimina: si disattiva.
     *
     * Eliminarlo scollegherebbe silenziosamente le pratiche dal loro bando, e
     * una pratica senza bando non ha regole da verificare.
     */
    public function delete(GrantProgram $program, User $actor): void
    {
        $linkedApplications = GrantApplication::query()->withTrashed()->where('grant_program_id', $program->id)->count();

        if ($linkedApplications > 0) {
            throw new RuntimeException(
                "Il bando è collegato a {$linkedApplications} pratiche: disattivalo invece di eliminarlo."
            );
        }

        $linkedProjects = $program->projects()->count();

        if ($linkedProjects > 0) {
            throw new RuntimeException(
                "Il bando è collegato a {$linkedProjects} commesse: disattivalo invece di eliminarlo."
            );
        }

        DB::transaction(function () use ($program, $actor): void {
            $this->audit->log(
                action: AuditAction::GrantProgramDeleted,
                subject: $program,
                meta: [
                    'name' => $program->name,
                ],
                actor: $actor,
            );

            $program->delete();
        });
    }

    /**
     * Attributi del bando, esclusi quelli gestiti dal service.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function programAttributes(array $data): array
    {
        $keys = [
            'name',
            'code',
            'edition',
            'radar_item_id',
            'funding_entity',
            'measure',
            'territory',
            'description',
            'official_url',
            'aid_scheme',
            'aid_forms',
            'cumulation_notes',
            'window_opens_at',
            'window_closes_at',
            'deadline_type',
            'window_closes_time',
            'window_source',
            'window_note',
            'status',
            'eligible_company_sizes',
            'ateco_included',
            'ateco_excluded',
            'need_categories',
            'tags',
            'notes',
            'google_drive_folder_id',
            'awarded_practice_drive_file_id',
            'closed_practice_drive_file_id',
            'is_active',
            'has_interim_reports',
            'phases_without_documents',

            /*
             * La durata del vincolo e i dati della rendicontazione.
             *
             * Fino al 27/11/2026 mancavano da questo elenco: `retention_months`
             * era nel modulo e nella validazione, ma il valore non si salvava
             * — si scriveva «36», si premeva salva, e il confronto con la
             * scadenza del titolo della sede non partiva mai. I dati della
             * rendicontazione non avevano nemmeno un campo nel modulo.
             */
            'retention_months',
            'partial_payment_reporting',
            'spending_constraint',
            'spending_constraint_note',
            'requires_cup_in_payment_reason',
            'requires_invoice_in_payment_reason',
            'integration_response_days',
            'requires_supplier_release',
            'supplier_release_template',
            'requires_sworn_appraisal_related',
            'max_aid_amount',
            'requires_cup_in_invoice',
            'sworn_appraisal',
            'sworn_appraisal_condition',
            'supplier_release_url',
            'supplier_release_file_path',
            'supplier_release_file_name',
            'reporting_sources',
            'territory_level',
            'selection_mode',
            'beneficiaries',
            'total_budget',
            'min_investment_amount',
            'max_investment_amount',
            'excluded_expenses',
            'reporting_rules',
            'requires_cig',
            'incentive_reference_event',
            'incentive_reference_date',
        ];

        $attributes = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                $attributes[$key] = $data[$key];
            }
        }

        // «Non trovata» e una data insieme si smentirebbero.
        if (($attributes['deadline_type'] ?? null) === GrantDeadlineType::Unknown->value) {
            $attributes['window_closes_at'] = null;
        }

        // Tipo non scelto: lo decide la data, vedi GrantProgram::booted.
        if (array_key_exists('deadline_type', $attributes) && blank($attributes['deadline_type'])) {
            unset($attributes['deadline_type']);
        }

        return $attributes;
    }

    /**
     * Lo stato scelto da una persona prevale sulle date.
     *
     * Il modulo mostra lo stato che vale oggi. Se torna indietro uguale non è
     * una scelta: resta quello scritto, che le date continuano a far avanzare.
     * Se è diverso è una scelta, e quando le date la contraddicono si blocca
     * finché qualcuno non cambia le date o lo stato.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function fillKeepingStatus(GrantProgram $program, array $attributes): void
    {
        $shown = $program->effectiveStatus();
        $datesBefore = $this->dates($program);
        $chosen = $attributes['status'] ?? null;
        $chosen = $chosen instanceof GrantProgramStatus ? $chosen : GrantProgramStatus::tryFrom((string) $chosen);

        if ($chosen === null || $chosen === $shown) {
            unset($attributes['status']);
            $program->fill($attributes);

            if ($this->dates($program) !== $datesBefore) {
                $program->status_locked = false;
            }

            return;
        }

        $program->fill($attributes);
        $program->status_locked = false;
        $program->status_locked = $program->effectiveStatus() !== $chosen;
    }

    /**
     * @return array<int, string|null>
     */
    private function dates(GrantProgram $program): array
    {
        return [
            $program->window_opens_at?->toDateString(),
            $program->window_closes_at?->toDateString(),
            $program->window_closes_time,
            $program->deadline_type?->value,
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function windowValues(GrantProgram $program): array
    {
        return [
            'status' => $program->effectiveStatus()->label(),
            'opens' => $program->window_opens_at?->format('d/m/Y'),
            'deadline' => $program->deadlineText(),
        ];
    }

    /**
     * Ogni cambio di stato o di date resta scritto, con la fonte e chi l'ha fatto.
     *
     * @param  array<string, string|null>  $before
     */
    private function recordWindow(GrantProgram $program, array $before, User $actor): void
    {
        foreach ($this->windowValues($program) as $field => $value) {
            if ($value === ($before[$field] ?? null)) {
                continue;
            }

            GrantProgramChange::query()->create([
                'tenant_id' => $program->tenant_id,
                'grant_program_id' => $program->id,
                'field' => $field,
                'old_value' => $before[$field] ?? null,
                'new_value' => $value,
                'source' => $program->window_source,
                'note' => $program->window_note,
                'user_id' => $actor->id,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function syncChildren(GrantProgram $program, array $data): void
    {
        if (array_key_exists('expense_categories', $data)) {
            $this->syncExpenseCategories($program, (array) $data['expense_categories']);
        }

        if (array_key_exists('rules', $data)) {
            $this->syncRules($program, (array) $data['rules']);
        }

        if (array_key_exists('aid_intensities', $data)) {
            $this->syncAidIntensities($program, (array) $data['aid_intensities']);
        }

        if (array_key_exists('document_requirements', $data)) {
            $this->syncDocumentRequirements($program, (array) $data['document_requirements']);
        }
    }

    /**
     * I capitoli si riconoscono dal `code`, non dalla posizione nel form.
     *
     * Ricrearli cambierebbe il loro id e staccherebbe le spese già
     * classificate e le voci di piano: la rendicontazione perderebbe la
     * classificazione fatta a mano dall'operatore.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function syncExpenseCategories(GrantProgram $program, array $rows): void
    {
        $this->renameChapters($program, $rows);

        $seen = [];

        foreach (array_values($rows) as $index => $row) {
            $code = trim((string) ($row['code'] ?? ''));

            if ($code === '') {
                continue;
            }

            $seen[] = $code;

            $program->expenseCategories()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => (string) ($row['name'] ?? $code),
                    'description' => $row['description'] ?? null,
                    'min_share_percent' => $this->nullableFloat($row['min_share_percent'] ?? null),
                    'max_share_percent' => $this->nullableFloat($row['max_share_percent'] ?? null),
                    'min_amount' => $this->nullableFloat($row['min_amount'] ?? null),
                    'max_amount' => $this->nullableFloat($row['max_amount'] ?? null),
                    'counts_toward_threshold' => (bool) ($row['counts_toward_threshold'] ?? false),
                    'threshold_group' => $this->nullableString($row['threshold_group'] ?? null),
                    'sort_order' => (int) ($row['sort_order'] ?? $index),
                    'is_active' => (bool) ($row['is_active'] ?? true),
                ]
            );
        }

        // I capitoli rimossi dal form si disattivano, non si cancellano: le
        // spese già imputate devono continuare a sapere a cosa appartengono.
        $program->expenseCategories()
            ->when($seen !== [], fn ($query) => $query->whereNotIn('code', $seen))
            ->update(['is_active' => false]);
    }

    /**
     * Finché il bando non è in uso, correggere un codice rinomina il capitolo.
     *
     * Senza questo passaggio il codice nuovo ne creerebbe un altro, e il
     * vecchio resterebbe disattivato in elenco. Con almeno una pratica il
     * codice non cambia più: lo rifiuta la validazione, e qui non si tocca.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function renameChapters(GrantProgram $program, array $rows): void
    {
        $chapters = $program->expenseCategories()->get()->keyBy('id');
        $renamed = [];

        foreach ($rows as $row) {
            $chapter = $chapters->get((int) ($row['id'] ?? 0));
            $code = trim((string) ($row['code'] ?? ''));

            if ($chapter !== null && $code !== '' && $chapter->code !== $code) {
                $renamed[$code] = $chapter;
            }
        }

        if ($renamed === [] || $program->isInUse()) {
            return;
        }

        // Due passaggi: scambiare i codici di due capitoli li farebbe
        // incontrare a metà strada, e il codice è unico nel bando.
        foreach ($renamed as $chapter) {
            $chapter->update(['code' => 'tmp-'.$chapter->id]);
        }

        // Un capitolo già tolto può tenere occupato il codice che ora serve.
        foreach ($renamed as $code => $chapter) {
            $holder = $program->expenseCategories()->where('code', (string) $code)->first();

            if ($holder !== null) {
                $holder->update(['code' => mb_substr((string) $code, 0, 35).'-old-'.$holder->id]);
            }

            $chapter->update(['code' => (string) $code]);
        }
    }

    /**
     * Collega o toglie il file del modello di liberatoria.
     *
     * Il testo incollato, se c'è, resta: serve al facsimile precompilato.
     */
    public function setReleaseFile(GrantProgram $program, ?UploadedFile $file, User $actor): void
    {
        $old = $program->supplier_release_file_path;
        $path = $file?->store('grant-release-models/'.$program->tenant_id, 'local');

        if ($path === false) {
            throw new RuntimeException('Il file non è stato salvato. Riprova.');
        }

        $this->update($program, [
            'supplier_release_file_path' => $path,
            'supplier_release_file_name' => $file === null ? null : mb_substr($file->getClientOriginalName(), 0, 255),
        ], $actor);

        if ($old !== null) {
            Storage::disk('local')->delete($old);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function syncRules(GrantProgram $program, array $rows): void
    {
        $keptIds = [];

        foreach (array_values($rows) as $index => $row) {
            $message = trim((string) ($row['message'] ?? ''));

            if ($message === '') {
                continue;
            }

            $attributes = [
                'type' => (string) ($row['type'] ?? ''),
                'scope' => $this->nullableArray($row['scope'] ?? null),
                'params' => $this->nullableArray($row['params'] ?? null),
                'message' => $message,
                'source' => $this->nullableString($row['source'] ?? null),
                'note' => $this->nullableString($row['note'] ?? null),
                'severity' => (string) ($row['severity'] ?? 'warning'),
                'is_active' => (bool) ($row['is_active'] ?? true),
                'sort_order' => (int) ($row['sort_order'] ?? $index),
            ];

            $id = isset($row['id']) ? (int) $row['id'] : 0;
            $existing = $id > 0 ? $program->rules()->whereKey($id)->first() : null;

            if ($existing !== null) {
                $existing->fill($attributes);

                // Cambiare i numeri di una regola validata la riporta a
                // «da validare»: nessuno ha verificato il valore nuovo.
                if ($existing->isDirty() && $existing->validation_state->isValidated()) {
                    $existing->validation_state = ValidationState::DaValidare;
                    $existing->validated_by = null;
                    $existing->validated_at = null;
                }

                $existing->save();
                $keptIds[] = (int) $existing->id;

                continue;
            }

            $created = $program->rules()->create($attributes + [
                'validation_state' => ValidationState::DaValidare->value,
            ]);

            $keptIds[] = (int) $created->id;
        }

        $program->rules()
            ->when($keptIds !== [], fn ($query) => $query->whereNotIn('id', $keptIds))
            ->delete();
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function syncAidIntensities(GrantProgram $program, array $rows): void
    {
        $keptIds = [];
        $categoryIdsByCode = $program->expenseCategories()->pluck('id', 'code')->all();

        foreach (array_values($rows) as $row) {
            $percentage = $this->nullableFloat($row['percentage'] ?? null);
            $maxAmount = $this->nullableFloat($row['max_amount'] ?? null);

            // Una riga senza né percentuale né massimale non dice nulla.
            if ($percentage === null && $maxAmount === null) {
                continue;
            }

            $categoryId = null;

            if (isset($row['category_code']) && $row['category_code'] !== '') {
                $categoryId = $categoryIdsByCode[(string) $row['category_code']] ?? null;
            } elseif (isset($row['grant_expense_category_id']) && $row['grant_expense_category_id'] !== '') {
                $categoryId = (int) $row['grant_expense_category_id'];
            }

            $attributes = [
                'grant_expense_category_id' => $categoryId,
                'company_size' => $this->nullableString($row['company_size'] ?? null),
                'percentage' => $percentage,
                'max_amount' => $maxAmount,
                'notes' => $row['notes'] ?? null,
            ];

            $id = isset($row['id']) ? (int) $row['id'] : 0;
            $existing = $id > 0 ? $program->aidIntensities()->whereKey($id)->first() : null;

            if ($existing !== null) {
                $existing->fill($attributes);

                if ($existing->isDirty() && $existing->validation_state->isValidated()) {
                    $existing->validation_state = ValidationState::DaValidare;
                    $existing->validated_by = null;
                    $existing->validated_at = null;
                }

                $existing->save();
                $keptIds[] = (int) $existing->id;

                continue;
            }

            $created = $program->aidIntensities()->create($attributes + [
                'validation_state' => ValidationState::DaValidare->value,
            ]);

            $keptIds[] = (int) $created->id;
        }

        $program->aidIntensities()
            ->when($keptIds !== [], fn ($query) => $query->whereNotIn('id', $keptIds))
            ->delete();
    }

    /**
     * I documenti si riconoscono da tipo e fase.
     *
     * Il gruppo (aziendale o specifico) lo dà il tipo. Una riga già scritta
     * tiene il suo finché non si converte: i cambi si vedono nell'anteprima,
     * non salvando il bando per un altro motivo.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function syncDocumentRequirements(GrantProgram $program, array $rows): void
    {
        $keptIds = [];
        $existing = $program->documentRequirements()->get();
        $types = DocumentType::query()->whereKey(array_column($rows, 'document_type_id'))->get()->keyBy('id');

        foreach (array_values($rows) as $index => $row) {
            $documentTypeId = isset($row['document_type_id']) ? (int) $row['document_type_id'] : 0;
            $phase = GrantPhase::tryFrom((string) ($row['phase'] ?? ''))?->current();

            if ($documentTypeId <= 0 || $phase === null) {
                continue;
            }

            // Una riga della vecchia «Valutazione» è la stessa riga di «Domanda».
            $same = $existing->filter(fn (GrantDocumentRequirement $r): bool => (int) $r->document_type_id === $documentTypeId
                && $r->phase->current() === $phase);
            $keptIds = [...$keptIds, ...$same->pluck('id')->all()];

            $requirement = $same->firstWhere('phase', $phase) ?? $same->first()
                ?? $program->documentRequirements()->make([
                    'document_type_id' => $documentTypeId,
                    'phase' => $phase,
                    'scope' => GrantDocumentRequirement::scopeFor($types->get($documentTypeId)),
                ]);

            $requirement->fill(
                [
                    'is_mandatory' => (bool) ($row['is_mandatory'] ?? true),
                    'client_instructions' => $this->nullableString($row['client_instructions'] ?? null),
                    'internal_notes' => array_key_exists('internal_notes', $row)
                        ? $this->nullableString($row['internal_notes'])
                        : $requirement->internal_notes,
                    'needs_review' => (bool) ($row['needs_review'] ?? false),

                    // Richiesto solo sopra questa soglia d'investimento (es. DNSH).
                    'min_investment_amount' => isset($row['min_investment_amount']) && $row['min_investment_amount'] !== ''
                        ? (float) $row['min_investment_amount']
                        : null,
                    'template_path' => array_key_exists('template_path', $row)
                        ? $this->nullableString($row['template_path'])
                        : $requirement->template_path,
                    'template_url' => $this->nullableString($row['template_url'] ?? null),
                    'sort_order' => (int) ($row['sort_order'] ?? $index),
                    'is_active' => (bool) ($row['is_active'] ?? true),
                ]
            )->save();

            // Due righe uguali nello stesso salvataggio sono una riga sola.
            $existing->push($requirement);
            $keptIds[] = (int) $requirement->id;

            // Chi chiede documenti di SAL prevede i SAL.
            if ($phase === GrantPhase::InterimReport && ! $program->has_interim_reports) {
                $program->update(['has_interim_reports' => true]);
            }
        }

        // Le vecchie righe di «Valutazione» già unite non arrivano al modulo:
        // non vederle non è toglierle.
        $gone = $program->documentRequirements()
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('phase', '!=', GrantPhase::Evaluation->value))
            ->when($keptIds !== [], fn ($query) => $query->whereNotIn('id', $keptIds))
            ->get();

        foreach ($gone as $requirement) {
            // Le fasi già presentate tengono anche le istruzioni di allora.
            if (filled($requirement->client_instructions)) {
                GrantApplicationDocument::query()
                    ->where('grant_document_requirement_id', $requirement->id)
                    ->whereNull('client_instructions')
                    ->update(['client_instructions' => $requirement->client_instructions]);
            }

            $requirement->delete();
        }
    }

    private function uniqueSlug(?string $candidate, string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug((string) ($candidate !== null && $candidate !== '' ? $candidate : $name));
        $base = $base !== '' ? $base : 'bando';
        $slug = $base;
        $suffix = 2;

        while (
            // Fra tutti gli studi: lo slug è unico in tabella.
            GrantProgram::withoutTenancy()
                ->where('slug', $slug)
                ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
                ->exists()
        ) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    private function nullableFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $string = trim((string) $value);

        return $string === '' ? null : $string;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function nullableArray(mixed $value): ?array
    {
        if (is_array($value)) {
            return $value === [] ? null : $value;
        }

        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : null;
        }

        return null;
    }
}
