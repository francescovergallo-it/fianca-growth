<?php

namespace App\Services\Grants\Sources;

use App\Enums\AuditAction;
use App\Enums\GrantDeadlineType;
use App\Enums\GrantProgramStatus;
use App\Models\GrantAidIntensity;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantExpenseCategory;
use App\Models\GrantProgram;
use App\Models\GrantProgramSource;
use App\Models\GrantRule;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\GrantCatalogueService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Le fonti di un bando: controllarle, seguirle o no, aprire una nuova edizione.
 */
class GrantSourceService
{
    /** Restano dell'edizione di prima: identità, tempi, fonte, file e cartelle. */
    private const NOT_COPIED = [
        'tenant_id', 'slug', 'code', 'edition', 'radar_item_id', 'status', 'status_locked',
        'window_opens_at', 'window_closes_at', 'window_closes_time', 'deadline_type', 'window_source', 'window_note',
        'validation_state', 'validated_by', 'validated_at', 'google_drive_folder_id',
        'awarded_practice_drive_file_id', 'closed_practice_drive_file_id',
        'supplier_release_file_path', 'supplier_release_file_name', 'is_active', 'created_by', 'updated_by',
        // Letti su un altro documento, e stimati su un'altra dotazione.
        'cumulation_source', 'expected_aid_amount',
    ];

