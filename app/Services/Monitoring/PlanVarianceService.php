<?php

namespace App\Services\Monitoring;

use App\Models\ActionPlan;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\Intervention;
use App\Models\Project;
use App\Models\ProjectPhase;
use App\Models\TimeEntry;
use App\Models\User;
use App\Services\Grants\CompassService;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Previsto contro effettivo, calcolato in modo deterministico.
 *
 * Questo servizio esiste perché **l'AI non deve fare i conti**. Un modello che
 * somma giornate e calcola percentuali sbaglia in modo plausibile: produce
 * numeri che sembrano giusti e nessuno li ricontrolla. Qui i numeri si
 * calcolano in PHP, con test su dati noti, e all'assistente arrivano già
 * fatti: il suo compito è **spiegarli**, non ottenerli.
 *
 * Quattro dimensioni, tutte confrontate fra ciò che era previsto e ciò che è
 * accaduto:
 *
 * - **azioni** (`action_plans`): pianificate, completate, in ritardo,
 *   avanzamento, giornate previste contro ore consuntivate;
 * - **fasi** del Metodo 4A: stato e date;
 * - **interventi**: priorità contro stato;
 * - **pratiche**: scadenze, tempo nello stato, spesa contro piano.
 *
 * La conversione ore → giornate passa da `fianca.monitoring.hours_per_day`:
 * è un parametro dell'organizzazione, non una costante. Scriverlo nel codice
 * avrebbe reso il confronto con `planned_days` sbagliato per chiunque lavori
 * con una giornata diversa da quella che avremmo scelto noi.
 */
class PlanVarianceService
{
    public function __construct(private readonly CompassService $compass) {}

