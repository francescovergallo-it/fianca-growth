<?php

namespace App\Services\Grants\Validation;

use App\Enums\AuditAction;
use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\UserRole;
use App\Enums\ValidationState;
use App\Models\GrantProgram;
use App\Models\GrantProgramValidation;
use App\Models\User;
use App\Services\Alerts\AlertEngine;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\GrantRuleReview;
use App\Services\Settings\SettingsManager;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantRuntime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * La validazione tecnica di un bando.
 *
 * È un atto di una persona con il permesso «Valida bandi», separato dallo
 * stato dello sportello e dalla conferma dei dati letti dai PDF.
 */
class GrantValidationService
{
    public const SETTING = 'studio.require_grant_validation';

    public function __construct(
        private readonly GrantProgramSnapshot $snapshots,
        private readonly GrantRuleReview $ruleReview,
        private readonly SettingsManager $settings,
        private readonly TenantContext $tenants,
        private readonly AlertEngine $alerts,
        private readonly AuditLogger $audit,
    ) {}

    // ------------------------------------------------------------------
    // Validare
    // ------------------------------------------------------------------

    /**
     * Quello che chi valida guarda prima di confermare.
     *
     * @return array{token: string, groups: array<int, array{label: string, rows: array<int, array{label: string, value: string}>}>, missing: array<int, string>}
     */
    public function summary(GrantProgram $program): array
    {
        $snapshot = $this->snapshots->of($program);
        $groups = [];

        foreach (GrantProgramSnapshot::GROUPS as $key => $label) {
            $groups[] = [
                'label' => $label,
                'rows' => array_values(array_map(
                    fn (array $row): array => ['label' => $row['label'], 'value' => (string) $row['value']],
                    array_filter($snapshot, fn (array $row): bool => $row['group'] === $key && $row['value'] !== null)
                )),
            ];
        }

        return ['token' => $this->token($snapshot), 'groups' => $groups, 'missing' => $this->missing($program)];
    }

    /**
     * @throws ValidationException se il bando è cambiato dopo che si è aperto il riepilogo
     */
    public function validate(GrantProgram $program, User $actor, string $token, ?string $note = null): void
    {
        DB::transaction(function () use ($program, $actor, $token, $note): void {
            GrantProgram::query()->whereKey($program->id)->lockForUpdate()->first();
            $snapshot = $this->snapshots->of($program);

            if (! hash_equals($this->token($snapshot), $token)) {
                throw ValidationException::withMessages([
                    'token' => 'Nel frattempo il bando è cambiato. Rileggi il riepilogo aggiornato e conferma di nuovo.',
                ]);
            }

            $stamp = [
                'validation_state' => ValidationState::Validata->value,
                'validated_by' => $actor->id,
                'validated_at' => Carbon::now(),
            ];

            $program->forceFill($stamp)->save();
            $program->expenseCategories()->update($stamp);
            $program->aidIntensities()->update($stamp);
            $program->rules()->update($stamp);

            $this->record($program, GrantProgramValidation::VALIDATED, $actor, ['note' => blank($note) ? null : trim((string) $note), 'snapshot' => $snapshot]);
            $this->alerts->syncProgramsToValidate($program->tenant_id);

            $this->audit->log(
                action: AuditAction::GrantProgramValidated,
                subject: $program,
                meta: ['name' => $program->name],
                actor: $actor,
            );
        });
    }

    // ------------------------------------------------------------------
    // Quando un bando validato cambia
    // ------------------------------------------------------------------

    /**
     * Fotografa il bando prima di una modifica. Null se non era mai stato validato.
     *
     * @return array{snapshot: array<string, array{group: string, label: string, value: string|null}>, closed: bool}|null
     */
    public function before(GrantProgram $program): ?array
    {
        if ($program->validation_state === ValidationState::DaValidare) {
            return null;
        }

        return [
            'snapshot' => $this->snapshots->of($program),
            'closed' => $program->effectiveStatus() === GrantProgramStatus::Closed,
        ];
    }

    /**
     * Se è cambiato un dato rilevante, o il bando chiuso si è riaperto, la
     * validazione non vale più.
     *
     * @param  array{snapshot: array<string, array{group: string, label: string, value: string|null}>, closed: bool}|null  $before
     */
    public function after(GrantProgram $program, ?array $before, User $actor): void
    {
        if ($before === null) {
            return;
        }

        $changes = $this->snapshots->diff($before['snapshot'], $this->snapshots->of($program));
        $status = ($program->fresh() ?? $program)->effectiveStatus();

        if ($before['closed'] && $status !== GrantProgramStatus::Closed) {
            $changes[] = ['key' => 'reopened', 'label' => 'Sportello', 'before' => GrantProgramStatus::Closed->label(), 'after' => $status->label()];
        }

        if ($changes === []) {
            return;
        }

        $program->forceFill([
            'validation_state' => ValidationState::DaRivalidare,
            'validated_by' => null,
            'validated_at' => null,
        ])->save();

        $this->record($program, GrantProgramValidation::CHANGED, $actor, ['changes' => $changes]);
    }

