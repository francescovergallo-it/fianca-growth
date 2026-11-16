<?php

namespace App\Services\Projects;

use App\Models\ActionPlan;
use App\Models\Project;
use App\Models\TimeEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Registrazione delle ore su una commessa.
 *
 * Unico punto di scrittura, come per il resto della baseline. Qui serve per
 * una ragione concreta: l'**azione** a cui le ore sono imputate deve
 * appartenere alla commessa su cui si registra, e quel controllo non può
 * stare in un controller fra gli altri — sarebbe la riga che qualcuno
 * dimentica aggiungendo un import massivo o un secondo form.
 *
 * Le ore sono un dato contabile: si correggono e si eliminano, ma ogni
 * operazione passa da qui.
 */
class TimeEntryService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function create(Project $project, array $data, User $actor): TimeEntry
    {
        $actionPlanId = $this->resolveActionPlan($project, $data['action_plan_id'] ?? null);

        return DB::transaction(fn (): TimeEntry => TimeEntry::query()->create([
            'tenant_id' => $project->tenant_id ?? 'default',
            'project_id' => $project->id,
            'action_plan_id' => $actionPlanId,
            'phase' => $data['phase'],
            'activity_date' => $data['activity_date'],
            'hours' => $data['hours'],
            'description' => $data['description'],
            'activity_type' => $data['activity_type'] ?? 'other',
            'site_id' => $data['site_id'] ?? null,
            'is_billable' => (bool) ($data['is_billable'] ?? true),
        ]));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(TimeEntry $entry, array $data, User $actor): TimeEntry
    {
        $project = $entry->project;

        if ($project === null) {
            throw new RuntimeException('La registrazione non è collegata a una commessa.');
        }

        $payload = [
            'phase' => $data['phase'] ?? $entry->phase,
            'activity_date' => $data['activity_date'] ?? $entry->activity_date,
            'hours' => $data['hours'] ?? $entry->hours,
            'description' => $data['description'] ?? $entry->description,
            'activity_type' => $data['activity_type'] ?? $entry->activity_type,
            'site_id' => $data['site_id'] ?? $entry->site_id,
            'is_billable' => array_key_exists('is_billable', $data)
                ? (bool) $data['is_billable']
                : $entry->is_billable,
        ];

        /*
         * L'azione si aggiorna solo se il campo è stato inviato.
         *
         * Distinguere «campo assente» da «campo a null» conta: il secondo è
         * la richiesta esplicita di scollegare le ore dall'azione, il primo è
         * un form che non le riguarda e non deve azzerarle.
         */
        if (array_key_exists('action_plan_id', $data)) {
            $payload['action_plan_id'] = $this->resolveActionPlan($project, $data['action_plan_id']);
        }

        $entry->update($payload);

        return $entry->refresh();
    }

    public function delete(TimeEntry $entry, User $actor): void
    {
        $entry->delete();
    }

    /**
     * Verifica che l'azione appartenga alla commessa.
     *
     * Il controllo è qui e non nella validazione del form perché
     * `exists:action_plans,id` direbbe soltanto che quell'id esiste — e un id
     * che esiste su un'altra commessa, magari di un altro cliente, passerebbe.
     */
    private function resolveActionPlan(Project $project, mixed $actionPlanId): ?int
    {
        if (blank($actionPlanId)) {
            return null;
        }

        $id = ActionPlan::query()
            ->where('project_id', $project->id)
            ->whereKey((int) $actionPlanId)
            ->value('id');

        if ($id === null) {
            throw new RuntimeException(
                'L\'azione indicata non appartiene a questa commessa.'
            );
        }

        return (int) $id;
    }
}