    /**
     * Giorni interi fra due istanti, confrontando le sole date.
     *
     * Serve perche' `diffInDays()` restituisce un **float**, e su una colonna
     * `datetime` restituisce giorni frazionari: una fase iniziata venti
     * giorni fa alle 16:40 dava «19,3065625 giorni», che in pagina e'
     * illeggibile e in una risposta dell'assistente e' peggio.
     *
     * Azzerando l'ora su entrambi i capi il risultato e' il numero di giorni
     * di calendario, che e' quello che intende chi legge «in ritardo di 10
     * giorni».
     *
     * Segno: positivo quando `$to` e' dopo `$from`.
     */
    private function wholeDays(CarbonInterface $from, CarbonInterface $to): int
    {
        return (int) $from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay(), false);
    }

    /**
     * Ore equivalenti a una giornata di lavoro.
     */
    public function hoursPerDay(): float
    {
        $hours = (float) config('fianca.monitoring.hours_per_day', 8);

        // Una giornata di zero ore renderebbe ogni divisione infinita: si
        // torna al default invece di propagare un valore impossibile.
        return $hours > 0 ? $hours : 8.0;
    }

    /**
     * Scostamenti di una commessa.
     *
     * @return array<string, mixed>
     */
    public function forProject(Project $project): array
    {
        return [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'client_id' => $project->client_id,
                'client_name' => $project->client->company_name ?? null,
                'current_phase' => $project->current_phase,
                'status' => $project->status,
            ],
            'actions' => $this->actions($project),
            'phases' => $this->phases($project),
            'interventions' => $this->interventions($project),
        ];
    }

    /**
     * Azioni: previsto contro effettivo.
     *
     * @return array<string, mixed>
     */
    public function actions(Project $project): array
    {
        $actions = $project->actionPlans()->with('timeEntries:id,action_plan_id,hours')->get();

        $today = Carbon::today();

        $pianificate = $actions->reject(fn (ActionPlan $a): bool => $a->isCancelled());
        $completate = $pianificate->filter(fn (ActionPlan $a): bool => $a->isCompleted());
        $inRitardo = $pianificate->filter(fn (ActionPlan $a): bool => $a->isLate($today));
        $senzaScadenza = $pianificate->filter(fn (ActionPlan $a): bool => $a->due_date === null);

        $giorniPrevisti = round((float) $pianificate->sum(
            fn (ActionPlan $a): float => (float) ($a->planned_days ?? 0)
        ), 2);

        $oreConsuntivate = round((float) $pianificate->sum(
            fn (ActionPlan $a): float => $a->consumedHours()
        ), 2);

        $giorniConsuntivati = round($oreConsuntivate / $this->hoursPerDay(), 2);

        /*
         * Ore della commessa NON imputate a un'azione.
         *
         * Si contano e si dichiarano. Senza questo numero, un'azione che
         * sembra costata poco potrebbe aver consumato giornate finite altrove,
         * e il confronto previsto/effettivo direbbe il contrario della verità.
         */
        $oreSenzaAzione = round((float) $project->timeEntries()
            ->whereNull('action_plan_id')
            ->sum('hours'), 2);

        return [
            'planned' => $pianificate->count(),
            'completed' => $completate->count(),
            'late' => $inRitardo->count(),
            'cancelled' => $actions->count() - $pianificate->count(),
            'without_due_date' => $senzaScadenza->count(),

            // Avanzamento come quota di azioni chiuse, non come media delle
            // percentuali dichiarate: la media di `progress_percentage` si
            // sposta quando qualcuno aggiorna una stima, e non corrisponde a
            // niente di verificabile.
            'completion_percent' => $pianificate->count() === 0
                ? null
                : (int) round($completate->count() / $pianificate->count() * 100),

            // La media delle percentuali dichiarate c'è comunque, dichiarata
            // per quello che è: una stima degli operatori.
            'declared_progress_percent' => $pianificate->count() === 0
                ? null
                : (int) round((float) $pianificate->avg(
                    fn (ActionPlan $a): float => (float) ($a->progress_percentage ?? 0)
                )),

            'planned_days' => $giorniPrevisti,
            'consumed_hours' => $oreConsuntivate,
            'consumed_days' => $giorniConsuntivati,
            'hours_per_day' => $this->hoursPerDay(),

            // Scostamento in giornate: positivo = si è consumato più del
            // previsto.
            'days_variance' => round($giorniConsuntivati - $giorniPrevisti, 2),
            'days_variance_percent' => $giorniPrevisti > 0
                ? (int) round(($giorniConsuntivati - $giorniPrevisti) / $giorniPrevisti * 100)
                : null,

            'unassigned_hours' => $oreSenzaAzione,

            'late_rows' => $inRitardo
                ->sortBy('due_date')
                ->map(fn (ActionPlan $a): array => [
                    'id' => $a->id,
                    'title' => $a->title,
                    'responsible' => $a->responsible,
                    'priority' => $a->priority,
                    'due_date' => $a->due_date?->toDateString(),
                    'days_late' => $a->due_date === null ? null : $this->wholeDays($a->due_date, $today),
                    'progress_percentage' => $a->progress_percentage,
                ])
                ->values()
                ->all(),

            // Le azioni fuori preventivo, una per una: il totale dice che
            // c'è un problema, questo elenco dice dove.
            'over_budget_rows' => $pianificate
                ->filter(function (ActionPlan $a): bool {
                    $previste = (float) ($a->planned_days ?? 0);

                    return $previste > 0
                        && ($a->consumedHours() / $this->hoursPerDay()) > $previste;
                })
                ->map(fn (ActionPlan $a): array => [
                    'id' => $a->id,
                    'title' => $a->title,
                    'planned_days' => (float) $a->planned_days,
                    'consumed_days' => round($a->consumedHours() / $this->hoursPerDay(), 2),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Fasi del Metodo 4A: stato e date.
     *
     * @return array<int, array<string, mixed>>
     */
    public function phases(Project $project): array
    {
        return $project->phases()
            ->orderBy('id')
            ->get()
            ->map(fn (ProjectPhase $phase): array => [
                'phase' => $phase->phase,
                'status' => $phase->status,
                'started_at' => $phase->started_at?->toDateString(),
                'completed_at' => $phase->completed_at?->toDateString(),

                // Giorni trascorsi da quando la fase è iniziata, se non è
                // chiusa: è il numero che dice se una fase è ferma.
                'days_open' => $phase->started_at !== null && $phase->completed_at === null
                    ? $this->wholeDays($phase->started_at, Carbon::today())
                    : null,

                'days_to_complete' => $phase->started_at !== null && $phase->completed_at !== null
                    ? $this->wholeDays($phase->started_at, $phase->completed_at)
                    : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Interventi: priorità contro stato.
     *
     * La domanda a cui risponde: **ci sono interventi critici ancora da
     * fare?** Un intervento critico aperto da tre mesi è la cosa che un
     * cliente ricorda.
     *
     * @return array<string, mixed>
     */
    public function interventions(Project $project): array
    {
        $interventions = $project->interventions()->get();

        $aperti = $interventions->filter(
            fn (Intervention $i): bool => ! in_array($i->status, ['completed', 'cancelled'], true)
        );

        /*
         * I livelli arrivano da `Intervention::PRIORITY_LABELS`, non da un
         * elenco scritto qui.
         *
         * `priority_level` è un intero da 1 a 4 (1 = immediato). La versione
         * precedente confrontava quella colonna con `critical|high|medium|low`:
         * stringhe che non esistono da nessuna parte, quindi ogni contatore
         * valeva **zero** — e uno zero non si nota, perché sembra «nessun
         * intervento critico aperto». Su SQLite i test scrivevano la stringa
         * nella colonna intera e la cosa passava; MariaDB ha rifiutato
         * l'inserimento e l'ha fatta emergere.
         */
        $byPriority = [];

        foreach (Intervention::PRIORITY_LABELS as $level => $label) {
            $byPriority[$level] = [
                'level' => $level,
                'label' => $label,
                'total' => $interventions->where('priority_level', $level)->count(),
                'open' => $aperti->where('priority_level', $level)->count(),
            ];
        }

        $today = Carbon::today();

        return [
            'total' => $interventions->count(),
            'open' => $aperti->count(),
            'by_priority' => $byPriority,

            'overdue_rows' => $aperti
                ->filter(fn (Intervention $i): bool => $i->deadline_date !== null
                    && $i->deadline_date->lt($today))
                ->sortBy('deadline_date')
                ->map(fn (Intervention $i): array => [
                    'id' => $i->id,
                    'title' => $i->title,
                    'priority' => $i->priority_level,
                    'deadline_date' => $i->deadline_date?->toDateString(),
                    'days_late' => $i->deadline_date === null ? null : $this->wholeDays($i->deadline_date, $today),
                    'status' => $i->status,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Scostamenti di una pratica di finanza agevolata.
     *
     * La spesa contro il piano arriva dalla bussola, che è già il calcolo
     * autorevole su quel confronto: rifarlo qui vorrebbe dire averne due
     * versioni che col tempo dicono numeri diversi.
     *
     * @return array<string, mixed>
     */
    public function forApplication(GrantApplication $application): array
    {
        $compass = $this->compass->forApplication($application);
        $today = Carbon::today();

        $scadenze = [];

        $campi = [
            'investment_end_date' => 'Fine investimenti',
            'interim_report_due_date' => 'SAL intermedio',
            'final_reporting_due_date' => 'Rendiconto finale',
        ];

        foreach ($campi as $campo => $etichetta) {
            $data = $application->{$campo};

            if ($data === null) {
                continue;
            }

            $scadenze[] = [
                'kind' => $etichetta,
                'date' => $data->toDateString(),
                'days' => $this->wholeDays($today, $data),
                'is_overdue' => $data->lt($today),
            ];
        }

        $totals = $compass['totals'] ?? [];
        $speso = round(
            (float) ($totals['confirmed'] ?? 0) + (float) ($totals['pending'] ?? 0),
            2
        );
        $previsto = (float) ($totals['planned'] ?? 0);

        return [
            'application' => [
                'id' => $application->id,
                'code' => $application->code,
                'client_id' => $application->client_id,
                'client_name' => $application->client->company_name ?? null,
                'program_name' => $application->program->name ?? null,
                'status' => $application->status->value,
                'status_label' => $application->status->label(),
                'days_in_status' => $application->daysInCurrentStatus(),
            ],

            'deadlines' => $scadenze,

            'spend' => [
                'planned' => $previsto,
                'confirmed' => (float) ($totals['confirmed'] ?? 0),
                'pending' => (float) ($totals['pending'] ?? 0),
                'spent' => $speso,
                // Quota di piano coperta da fatture: è il numero su cui si
                // decide se la pratica arriverà a rendicontare tutto.
                'spent_percent' => $previsto > 0
                    ? (int) round($speso / $previsto * 100)
                    : null,
                'remaining' => $totals['remaining'] ?? null,
            ],

            // Le regole del bando non rispettate, dalla bussola. Sono dati del
            // catalogo, non regole scritte nel codice.
            'unmet_rules' => array_values(array_filter(
                array_map(
                    fn (array $rule): ?array => ($rule['satisfied'] ?? false) || ($rule['not_evaluated'] ?? false)
                        ? null
                        : [
                            'message' => $rule['message'] ?? '',
                            'detail' => $rule['detail'] ?? null,
                            'severity' => $rule['severity'] ?? null,
                        ],
                    $compass['rules'] ?? []
                )
            )),

            'has_plan' => (bool) ($compass['has_plan'] ?? false),
        ];
    }

    /**
     * Tutto quello che riguarda un cliente, commesse e pratiche.
     *
     * @return array<string, mixed>
     */
    public function forClient(Client $client): array
    {
        $projects = $client->projects()->get();
        $applications = $client->grantApplications()->with(['program:id,name'])->get();

        return [
            'client' => [
                'id' => $client->id,
                'company_name' => $client->company_name,
            ],
            'projects' => $projects
                ->map(fn (Project $project): array => $this->forProject($project))
                ->values()
                ->all(),
            'applications' => $applications
                ->map(fn (GrantApplication $application): array => $this->forApplication($application))
                ->values()
                ->all(),
        ];
    }

    /**
     * Azioni in ritardo su tutte le commesse visibili a un utente.
     *
     * È la domanda più frequente — «cosa è in ritardo?» — e farla passare da
     * `forProject()` su ogni commessa costerebbe una query per azione. Qui è
     * una query sola.
     *
     * @return array<int, array<string, mixed>>
     */
    public function lateActionsFor(User $user, ?int $projectId = null): array
    {
        $today = Carbon::today();

        return ActionPlan::query()
            /*
             * Sottoquery sulle commesse visibili, non `whereHas` con una
             * closure: il filtro di visibilita' resta in un posto solo
             * (`Project::visibleTo`) e il tipo e' esplicito, perche' una
             * closure su una relazione riceve un builder generico su cui
             * l'analisi statica non puo' verificare che lo scope esista.
             */
            ->whereIn('project_id', Project::query()->visibleTo($user)->select('id'))
            ->when($projectId !== null, fn ($query) => $query->where('project_id', $projectId))
            ->whereNotNull('due_date')
            ->where('due_date', '<', $today->toDateString())
            ->whereNotIn('status', [ActionPlan::STATUS_COMPLETED, ActionPlan::STATUS_CANCELLED])
            ->with(['project:id,name,client_id', 'project.client:id,company_name'])
            ->orderBy('due_date')
            ->get()
            ->map(fn (ActionPlan $action): array => [
                'id' => $action->id,
                'title' => $action->title,
                'project_id' => $action->project_id,
                'project_name' => $action->project->name ?? null,
                'client_name' => $action->project->client->company_name ?? null,
                'responsible' => $action->responsible,
                'priority' => $action->priority,
                'status' => $action->status,
                'due_date' => $action->due_date?->toDateString(),
                'days_late' => $action->due_date === null ? null : $this->wholeDays($action->due_date, $today),
                'progress_percentage' => $action->progress_percentage,
            ])
            ->values()
            ->all();
    }

    /**
     * Ore pianificate contro consuntivate, su uno scope.
     *
     * @return array<string, mixed>
     */
    public function hoursVarianceFor(User $user, ?int $projectId = null, ?string $from = null, ?string $to = null): array
    {
        $projects = Project::query()
            ->visibleTo($user)
            ->when($projectId !== null, fn ($query) => $query->whereKey($projectId))
            ->with(['client:id,company_name'])
            ->get();

        $rows = [];
        $orePreviste = 0.0;
        $oreConsuntivate = 0.0;

        foreach ($projects as $project) {
            $previste = round(
                (float) $project->actionPlans()
                    ->whereNot('status', ActionPlan::STATUS_CANCELLED)
                    ->sum('planned_days') * $this->hoursPerDay(),
                2
            );

            $consuntivate = round((float) $project->timeEntries()
                ->between($from, $to)
                ->sum('hours'), 2);

            $orePreviste += $previste;
            $oreConsuntivate += $consuntivate;

            $rows[] = [
                'project_id' => $project->id,
                'project_name' => $project->name,
                'client_name' => $project->client->company_name ?? null,
                'planned_hours' => $previste,
                'consumed_hours' => $consuntivate,
                'planned_days' => round($previste / $this->hoursPerDay(), 2),
                'consumed_days' => round($consuntivate / $this->hoursPerDay(), 2),
                'variance_hours' => round($consuntivate - $previste, 2),
                'variance_percent' => $previste > 0
                    ? (int) round(($consuntivate - $previste) / $previste * 100)
                    : null,
            ];
        }

        return [
            'period' => ['from' => $from, 'to' => $to],
            'hours_per_day' => $this->hoursPerDay(),
            'totals' => [
                'planned_hours' => round($orePreviste, 2),
                'consumed_hours' => round($oreConsuntivate, 2),
                'planned_days' => round($orePreviste / $this->hoursPerDay(), 2),
                'consumed_days' => round($oreConsuntivate / $this->hoursPerDay(), 2),
                'variance_hours' => round($oreConsuntivate - $orePreviste, 2),
                'variance_percent' => $orePreviste > 0
                    ? (int) round(($oreConsuntivate - $orePreviste) / $orePreviste * 100)
                    : null,
            ],
            'rows' => $rows,
        ];
    }

    /**
     * Ore per azione su una commessa.
     *
     * @return array<int, array<string, mixed>>
     */
    public function hoursByAction(Project $project, ?string $from = null, ?string $to = null): array
    {
        $actions = $project->actionPlans()->orderBy('id')->get();

        $rows = $actions
            ->map(function (ActionPlan $action) use ($from, $to): array {
                $ore = round((float) $action->timeEntries()
                    ->between($from, $to)
                    ->sum('hours'), 2);

                $previste = round((float) ($action->planned_days ?? 0) * $this->hoursPerDay(), 2);

                return [
                    'action_plan_id' => $action->id,
                    'title' => $action->title,
                    'status' => $action->status,
                    'planned_days' => (float) ($action->planned_days ?? 0),
                    'planned_hours' => $previste,
                    'consumed_hours' => $ore,
                    'consumed_days' => round($ore / $this->hoursPerDay(), 2),
                    'variance_hours' => round($ore - $previste, 2),
                ];
            })
            ->values()
            ->all();

        // Le ore non imputate chiudono l'elenco, con `action_plan_id` null:
        // il totale della pagina deve tornare con il totale ore della
        // commessa, altrimenti sembra che manchino delle ore.
        $nonImputate = round((float) $project->timeEntries()
            ->withoutAction()
            ->between($from, $to)
            ->sum('hours'), 2);

        if ($nonImputate > 0) {
            $rows[] = [
                'action_plan_id' => null,
                'title' => 'Ore non imputate a un\'azione',
                'status' => null,
                'planned_days' => 0.0,
                'planned_hours' => 0.0,
                'consumed_hours' => $nonImputate,
                'consumed_days' => round($nonImputate / $this->hoursPerDay(), 2),
                'variance_hours' => $nonImputate,
            ];
        }

        return $rows;
    }

    /**
     * Le ore di una commessa, per la pagina di dettaglio.
     *
     * @return array<int, array<string, mixed>>
     */
    public function timeEntriesFor(Project $project, int $limit = 100): array
    {
        return $project->timeEntries()
            ->with('actionPlan:id,title')
            ->orderByDesc('activity_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (TimeEntry $entry): array => [
                'id' => $entry->id,
                'activity_date' => $entry->activity_date->toDateString(),
                'hours' => (float) $entry->hours,
                'phase' => $entry->phase,
                'activity_type' => $entry->activity_type,
                'description' => $entry->description,
                'is_billable' => $entry->is_billable,
                'action_plan_id' => $entry->action_plan_id,
                'action_title' => $entry->actionPlan->title ?? null,
            ])
            ->values()
            ->all();
    }
}
