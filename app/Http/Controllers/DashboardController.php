<?php

namespace App\Http\Controllers;

use App\Models\Project;
use App\Services\Audit\AuditLogger;
use App\Services\Onboarding\FirstStepsService;
use App\Support\SafeFormulaValueBinder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    private const ALLOWED_FILTERS = ['status', 'phase', 'worker', 'sort', 'per_page'];

    public function index(Request $request): Response
    {
        $data = $this->buildDashboardData($request);

        /*
         * I primi passi: a chi amministra, finché non sono tutti fatti. Sono
         * le cose che solo l'amministratore può fare (configurazioni, inviti,
         * catalogo), e una lista completa non ha più niente da dire.
         */
        $steps = $request->user()?->canAdminister() ? app(FirstStepsService::class)->steps() : [];
        $data['firstSteps'] = collect($steps)->every(fn (array $s): bool => $s['done']) ? [] : $steps;

        return Inertia::render('Dashboard', $data);
    }

    public function savePreset(Request $request)
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:50'],
            'phase' => ['nullable', 'string', 'max:50'],
            'worker' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', 'string', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:100'],
        ]);

        $request->user()->forceFill([
            'dashboard_filters_preset' => $this->normalizePresetFilters($validated),
        ])->save();

        return back()->with('success', 'Preset filtri salvato con successo.');
    }

    public function applyPreset(Request $request)
    {
        $preset = $request->user()->dashboard_filters_preset ?? [];
        $query = $this->normalizePresetFilters(is_array($preset) ? $preset : []);
        $query['page'] = 1;

        return redirect()
            ->route('dashboard', $query)
            ->with('success', 'Preset filtri caricato con successo.');
    }

    public function exportCsv(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->authorize('exportBulk', Project::class);

        $data = $this->buildDashboardData($request, false);
        $rows = collect($data['projectRows']['data'] ?? []);

        $audit->logExport('dashboard', 'csv', ['rows' => $rows->count()], $request->user());

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['ID', 'Progetto', 'Cliente', 'Fase', 'Stato', 'Monte Ore', 'Chi Sta Lavorando', 'Avanzamento %', 'Sync Visura']);

            foreach ($rows as $row) {
                // forCsv: un nome progetto/cliente che inizia con «=» non deve
                // essere letto come formula dal foglio di calcolo.
                fputcsv($output, [
                    $row['id'] ?? '',
                    SafeFormulaValueBinder::forCsv($row['name'] ?? ''),
                    SafeFormulaValueBinder::forCsv($row['client_name'] ?? ''),
                    SafeFormulaValueBinder::forCsv($row['current_phase'] ?? ''),
                    $row['status'] ?? '',
                    $row['total_hours'] ?? 0,
                    SafeFormulaValueBinder::forCsv(implode('; ', $row['workers'] ?? [])),
                    $row['progress_percentage'] ?? 0,
                    $row['visura_sync_status'] ?? 'idle',
                ]);
            }

            fclose($output);
        }, 'dashboard_progetti.csv');
    }

    public function exportXlsx(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->authorize('exportBulk', Project::class);

        $data = $this->buildDashboardData($request, false);
        $rows = collect($data['projectRows']['data'] ?? []);

        $audit->logExport('dashboard', 'xlsx', ['rows' => $rows->count()], $request->user());

        return response()->streamDownload(function () use ($rows): void {
            Cell::setValueBinder(new SafeFormulaValueBinder);

            try {
                $spreadsheet = new Spreadsheet;
                $sheet = $spreadsheet->getActiveSheet();

                $sheet->fromArray([
                    ['ID', 'Progetto', 'Cliente', 'Fase', 'Stato', 'Monte Ore', 'Chi Sta Lavorando', 'Avanzamento %', 'Sync Visura'],
                ], null, 'A1');

                $line = 2;
                foreach ($rows as $row) {
                    $sheet->fromArray([[
                        $row['id'] ?? '',
                        $row['name'] ?? '',
                        $row['client_name'] ?? '',
                        $row['current_phase'] ?? '',
                        $row['status'] ?? '',
                        $row['total_hours'] ?? 0,
                        implode('; ', $row['workers'] ?? []),
                        $row['progress_percentage'] ?? 0,
                        $row['visura_sync_status'] ?? 'idle',
                    ]], null, 'A'.$line);
                    $line++;
                }

                $writer = new Xlsx($spreadsheet);
                $writer->save('php://output');
            } finally {
                // Il binder è statico e globale: ripristinato comunque, anche
                // se la scrittura lancia, per non lasciarlo attivo nel worker.
                Cell::setValueBinder(new DefaultValueBinder);
            }
        }, 'dashboard_progetti.xlsx');
    }

    private function buildDashboardData(Request $request, bool $paginate = true): array
    {
        $filters = $this->resolveFilters($request);

        // La dashboard e i suoi export mostrano solo i progetti visibili:
        // superadmin, admin e supervisore tutti; operatore e visualizzatore
        // i soli clienti assegnati.
        $projects = Project::query()
            ->visibleTo($request->user())
            ->with([
                'client:id,company_name',
                'creator:id,name',
                'updater:id,name',
                'timeEntries:id,project_id,hours',
                'actionPlans:id,project_id,responsible,status',
                'surveyResponses:id,project_id',
                'techCensusEntries:id,project_id',
                'digitalChannels:id,project_id',
                'processes:id,project_id',
                'complianceStatuses:id,project_id',
                'phases:id,project_id,status',
            ])
            ->latest('id')
            ->get();

        $projectRows = $projects->map(function (Project $project): array {
            $progress = $this->calculateProgress($project);

            $workers = collect([
                $project->creator?->name,
                $project->updater?->name,
            ])
                ->merge($project->actionPlans->pluck('responsible'))
                ->filter(fn ($name) => is_string($name) && trim($name) !== '')
                ->map(fn ($name) => trim($name))
                ->unique()
                ->values()
                ->all();

            return [
                'id' => $project->id,
                'name' => $project->name,
                'client_name' => $project->client?->company_name ?? '-',
                'current_phase' => $project->current_phase,
                'status' => $project->status,
                'visura_sync_status' => $project->visura_sync_status ?? 'idle',
                'total_hours' => round((float) $project->timeEntries->sum('hours'), 2),
                'workers' => $workers,
                'progress_percentage' => $progress['total'],
                'progress_breakdown' => $progress['breakdown'],
            ];
        })
            ->filter(function (array $row) use ($filters): bool {
                if ($filters['status'] !== '' && $row['status'] !== $filters['status']) {
                    return false;
                }

                if ($filters['phase'] !== '' && $row['current_phase'] !== $filters['phase']) {
                    return false;
                }

                if ($filters['worker'] !== '') {
                    $needle = mb_strtolower(trim($filters['worker']));
                    $hasWorker = collect($row['workers'])->contains(function (string $worker) use ($needle): bool {
                        return str_contains(mb_strtolower($worker), $needle);
                    });

                    if (! $hasWorker) {
                        return false;
                    }
                }

                return true;
            })
            ->values();

        $projectRows = $this->sortRows($projectRows, $filters['sort']);

        $syncCounts = $projectRows->groupBy('visura_sync_status')->map->count();
        $totalRows = $projectRows->count();
        $pagedRows = $paginate
            ? $projectRows->forPage($filters['page'], $filters['per_page'])->values()
            : $projectRows->values();

        $lastPage = (int) max(1, ceil($totalRows / $filters['per_page']));
        $currentPage = min($filters['page'], $lastPage);

        return [
            'projectRows' => [
                'data' => $pagedRows,
                'meta' => [
                    'total' => $totalRows,
                    'current_page' => $currentPage,
                    'last_page' => $lastPage,
                    'per_page' => $filters['per_page'],
                ],
            ],
            'kpi' => [
                'projects_total' => $projectRows->count(),
                'hours_total' => round((float) $projectRows->sum('total_hours'), 2),
                'sync_error' => $syncCounts->get('error', 0),
                'sync_processing' => $syncCounts->get('processing', 0) + $syncCounts->get('queued', 0),
            ],
            'progressPolicy' => [
                'phase_weight' => '40% - avanzamento fasi 4A',
                'coverage_weight' => '35% - copertura dati operativi (survey, tech, canali, processi, compliance)',
                'actions_weight' => '25% - azioni completate (action plans)',
            ],
            'filters' => $filters,
        ];
    }

    private function calculateProgress(Project $project): array
    {
        $phaseScore = 0.0;
        $completedPhases = $project->phases->where('status', 'completed')->count();
        if ($project->phases->isNotEmpty()) {
            $phaseScore = ($completedPhases / 4) * 40;
        } else {
            $phaseMap = [
                'ascolto' => 10,
                'analisi' => 20,
                'azioni' => 30,
                'assistenza' => 40,
            ];
            $phaseScore = $phaseMap[$project->current_phase] ?? 0;
        }

        $coverageChecks = [
            $project->surveyResponses->isNotEmpty(),
            $project->techCensusEntries->isNotEmpty(),
            $project->digitalChannels->isNotEmpty(),
            $project->processes->isNotEmpty(),
            $project->complianceStatuses->isNotEmpty(),
        ];
        $coverageScore = (collect($coverageChecks)->filter()->count() / 5) * 35;

        $actionsTotal = $project->actionPlans->count();
        $actionsCompleted = $project->actionPlans->where('status', 'completed')->count();
        $actionsScore = $actionsTotal > 0 ? ($actionsCompleted / $actionsTotal) * 25 : 0;

        $total = (int) round(min(100, $phaseScore + $coverageScore + $actionsScore));

        return [
            'total' => $total,
            'breakdown' => [
                'phase' => round($phaseScore, 1),
                'coverage' => round($coverageScore, 1),
                'actions' => round($actionsScore, 1),
            ],
        ];
    }

    private function sortRows(Collection $rows, string $sort): Collection
    {
        return match ($sort) {
            'hours_desc' => $rows->sortByDesc('total_hours')->values(),
            'hours_asc' => $rows->sortBy('total_hours')->values(),
            'progress_desc' => $rows->sortByDesc('progress_percentage')->values(),
            'progress_asc' => $rows->sortBy('progress_percentage')->values(),
            default => $rows->values(),
        };
    }

    private function resolveFilters(Request $request): array
    {
        $raw = [
            'status' => (string) $request->string('status'),
            'phase' => (string) $request->string('phase'),
            'worker' => (string) $request->string('worker'),
            'sort' => (string) $request->string('sort', 'newest'),
            'page' => max(1, (int) $request->integer('page', 1)),
            'per_page' => max(5, min(100, (int) $request->integer('per_page', 10))),
        ];

        $hasExplicitFilters = collect(self::ALLOWED_FILTERS)->contains(
            fn (string $key): bool => $request->filled($key)
        );

        if (! $hasExplicitFilters) {
            $preset = $request->user()?->dashboard_filters_preset;
            if (is_array($preset)) {
                $raw = array_merge($raw, $this->normalizePresetFilters($preset));
            }
        }

        return $raw;
    }

    private function normalizePresetFilters(array $filters): array
    {
        return [
            'status' => (string) ($filters['status'] ?? ''),
            'phase' => (string) ($filters['phase'] ?? ''),
            'worker' => (string) ($filters['worker'] ?? ''),
            'sort' => (string) ($filters['sort'] ?? 'newest'),
            'per_page' => max(5, min(100, (int) ($filters['per_page'] ?? 10))),
        ];
    }
}
