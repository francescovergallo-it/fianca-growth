<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un'ora di lavoro registrata su una commessa.
 *
 * `action_plan_id` e' **nullable e deve restarlo**: non tutte le ore cadono
 * sotto un'azione del piano. Una riunione di avvio o una telefonata non sono
 * un'azione, e costringere l'operatore a scegliere un'azione per registrarle
 * lo porterebbe a scegliere quella sbagliata, falsando proprio il consuntivo
 * che serve a verificare le previsioni.
 *
 * @property int $id
 * @property string $tenant_id
 * @property int $project_id
 * @property int|null $action_plan_id
 * @property string $phase
 * @property Carbon $activity_date
 * @property numeric-string $hours
 * @property string $description
 * @property string $activity_type
 * @property int|null $site_id
 * @property bool $is_billable
 */
class TimeEntry extends Model
{
    use BelongsToTenant, HasFactory;

    protected $fillable = [
        'tenant_id',
        'project_id',
        'action_plan_id',
        'phase',
        'activity_date',
        'hours',
        'description',
        'activity_type',
        'site_id',
        'is_billable',
    ];

    protected function casts(): array
    {
        return [
            'activity_date' => 'date',
            'hours' => 'decimal:2',
            'is_billable' => 'boolean',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<ClientSite, $this> */
    public function site(): BelongsTo
    {
        return $this->belongsTo(ClientSite::class, 'site_id');
    }

    /** @return BelongsTo<ActionPlan, $this> */
    public function actionPlan(): BelongsTo
    {
        return $this->belongsTo(ActionPlan::class);
    }

    /**
     * Ore imputate a un'azione del piano.
     *
     * @param  Builder<TimeEntry>  $query
     */
    #[Scope]
    protected function onAction(Builder $query, int $actionPlanId): void
    {
        $query->where('action_plan_id', $actionPlanId);
    }

    /**
     * Ore non imputate a nessuna azione.
     *
     * Non sono un errore: sono il lavoro che non sta nel piano. Saperle
     * distinguere serve a non concludere che un'azione sia costata poco
     * quando le sue ore sono finite altrove.
     *
     * @param  Builder<TimeEntry>  $query
     */
    #[Scope]
    protected function withoutAction(Builder $query): void
    {
        $query->whereNull('action_plan_id');
    }

    /**
     * @param  Builder<TimeEntry>  $query
     */
    #[Scope]
    protected function between(Builder $query, ?string $from, ?string $to): void
    {
        $query->when($from !== null, fn ($inner) => $inner->where('activity_date', '>=', $from))
            ->when($to !== null, fn ($inner) => $inner->where('activity_date', '<=', $to));
    }
}
