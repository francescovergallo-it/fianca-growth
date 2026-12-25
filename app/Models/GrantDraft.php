<?php

namespace App\Models;

use App\Enums\GrantDraftKind;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * La bozza di un documento di progetto, divisa in sezioni.
 *
 * Senza azienda la vede tutto lo studio; con un'azienda, solo chi vede
 * quell'azienda.
 *
 * @phpstan-type Section array{id: string, heading: string, guide: string, body: string, by: string|null, citations: array<int, array<string, mixed>>}
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $grant_program_id
 * @property int|null $client_id
 * @property int|null $grant_application_id
 * @property int|null $project_id
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property GrantDraftKind $kind
 * @property string $title
 * @property string|null $instructions
 * @property array<int, int>|null $document_ids
 * @property list<Section> $sections
 * @property int $revision
 * @property string|null $ai_task
 * @property Carbon|null $ai_touched_at
 * @property string|null $ai_error
 * @property array<int, string>|null $skipped
 * @property float $cost
 * @property Carbon|null $updated_at
 * @property-read GrantProgram|null $program
 * @property-read Client|null $client
 * @property-read GrantApplication|null $application
 * @property-read Project|null $project
 * @property-read User|null $creator
 * @property-read User|null $editor
 */
class GrantDraft extends Model
{
    use BelongsToTenant;

    public const TASK_OUTLINE = 'indice';

    public const TASK_WRITE = 'sezioni';

    /** Senza un passo avanti da tanto, il lavoro è perso e la bozza si sblocca. */
    public const STALE_MINUTES = 10;

    protected $fillable = [
        'tenant_id', 'grant_program_id', 'client_id', 'grant_application_id', 'project_id', 'created_by', 'updated_by', 'kind', 'title',
        'instructions', 'document_ids', 'sections', 'revision', 'ai_task', 'ai_touched_at', 'ai_error', 'skipped', 'cost',
    ];

    /**
     * I default delle colonne, visibili anche subito dopo la creazione.
     *
     * @var array<string, mixed>
     */
    protected $attributes = ['revision' => 1, 'cost' => 0];

    protected function casts(): array
    {
        return [
            'kind' => GrantDraftKind::class,
            'document_ids' => 'array',
            'sections' => 'array',
            'revision' => 'integer',
            'ai_touched_at' => 'datetime',
            'skipped' => 'array',
            'cost' => 'float',
        ];
    }

    /** @return BelongsTo<GrantProgram, $this> */
    public function program(): BelongsTo
    {
        return $this->belongsTo(GrantProgram::class, 'grant_program_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<GrantApplication, $this> */
    public function application(): BelongsTo
    {
        return $this->belongsTo(GrantApplication::class, 'grant_application_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /** @return HasMany<GrantDraftVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(GrantDraftVersion::class)->orderByDesc('number');
    }

    public function isWorking(): bool
    {
        return $this->ai_task !== null && $this->ai_touched_at?->greaterThan(Carbon::now()->subMinutes(self::STALE_MINUTES)) === true;
    }

    /** Quanti punti restano da completare o da verificare a mano. */
    public function openPoints(): int
    {
        return substr_count(implode("\n", array_column($this->sections, 'body')), '[DA ');
    }

    /** @param  Builder<GrantDraft>  $query */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if (! $user->isStaff()) {
            $query->whereRaw('1 = 0');

            return;
        }

        $visible = $user->visibleClientIds();

        // null = nessun limite (admin).
        if ($visible !== null) {
            $query->where(fn (Builder $inner) => $inner->whereNull('client_id')->orWhereIn('client_id', $visible));
        }
    }
}
