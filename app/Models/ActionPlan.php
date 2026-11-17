<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Un'azione del piano di miglioramento.
 *
 * `planned_days` e' la previsione contrattuale, le ore consuntivate arrivano
 * da `time_entries.action_plan_id`. Il confronto fra i due e' il numero che
 * dice se una commessa sta dentro il preventivo, e lo calcola
 * `PlanVarianceService` in modo deterministico: non e' un numero che si
 * chiede a un modello.
 *
 * @property int $id
 * @property int $project_id
 * @property string $title
 * @property numeric-string|null $planned_days
 * @property string $priority
 * @property string $status
 * @property int|null $progress_percentage
 * @property Carbon|null $due_date
 * @property Carbon|null $completed_date
 */
class ActionPlan extends Model
{
    use HasFactory;

    public const STATUS_PLANNED = 'planned';

    public const STATUS_IN_PROGRESS = 'in_progress';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'project_id',
        'parent_action_plan_id',
        'source_contract_upload_id',
        'title',
        'description',
        'expected_output',
        'planned_days',
        'contractual_scope',
        'contractual_quote_item',
        'is_generated_from_contract',
        'responsible',
        'role',
        'normative_ref_id',
        'priority',
        'status',
        'progress_percentage',
        'kpi_target',
        'kpi_actual',
        'due_date',
        'completed_date',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date',
            'completed_date' => 'date',
            'progress_percentage' => 'integer',
            'planned_days' => 'decimal:2',
            'is_generated_from_contract' => 'boolean',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function normativeReference(): BelongsTo
    {
        return $this->belongsTo(NormativeReference::class, 'normative_ref_id');
    }

    public function parentAction(): BelongsTo
    {
        return $this->belongsTo(ActionPlan::class, 'parent_action_plan_id');
    }

    public function childActions(): HasMany
    {
        return $this->hasMany(ActionPlan::class, 'parent_action_plan_id');
    }

    public function sourceContractUpload(): BelongsTo
    {
        return $this->belongsTo(ProjectContractUpload::class, 'source_contract_upload_id');
    }

    /** @return HasMany<TimeEntry, $this> */
    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    public function isCompleted(): bool
    {
        return $this->status === self::STATUS_COMPLETED;
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * In ritardo: la scadenza e' passata e l'azione non e' chiusa.
     *
     * Un'azione **annullata non e' in ritardo**: e' stata esclusa dal piano, e
     * contarla fra i ritardi gonfierebbe un numero su cui si prendono
     * decisioni.
     *
     * Senza `due_date` non si puo' dire niente: un'azione senza scadenza non
     * e' ne' in ritardo ne' in orario, ed e' un problema di pianificazione,
     * non di ritardo.
     */
    public function isLate(?Carbon $reference = null): bool
    {
        if ($this->due_date === null || $this->isCompleted() || $this->isCancelled()) {
            return false;
        }

        return $this->due_date->lt($reference ?? Carbon::today());
    }

    /**
     * Ore consuntivate su questa azione.
     *
     * Usa la relazione se gia' caricata: chiamato in un ciclo su venti azioni,
     * un `sum()` a database per ognuna e' venti query.
     */
    public function consumedHours(): float
    {
        if ($this->relationLoaded('timeEntries')) {
            return round((float) $this->timeEntries->sum('hours'), 2);
        }

        return round((float) $this->timeEntries()->sum('hours'), 2);
    }
}