    public function __construct(
        private readonly GrantSourceChecker $checker,
        private readonly GrantSourceReview $review,
        private readonly GrantCatalogueService $catalogue,
        private readonly AlertEngine $alerts,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{checked: int, failed: int} */
    public function checkProgram(GrantProgram $program): array
    {
        $result = ['checked' => 0, 'failed' => 0];

        foreach ($program->sources()->where('is_active', true)->where('is_manual', false)->get() as $source) {
            $this->checker->check($source) ? $result['checked']++ : $result['failed']++;
        }

        $this->alerts->syncProgramSources($program);

        return $result;
    }

    /**
     * I bandi da ricontrollare oggi: vivi ogni giorno, chiusi di recente più di rado.
     *
     * @return array<int, GrantProgram>
     */
    public function due(int $days, int $closedDays, int $closedWithinDays): array
    {
        $due = [];

        foreach (GrantProgram::query()->whereHas('sources', fn ($q) => $q->where('is_active', true)->where('is_manual', false))
            ->withMin(['sources as oldest_check' => fn ($q) => $q->where('is_active', true)->where('is_manual', false)], 'last_checked_at')
            ->withCount(['sources as never_checked' => fn ($q) => $q->where('is_active', true)->where('is_manual', false)->whereNull('last_checked_at')])
            ->orderBy('id')->cursor() as $program) {
            $closed = $program->effectiveStatus() === GrantProgramStatus::Closed;
            $every = $closed ? $closedDays : $days;

            // Spento da una persona dopo averlo guardato: non è più a catalogo.
            if ($every < 1 || (! $program->is_active && $program->validation_state->isValidated())
                || ($closed && $this->closedSince($program)->lt(Carbon::now()->subDays($closedWithinDays)))) {
                continue;
            }

            $oldest = $program->getAttribute('oldest_check');

            // Qualche ora di margine: il giro di ieri può essere finito più tardi.
            if ((int) $program->getAttribute('never_checked') > 0
                || $oldest === null || Carbon::parse((string) $oldest)->lte(Carbon::now()->subDays($every)->addHours(6))) {
                $due[] = $program;
            }
        }

        return $due;
    }

    /** Una persona ha guardato la fonte e scrive che cosa dice. */
    public function readByHand(GrantProgramSource $source, User $actor, ?string $status, ?string $deadline, ?string $note): void
    {
        $before = $this->checker->values($source);
        $new = GrantProgramStatus::tryFrom((string) $status);
        $stopped = [GrantProgramStatus::Closed, GrantProgramStatus::Suspended];

        $source->forceFill([
            'reopened_hint' => $new === GrantProgramStatus::Open
                && ($source->reopened_hint || in_array($source->read_status, $stopped, true) || $source->last_success_at === null),
            'read_notice' => null,
            'read_status' => $new,
            'read_deadline' => $deadline,
            'read_exhaustion' => false,
            'read_excerpt' => blank($note) ? null : trim((string) $note),
            'read_by' => $actor->id,
            'last_checked_at' => Carbon::now(),
            'last_success_at' => Carbon::now(),
            'last_error' => null,
            'failures' => 0,
        ])->save();

        $this->checker->remember($source, $before, $actor->id);
        $this->syncAlerts($source);
    }

    /**
     * Porta sul bando quello che dice la fonte. Le pratiche non si toccano.
     *
     * @param  array<int, string>|null  $only  'status', 'deadline': solo questi, null per tutto
     *
     * @throws ValidationException se la fonte o il bando sono cambiati nel frattempo
     */
    public function follow(GrantProgramSource $source, User $actor, string $token, ?array $only = null): void
    {
        DB::transaction(function () use ($source, $actor, $token, $only): void {
            $program = GrantProgram::query()->whereKey($source->grant_program_id)->lockForUpdate()->firstOrFail();
            $this->assertSameReading($source, $token);
            $proposal = $this->review->proposal($program, $source);

            if ($proposal === null) {
                throw ValidationException::withMessages(['source' => 'Il bando riporta già quello che dice questa fonte.']);
            }

            $attributes = array_filter(
                $proposal['attributes'],
                fn (string $key): bool => $only === null || in_array($key === 'status' ? 'status' : 'deadline', $only, true),
                ARRAY_FILTER_USE_KEY
            );

            if ($attributes === []) {
                throw ValidationException::withMessages(['source' => 'Scegli almeno un dato da riportare sul bando.']);
            }

            $this->catalogue->update($program, $attributes + [
                'window_source' => $source->url,
                'window_note' => sprintf('Confermato da %s, letto il %s.', $source->name, $source->last_success_at?->timezone('Europe/Rome')->format('d/m/Y') ?? '—'),
            ], $actor);

            // Chi conferma ha visto anche le altre: la scelta è fatta, finché non dicono qualcosa di nuovo.
            foreach ($program->sources()->whereKeyNot($source->id)->get() as $other) {
                if ($this->review->proposal($program, $other) !== null || $this->review->conflict(collect([$source, $other])) !== null) {
                    $other->forceFill(['dismissed_token' => $other->readingToken()])->save();
                }
            }

            $source->reopened_hint = false;

            // Il dato lasciato fuori è stato visto: non si ripropone.
            if (count($attributes) < count($proposal['attributes'])) {
                $source->dismissed_token = $source->readingToken();
            }

            $source->save();
            $this->alerts->syncProgramSources($program->refresh());
        });
    }

    /** Il bando resta com'è: questa lettura non si ripropone. */
    public function keep(GrantProgramSource $source, string $token): void
    {
        $this->assertSameReading($source, $token);
        $source->forceFill(['dismissed_token' => $source->readingToken()])->save();
        $this->syncAlerts($source);
    }

    /** Le novità della pagina sono state guardate. */
    public function acknowledgeChanges(GrantProgramSource $source): void
    {
        $source->forceFill(['baseline_text' => $source->page_text, 'text_changes' => null])->save();
        $this->syncAlerts($source);
    }

    /**
     * Una nuova edizione dello stesso bando, da validare e spenta.
     *
     * Quella di prima, con le sue pratiche, resta com'è: smette solo di essere
     * ricontrollata, perché ora la pagina parla della nuova.
     */
    public function newEdition(GrantProgram $program, User $actor, string $edition): GrantProgram
    {
        $edition = trim($edition);

        if (mb_strtolower($edition) === mb_strtolower(trim((string) $program->edition))) {
            throw ValidationException::withMessages(['edition' => 'Scrivi un\'edizione diversa da quella di questo bando.']);
        }

        if (GrantProgram::query()->where('previous_edition_id', $program->id)->where('edition', $edition)->exists()) {
            throw ValidationException::withMessages(['edition' => 'Questa edizione esiste già.']);
        }

        return DB::transaction(function () use ($program, $actor, $edition): GrantProgram {
            $new = $this->catalogue->create($this->copy($program) + $this->newWindow($program) + [
                'edition' => $edition,
                'is_active' => false,
            ], $actor, true);

            $new->forceFill(['previous_edition_id' => $program->id])->save();

            foreach ($program->sources()->get() as $source) {
                $copy = $new->sources()->where('url', $source->url)->first() ?? new GrantProgramSource([
                    'tenant_id' => $new->tenant_id, 'grant_program_id' => $new->id, 'url' => $source->url,
                ]);

                // La lettura vale ora per la nuova; le novità sono il suo punto di partenza.
                $copy->forceFill($source->only([
                    'role', 'name', 'is_manual', 'is_active', 'read_notice', 'read_status', 'read_deadline', 'read_exhaustion',
                    'read_excerpt', 'read_by', 'last_checked_at', 'last_success_at', 'last_error', 'failures', 'etag', 'last_modified', 'page_text',
                ]) + ['baseline_text' => $source->page_text])->save();

                $source->forceFill(['is_active' => false, 'text_changes' => null])->save();
            }

            $this->alerts->syncProgramSources($program->refresh());
            $this->alerts->syncProgramSources($new->refresh());

            $this->audit->log(
                action: AuditAction::GrantProgramEditionCreated,
                subject: $new,
                meta: ['name' => $new->name, 'edition' => $edition, 'previous_id' => $program->id],
                actor: $actor,
            );

            return $new;
        });
    }

    public function syncAlerts(GrantProgramSource $source): void
    {
        $program = $source->program()->first();

        if ($program !== null) {
            $this->alerts->syncProgramSources($program);
        }
    }

    private function assertSameReading(GrantProgramSource $source, string $token): void
    {
        if (! hash_equals($source->readingToken(), $token)) {
            throw ValidationException::withMessages(['source' => 'Nel frattempo la fonte è stata riletta e dice altro. Guarda i dati aggiornati e scegli di nuovo.']);
        }
    }

    private function closedSince(GrantProgram $program): Carbon
    {
        if ($program->hasPassedDeadline() && $program->window_closes_at !== null) {
            return Carbon::parse($program->window_closes_at);
        }

        // Chiuso a mano: dal giorno in cui qualcuno l'ha scritto.
        $change = $program->windowChanges()->where('field', 'status')->first();

        return Carbon::parse($change->created_at ?? $program->updated_at ?? Carbon::now());
    }

    /**
     * Stato e scadenza letti sulle fonti, se si sanno. Quelli di prima non valgono.
     *
     * @return array<string, mixed>
     */
    private function newWindow(GrantProgram $program): array
    {
        $read = ['status' => GrantProgramStatus::ToVerify->value, 'deadline_type' => GrantDeadlineType::Unknown->value];

        foreach ($this->review->sources($program) as $source) {
            $proposal = $this->review->proposal($program, $source);

            if ($proposal !== null) {
                return $proposal['attributes'] + ['window_source' => $source->url] + $read;
            }
        }

        return $read;
    }

    /** @return array<string, mixed> */
    private function copy(GrantProgram $program): array
    {
        $program->loadMissing(['expenseCategories', 'aidIntensities.expenseCategory', 'rules', 'documentRequirements']);

        $data = [];

        foreach (array_diff($program->getFillable(), self::NOT_COPIED) as $key) {
            $data[$key] = $program->getAttribute($key);
        }

        return $data + [
            'expense_categories' => $program->expenseCategories->map(fn (GrantExpenseCategory $row): array => $row->only([
                'code', 'name', 'description', 'min_share_percent', 'max_share_percent', 'min_amount', 'max_amount',
                'counts_toward_threshold', 'threshold_group', 'sort_order', 'is_active',
            ]))->all(),
            'aid_intensities' => $program->aidIntensities->map(fn (GrantAidIntensity $row): array => [
                'category_code' => $row->expenseCategory?->code,
                'company_size' => $row->company_size?->value,
            ] + $row->only(['percentage', 'max_amount', 'notes']))->all(),
            'rules' => $program->rules->map(fn (GrantRule $row): array => [
                'type' => $row->type->value,
                'severity' => $row->severity->value,
            ] + $row->only(['scope', 'params', 'message', 'source', 'note', 'is_active', 'sort_order']))->all(),
            'document_requirements' => $program->documentRequirements->where('is_active', true)->map(fn (GrantDocumentRequirement $row): array => [
                'phase' => $row->phase->current()->value,
            ] + $row->only([
                'document_type_id', 'is_mandatory', 'client_instructions', 'internal_notes', 'needs_review',
                'min_investment_amount', 'max_age_days', 'template_path', 'template_url', 'sort_order', 'is_active',
            ]))->values()->all(),
        ];
    }
}