    /**
     * Che cosa è cambiato dall'ultima validazione: il primo valore e l'ultimo.
     *
     * @return array<int, array{key: string, label: string, before: string|null, after: string|null}>
     */
    public function changesSinceValidation(GrantProgram $program): array
    {
        $last = $program->validations()->where('event', GrantProgramValidation::VALIDATED)->max('id') ?? 0;
        $changes = [];

        foreach ($program->validations()->where('event', GrantProgramValidation::CHANGED)->where('id', '>', $last)->reorder('id')->get() as $step) {
            foreach ($step->changes ?? [] as $change) {
                $changes[$change['key']] = ['before' => array_key_exists($change['key'], $changes) ? $changes[$change['key']]['before'] : $change['before']] + $change;
            }
        }

        return array_values(array_filter($changes, fn (array $change): bool => $change['before'] !== $change['after']));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function history(GrantProgram $program): array
    {
        return $program->validations()->get()->map(fn (GrantProgramValidation $step): array => [
            'id' => $step->id,
            'validated' => $step->event === GrantProgramValidation::VALIDATED,
            'user_name' => $step->user_name,
            'at' => $step->created_at?->toIso8601String(),
            'note' => $step->note,
            'changes' => $step->changes ?? [],
            'snapshot' => array_values(array_filter($step->snapshot ?? [], fn (array $row): bool => $row['value'] !== null)),
        ])->all();
    }

    // ------------------------------------------------------------------
    // Obbligo di validare prima di associare clienti
    // ------------------------------------------------------------------

    /** L'impostazione vale per lo studio del bando, non per chi sta guardando. */
    public function isRequired(string $tenantId): bool
    {
        $read = fn (): bool => (bool) $this->settings->get(self::SETTING, false);

        return $this->tenants->tenantId() === $tenantId
            ? $read()
            : app(TenantRuntime::class)->forTenant($tenantId, $read);
    }

    public function blocks(GrantProgram $program): bool
    {
        return ! ($program->validation_state?->isValidated() ?? false) && $this->isRequired($program->tenant_id);
    }

    /**
     * @throws ValidationException
     */
    public function assertUsable(GrantProgram $program): void
    {
        if ($this->blocks($program)) {
            throw ValidationException::withMessages([
                'grant_program_id' => "Il bando «{$program->name}» è «{$program->validation_state->programLabel()}»: prima di associare un cliente va validato da chi ha il permesso «Valida bandi».",
            ]);
        }
    }

    // ------------------------------------------------------------------
    // Chi può validare
    // ------------------------------------------------------------------

    public function hasValidators(string $tenantId, ?User $except = null): bool
    {
        return User::withoutTenancy()
            ->where('tenant_id', $tenantId)
            ->where('can_validate_grants', true)
            ->whereIn('role', UserRole::group('write'))
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->exists();
    }

    /**
     * Con la validazione obbligatoria l'ultimo che può validare non si toglie:
     * nessuno potrebbe più sbloccare le nuove pratiche.
     *
     * @throws ValidationException
     */
    public function assertNotLastValidator(User $user, string $field): void
    {
        if ($user->canValidateGrants() && $this->isRequired($user->tenant_id) && ! $this->hasValidators($user->tenant_id, $user)) {
            throw ValidationException::withMessages([
                $field => "{$user->name} è l'unica persona con il permesso «Valida bandi», e la validazione è obbligatoria. Prima dai il permesso a un altro utente, oppure spegni l'obbligo in Configurazioni.",
            ]);
        }
    }

    // ------------------------------------------------------------------

    /**
     * I dati che mancano: avvisano, non bloccano.
     *
     * @return array<int, string>
     */
    private function missing(GrantProgram $program): array
    {
        $program->loadMissing(['expenseCategories', 'aidIntensities.expenseCategory', 'rules', 'documentRequirements']);

        return array_values(array_unique(array_filter([
            $program->deadlineMissing() ? 'Scadenza: '.mb_strtolower($program->deadlineText()).'.' : null,
            $program->sources_conflict ? 'Le fonti ufficiali non concordano su stato o scadenza.' : null,
            $program->effectiveStatus() === GrantProgramStatus::ToVerify ? 'Non si sa se lo sportello accetta domande.' : null,
            blank($program->beneficiaries) && blank($program->eligible_company_sizes) ? 'I beneficiari non sono indicati.' : null,
            blank($program->territory) ? 'Il territorio non è indicato.' : null,
            $program->isPhaseConfigured(GrantPhase::Application) ? null : 'I documenti della fase «Domanda» non sono indicati.',
            $program->expenseCategories->where('is_active', true)->isEmpty() ? 'Non ci sono capitoli di spesa.' : null,
            $program->aidIntensities->isEmpty() ? 'Le percentuali di contributo non sono indicate.' : null,
            ...$this->ruleReview->issues($program),
        ])));
    }

    /** @param  array<string, array{group: string, label: string, value: string|null}>  $snapshot */
    private function token(array $snapshot): string
    {
        return hash('sha256', (string) json_encode($snapshot));
    }

    /** @param  array<string, mixed>  $attributes */
    private function record(GrantProgram $program, string $event, User $actor, array $attributes): void
    {
        GrantProgramValidation::query()->create([
            'tenant_id' => $program->tenant_id,
            'grant_program_id' => $program->id,
            'event' => $event,
            'user_id' => $actor->id,
            'user_name' => $actor->name,
        ] + $attributes);
    }
}
