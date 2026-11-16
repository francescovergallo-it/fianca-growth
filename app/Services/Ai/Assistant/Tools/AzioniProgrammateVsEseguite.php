<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\Project;
use App\Models\User;
use App\Services\Monitoring\PlanVarianceService;
use Illuminate\Database\Eloquent\Collection;

/**
 * Programmato contro eseguito sulle azioni, per commessa o per azienda.
 *
 * Risponde a «quante azioni avevamo previsto e quante sono fatte», che è una
 * domanda diversa da «cosa è in ritardo»: qui interessa il rapporto fra piano
 * e realtà, là interessa l'elenco di cosa sbloccare.
 */
class AzioniProgrammateVsEseguite extends BaseTool
{
    public function __construct(private readonly PlanVarianceService $variance) {}

    public function name(): string
    {
        return 'azioni_programmate_vs_eseguite';
    }

    public function description(): string
    {
        return 'Confronto fra azioni programmate ed eseguite, con giornate previste e consuntivate. '
            .'Accetta project_id per una singola commessa oppure client_id per tutte le commesse '
            .'di un\'azienda. Il periodo filtra le ore consuntivate, non le azioni.';
    }

    public function parameters(): array
    {
        return [
            'project_id' => [
                'type' => 'integer',
                'description' => 'Id della commessa. Alternativo a client_id.',
            ],
            'client_id' => [
                'type' => 'integer',
                'description' => 'Id dell\'azienda: considera tutte le sue commesse. Alternativo a project_id.',
            ],
            'da' => [
                'type' => 'string',
                'description' => 'Data iniziale del periodo per le ore (AAAA-MM-GG).',
            ],
            'a' => [
                'type' => 'string',
                'description' => 'Data finale del periodo per le ore (AAAA-MM-GG).',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $from = $this->date($arguments, 'da');
        $to = $this->date($arguments, 'a');

        $projects = $this->resolveProjects($user, $arguments);

        $rows = [];
        $totali = [
            'planned' => 0,
            'completed' => 0,
            'late' => 0,
            'planned_days' => 0.0,
            'consumed_days' => 0.0,
        ];

        foreach ($projects as $project) {
            $azioni = $this->variance->actions($project);

            $totali['planned'] += $azioni['planned'];
            $totali['completed'] += $azioni['completed'];
            $totali['late'] += $azioni['late'];
            $totali['planned_days'] += $azioni['planned_days'];
            $totali['consumed_days'] += $azioni['consumed_days'];

            $rows[] = [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'client_id' => $project->client_id,
                'client_name' => $project->client->company_name ?? null,
                'planned' => $azioni['planned'],
                'completed' => $azioni['completed'],
                'late' => $azioni['late'],
                'completion_percent' => $azioni['completion_percent'],
                'planned_days' => $azioni['planned_days'],
                'consumed_days' => $azioni['consumed_days'],
                'days_variance' => $azioni['days_variance'],
                'unassigned_hours' => $azioni['unassigned_hours'],
                'hours_by_action' => $this->variance->hoursByAction($project, $from, $to),
                'link' => $this->link('projects.actions-board', $project->id),
            ];
        }

        $totali['planned_days'] = round($totali['planned_days'], 2);
        $totali['consumed_days'] = round($totali['consumed_days'], 2);
        $totali['days_variance'] = round($totali['consumed_days'] - $totali['planned_days'], 2);

        return [
            'tool' => $this->name(),
            'period' => ['from' => $from, 'to' => $to],
            'hours_per_day' => $this->variance->hoursPerDay(),
            'totals' => $totali,
            'projects' => $rows,
        ];
    }

    /**
     * Le commesse su cui lavorare.
     *
     * Senza né `project_id` né `client_id` prende tutte quelle visibili: è la
     * lettura giusta di «come stiamo andando?» senza altre indicazioni, e
     * restituire un errore costringerebbe l'utente a indovinare cosa serve
     * allo strumento.
     *
     * @param  array<string, mixed>  $arguments
     * @return Collection<int, Project>
     */
    private function resolveProjects(User $user, array $arguments)
    {
        if (filled($arguments['project_id'] ?? null)) {
            $project = $this->requireProject($user, $arguments['project_id']);

            return $project->newCollection([$project]);
        }

        return $this->visibleProjects($user)
            ->when(
                filled($arguments['client_id'] ?? null),
                fn ($q) => $q->where(
                    'client_id',
                    $this->requireClient($user, $arguments['client_id'])->id
                )
            )
            ->with(['client:id,company_name'])
            ->orderBy('name')
            ->limit(self::MAX_ROWS)
            ->get();
    }
}
