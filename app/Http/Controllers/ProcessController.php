<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProcessRequest;
use App\Jobs\RedrawOrgChartWithGemini;
use App\Models\AiInteraction;
use App\Models\ClientOperator;
use App\Models\ProcessMap;
use App\Models\Project;
use App\Models\ProjectOrgChart;
use App\Models\TechCensus;
use App\Services\Gemini\GeminiSurveyReportService;
use App\Services\ProcessMapping\HoldingOrgChartContextBuilder;
use App\Services\ProcessMapping\HoldingOrgChartSvgBuilder;
use App\Services\ProcessMapping\ProcessValidationExportBuilder;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

class ProcessController extends Controller
{
    public function index(Project $project): Response
    {
        $project->load([
            'processes:id,project_id,process_number,org_chart_id,client_operator_id,kind,code,parent_process_id,site_id,area,name,operator_name,functional_area,geographic_area,target_customers,requests_summary,recurring_tasks,trigger_event,participants_by_step,documents_modules,improvement_opportunities,description,owner_role,has_written_procedure,input_description,output_description,tools_used,criticalities,is_centralized,consultant_observations,created_at',
            'processes.orgChart:id,original_filename',
            'processes.clientOperator:id,full_name,role,department',
            'processes.parentProcess:id,name,code',
            'client:id,company_name',
            'client.sites:id,client_id,name',
            'orgCharts:id,project_id,original_filename,mime_type,notes,redrawn_storage_path,redraw_status,redraw_error,redrawn_generated_at,created_at',
        ]);
        $latestAssistantReview = AiInteraction::query()
            ->where('project_id', $project->id)
            ->where('interaction_type', 'custom')
            ->where('prompt_sent', 'like', 'Supporto compilazione mappatura processi%')
            ->latest('id')
            ->first();
        $latestOrgRoleSuggestion = AiInteraction::query()
            ->where('project_id', $project->id)
            ->where('interaction_type', 'custom')
            ->where('prompt_sent', 'like', 'Suggerimento owner da organigramma%')
            ->latest('id')
            ->first();
        $latestGeneratedOrgChart = AiInteraction::query()
            ->where('project_id', $project->id)
            ->where('interaction_type', 'custom')
            ->where('prompt_sent', 'like', 'Generazione organigramma da dati progetto%')
            ->latest('id')
            ->first();
        $latestHoldingOrgChart = AiInteraction::query()
            ->where('project_id', $project->id)
            ->where('interaction_type', 'custom')
            ->where('prompt_sent', 'like', 'Generazione organigramma holding da mappatura processi%')
            ->latest('id')
            ->first();

        return Inertia::render('Processes/Index', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'client' => $project->client,
                'process_coding_convention' => $project->process_coding_convention ?: $this->defaultCodingConvention(),
            ],
            'sites' => $project->client?->sites ?? [],
            'processes' => $project->processes
                ->map(fn ($process): array => [
                    'id' => $process->id,
                    'process_number' => $process->process_number,
                    'org_chart_id' => $process->org_chart_id,
                    'operator_id' => $process->client_operator_id,
                    'kind' => $process->kind,
                    'code' => $process->code,
                    'parent_process_id' => $process->parent_process_id,
                    'parent_process_name' => $process->parentProcess?->name,
                    'parent_process_code' => $process->parentProcess?->code,
                    'name' => $process->name,
                    'area' => $process->area,
                    'owner_role' => $process->owner_role,
                    'functional_area' => $process->functional_area,
                    'geographic_area' => $process->geographic_area,
                    'target_customers' => $process->target_customers,
                    'requests_summary' => $process->requests_summary,
                    'recurring_tasks' => $process->recurring_tasks,
                    'trigger_event' => $process->trigger_event,
                    'participants_by_step' => $process->participants_by_step,
                    'documents_modules' => $process->documents_modules,
                    'improvement_opportunities' => $process->improvement_opportunities,
                    'description' => $process->description,
                    'input_description' => $process->input_description,
                    'output_description' => $process->output_description,
                    'tools_used' => $process->tools_used,
                    'criticalities' => $process->criticalities,
                    'site_id' => $process->site_id,
                    'is_centralized' => (bool) $process->is_centralized,
                    'consultant_observations' => $process->consultant_observations,
                    'operator_name' => $process->clientOperator?->full_name ?: $process->operator_name,
                    'department' => $process->clientOperator?->department ?: $process->functional_area,
                    'has_written_procedure' => $process->has_written_procedure,
                    'org_chart_filename' => $process->orgChart?->original_filename,
                ])
                ->values(),
            'orgCharts' => $project->orgCharts
                ->sortByDesc('id')
                ->values()
                ->map(fn (ProjectOrgChart $chart): array => [
                    'id' => $chart->id,
                    'original_filename' => $chart->original_filename,
                    'mime_type' => $chart->mime_type,
                    'notes' => $chart->notes,
                    'created_at' => optional($chart->created_at)->format('Y-m-d H:i'),
                    'redraw_status' => $chart->redraw_status ?: 'pending',
                    'redraw_error' => $chart->redraw_error,
                    'redrawn_generated_at' => optional($chart->redrawn_generated_at)->format('Y-m-d H:i'),
                    'has_redrawn' => is_string($chart->redrawn_storage_path) && $chart->redrawn_storage_path !== '',
                    'redrawn_svg' => $this->readRedrawnSvg($chart),
                    'redrawn_preview_url' => is_string($chart->redrawn_storage_path) && $chart->redrawn_storage_path !== ''
                        ? route('projects.processes.org-chart.preview-redrawn', [$project->id, $chart->id])
                        : null,
                ]),
            'latestAssistantReview' => $latestAssistantReview ? [
                'response_received' => $latestAssistantReview->response_received,
                'created_at' => optional($latestAssistantReview->created_at)->format('Y-m-d H:i'),
            ] : null,
            'latestOrgRoleSuggestion' => $latestOrgRoleSuggestion ? [
                'response_received' => $latestOrgRoleSuggestion->response_received,
                'created_at' => optional($latestOrgRoleSuggestion->created_at)->format('Y-m-d H:i'),
            ] : null,
            'latestGeneratedOrgChart' => $latestGeneratedOrgChart ? [
                'response_received' => $latestGeneratedOrgChart->response_received,
                'created_at' => optional($latestGeneratedOrgChart->created_at)->format('Y-m-d H:i'),
            ] : null,
            'latestHoldingOrgChart' => $latestHoldingOrgChart ? [
                'response_received' => $latestHoldingOrgChart->response_received,
                'created_at' => optional($latestHoldingOrgChart->created_at)->format('Y-m-d H:i'),
            ] : null,
            'operators' => $project->client
                ? $project->client->operators()
                    ->orderBy('full_name')
                    ->get(['id', 'full_name', 'role', 'department', 'is_active', 'notes'])
                    ->map(fn (ClientOperator $operator): array => [
                        'id' => $operator->id,
                        'full_name' => $operator->full_name,
                        'role' => $operator->role,
                        'department' => $operator->department,
                        'is_active' => (bool) $operator->is_active,
                        'notes' => $operator->notes,
                    ])
                    ->values()
                : [],
            'quickDashboard' => [
                'process_count' => $project->processes->where('kind', 'process')->count(),
                'procedure_count' => $project->processes->where('kind', 'procedure')->count(),
                'operators_listened_mapped_count' => $project->processes
                    ->map(fn ($item) => trim((string) ($item->clientOperator?->full_name ?: $item->operator_name ?: '')))
                    ->filter(fn ($name) => $name !== '')
                    ->unique()
                    ->count(),
            ],
        ]);
    }

    public function updateCodingConvention(Request $request, Project $project)
    {
        $validated = $request->validate([
            'process_coding_convention' => ['required', 'string', 'max:10000'],
        ]);

        $project->update([
            'process_coding_convention' => trim((string) $validated['process_coding_convention']),
        ]);

        return back()->with('success', 'Convenzione di codifica aggiornata.');
    }

    public function store(StoreProcessRequest $request, Project $project)
    {
        if (! $project->orgCharts()->exists()) {
            return redirect()
                ->route('projects.processes.index', $project)
                ->with('error', 'Prima di mappare i processi devi caricare almeno un organigramma aziendale.');
        }

        $validated = $request->validated();
        if (($validated['kind'] ?? 'process') === 'procedure') {
            $parentProcess = ProcessMap::query()
                ->where('project_id', $project->id)
                ->where('kind', 'process')
                ->whereKey((int) ($validated['parent_process_id'] ?? 0))
                ->first();

            if (! $parentProcess) {
                return redirect()
                    ->route('projects.processes.index', $project)
                    ->with('error', 'Per una procedura devi selezionare un processo padre valido del progetto.');
            }
        } else {
            $validated['parent_process_id'] = null;
        }

        $operator = ClientOperator::query()
            ->whereKey((int) $validated['operator_id'])
            ->where('client_id', $project->client_id)
            ->first();
        if (! $operator) {
            return redirect()
                ->route('projects.processes.index', $project)
                ->with('error', 'Operatore non valido per il cliente del progetto.');
        }

        $orgChart = ProjectOrgChart::query()
            ->where('project_id', $project->id)
            ->whereKey((int) $validated['org_chart_id'])
            ->first();

        if (! $orgChart) {
            return redirect()
                ->route('projects.processes.index', $project)
                ->with('error', 'L\'organigramma selezionato non appartiene a questo progetto.');
        }

        $nextNumber = (int) ($project->processes()->max('process_number') ?? 0) + 1;
        $payload = $validated;
        $payload['process_number'] = $nextNumber;
        $payload['client_operator_id'] = $operator->id;
        $payload['operator_name'] = $operator->full_name;
        $payload['owner_role'] = $operator->role ?: ($payload['owner_role'] ?? null);
        $payload['functional_area'] = $operator->department ?: ($payload['functional_area'] ?? null);
        unset($payload['operator_id']);

        $project->processes()->create($payload);

        return redirect()
            ->route('projects.processes.index', $project)
            ->with('success', 'Processo registrato con successo.');
    }

    public function update(StoreProcessRequest $request, Project $project, ProcessMap $process)
    {
        abort_if((int) $process->project_id !== (int) $project->id, 404);

        $validated = $request->validated();
        if (($validated['kind'] ?? 'process') === 'procedure') {
            $parentId = (int) ($validated['parent_process_id'] ?? 0);
            $parentProcess = ProcessMap::query()
                ->where('project_id', $project->id)
                ->where('kind', 'process')
                ->whereKey($parentId)
                ->first();

            if (! $parentProcess || $parentId === (int) $process->id) {
                return redirect()
                    ->route('projects.processes.index', $project)
                    ->with('error', 'Per una procedura devi selezionare un processo padre valido e diverso dalla procedura stessa.');
            }
        } else {
            $validated['parent_process_id'] = null;
        }

        $operator = ClientOperator::query()
            ->whereKey((int) $validated['operator_id'])
            ->where('client_id', $project->client_id)
            ->first();
        if (! $operator) {
            return redirect()
                ->route('projects.processes.index', $project)
                ->with('error', 'Operatore non valido per il cliente del progetto.');
        }

        $orgChart = ProjectOrgChart::query()
            ->where('project_id', $project->id)
            ->whereKey((int) $validated['org_chart_id'])
            ->first();

        if (! $orgChart) {
            return redirect()
                ->route('projects.processes.index', $project)
                ->with('error', 'L\'organigramma selezionato non appartiene a questo progetto.');
        }

        $payload = $validated;
        $payload['client_operator_id'] = $operator->id;
        $payload['operator_name'] = $operator->full_name;
        $payload['owner_role'] = $operator->role ?: ($payload['owner_role'] ?? null);
        $payload['functional_area'] = $operator->department ?: ($payload['functional_area'] ?? null);
        unset($payload['operator_id']);

        $process->update($payload);

        return redirect()
            ->route('projects.processes.index', $project)
            ->with('success', 'Processo aggiornato con successo.');
    }

    public function uploadOrgChart(
        Request $request,
        Project $project
    ) {
        $validated = $request->validate([
            'document' => ['required', 'file', 'mimes:pdf,png,jpg,jpeg,doc,docx', 'max:20480'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $file = $validated['document'];
        $path = $file->store('org-charts', 'local');

        $orgChart = $project->orgCharts()->create([
            'uploaded_by' => $request->user()?->id,
            'original_filename' => $file->getClientOriginalName(),
            'storage_path' => $path,
            'mime_type' => $file->getMimeType(),
            'notes' => $validated['notes'] ?? null,
            'redraw_status' => 'pending',
        ]);

        dispatch((new RedrawOrgChartWithGemini($project->id, $orgChart->id))->conAiDiChiLoChiede());

        return back()->with('success', 'Organigramma caricato. Ridisegno Gemini avviato in background.');
    }

    public function generateOrgChartFromData(
        Request $request,
        Project $project,
        GeminiSurveyReportService $surveyReportService
    ) {
        $validated = $request->validate([
            'focus' => ['nullable', 'string', 'max:1000'],
        ]);

        $project->load([
            'client:id,company_name',
            'processes:id,project_id,process_number,area,name,operator_name,functional_area,description,owner_role,has_written_procedure,tools_used,criticalities',
            'techCensusEntries:id,project_id,tool_category,tool_name,service_type,startup_cost,maintenance_cost,commercial_contact,vendor_company,existing_software,existing_hardware,backup_systems,cloud_external_services,recommendation',
            'digitalChannels:id,project_id,channel_type,monthly_budget,performance_notes,gap_notes',
        ]);

        $operators = $project->client
            ? $project->client->operators()
                ->orderBy('full_name')
                ->get(['id', 'full_name', 'role', 'department', 'is_active', 'notes'])
                ->map(fn (ClientOperator $operator): array => [
                    'full_name' => $operator->full_name,
                    'role' => $operator->role,
                    'department' => $operator->department,
                    'is_active' => (bool) $operator->is_active,
                    'notes' => $operator->notes,
                ])
                ->values()
                ->all()
            : [];

        if ($operators === []) {
            return back()->with('error', 'Per generare un nuovo organigramma devi prima compilare almeno un operatore nell\'elenco operatori aziendali.');
        }

        $context = [
            'company' => [
                'project_name' => $project->name,
                'client_name' => $project->client?->company_name,
            ],
            'operators' => $operators,
            'generation_rules' => [
                'primary_source' => 'operators_list',
                'ignore_uploaded_org_chart_images' => true,
                'note' => 'La gerarchia deve nascere dall\'elenco operatori salvato nel progetto.',
            ],
            'processes' => $project->processes->map(fn (ProcessMap $process): array => [
                'name' => $process->name,
                'area' => $process->area,
                'owner_role' => $process->owner_role,
                'operator_name' => $process->operator_name,
                'department' => $process->functional_area,
                'description' => $process->description,
                'tools_used' => $process->tools_used,
                'criticalities' => $process->criticalities,
                'has_written_procedure' => $process->has_written_procedure,
            ])->values()->all(),
            'tech_tools' => $project->techCensusEntries->map(fn (TechCensus $entry): array => [
                'category' => $entry->tool_category,
                'name' => $entry->tool_name,
                'service_type' => $entry->service_type,
                'startup_cost' => $entry->startup_cost,
                'maintenance_cost' => $entry->maintenance_cost,
                'commercial_contact' => $entry->commercial_contact,
                'vendor_company' => $entry->vendor_company,
                'existing_software' => $entry->existing_software,
                'existing_hardware' => $entry->existing_hardware,
                'backup_systems' => $entry->backup_systems,
                'cloud_external_services' => $entry->cloud_external_services,
                'recommendation' => $entry->recommendation,
            ])->values()->all(),
            'digital_channels' => $project->digitalChannels->map(fn ($channel): array => [
                'channel_type' => $channel->channel_type,
                'monthly_budget' => $channel->monthly_budget,
                'performance_notes' => $channel->performance_notes,
                'gap_notes' => $channel->gap_notes,
            ])->values()->all(),
        ];

        $generated = $surveyReportService->forProject($project)->generateOrgChartFromProjectData(
            (string) ($project->client?->company_name ?: $project->name),
            $context,
            (string) ($validated['focus'] ?? '')
        );

        if (! is_array($generated) || ! is_string($generated['svg'] ?? null)) {
            return back()->with('error', (string) ($surveyReportService->getLastErrorMessage() ?? 'Generazione organigramma non disponibile.'));
        }

        if (! $this->persistGeneratedOrgChart(
            $request,
            $project,
            $generated,
            'organigramma_generato_'.now()->format('Ymd_His').'.svg',
            'Organigramma generato automaticamente da Gemini su dati progetto.',
            'Generazione organigramma da dati progetto',
            'project-data'
        )) {
            return back()->with('error', 'SVG organigramma generato non valido.');
        }

        return back()->with('success', 'Nuovo organigramma generato da Gemini e salvato con successo.');
    }

    public function generateHoldingOrgChart(
        Request $request,
        Project $project,
        HoldingOrgChartContextBuilder $contextBuilder,
        HoldingOrgChartSvgBuilder $svgBuilder
    ) {
        $request->validate([
            'focus' => ['nullable', 'string', 'max:1500'],
        ]);

        $context = $contextBuilder->build($project);
        $operators = $context['operators'] ?? [];
        if (! is_array($operators) || $operators === []) {
            return back()->with('error', 'Per generare l\'organigramma holding servono operatori mappati nell\'anagrafica progetto.');
        }

        $processCount = $project->processes()->count();
        if ($processCount < 1) {
            return back()->with('error', 'Per generare l\'organigramma holding allineato serve almeno una scheda processo/procedura mappata.');
        }

        $tree = $context['companies_tree'] ?? [];
        if (! is_array($tree) || $tree === []) {
            return back()->with('error', 'Impossibile costruire la struttura holding per le tre società.');
        }

        $svg = $svgBuilder->build($context);
        if (! is_string($svg) || $svg === '') {
            return back()->with('error', 'Generazione SVG organigramma holding non riuscita.');
        }

        $generated = [
            'title' => 'Organigramma Holding Gruppo DBR',
            'svg' => $svg,
            'operators' => $operators,
            'notes' => [
                'Struttura a 3 società affiancate (DBR, FBI, 2F) con reparti e personale da mappatura processi.',
                'Le figure multi-società compaiono in ciascuna colonna di competenza.',
            ],
            '_model' => 'holding-svg-builder',
        ];

        if (! $this->persistGeneratedOrgChart(
            $request,
            $project,
            $generated,
            'organigramma_holding_gruppo_dbr_'.now()->format('Ymd_His').'.svg',
            'Organigramma holding multi-società (3 colonne DBR/FBI/2F) allineato alla mappatura processi.',
            'Generazione organigramma holding da mappatura processi',
            'holding-mapping'
        )) {
            return back()->with('error', 'SVG organigramma holding generato non valido.');
        }

        return back()->with('success', 'Organigramma holding Gruppo DBR (3 società) generato e salvato con successo.');
    }

    public function retryRedrawnOrgChart(
        Project $project,
        ProjectOrgChart $orgChart
    ) {
        abort_if($orgChart->project_id !== $project->id, 404);

        $orgChart->update([
            'redraw_status' => 'pending',
            'redraw_error' => null,
        ]);

        dispatch((new RedrawOrgChartWithGemini($project->id, $orgChart->id))->conAiDiChiLoChiede());

        return back()->with('success', 'Riprova ridisegno avviata in background.');
    }

    public function deleteOrgChart(Project $project, ProjectOrgChart $orgChart)
    {
        abort_if($orgChart->project_id !== $project->id, 404);

        $linkedProcesses = $project->processes()->where('org_chart_id', $orgChart->id)->count();
        if ($linkedProcesses > 0) {
            return back()->with('error', 'Non puoi eliminare questo organigramma: e` gia collegato a uno o piu processi.');
        }

        if (is_string($orgChart->storage_path) && $orgChart->storage_path !== '') {
            $disk = Storage::disk('local');
            if ($disk->exists($orgChart->storage_path)) {
                $disk->delete($orgChart->storage_path);
            }
        }

        $orgChart->delete();

        return back()->with('success', 'Organigramma eliminato.');
    }

    public function previewOrgChart(Project $project, ProjectOrgChart $orgChart)
    {
        abort_if($orgChart->project_id !== $project->id, 404);
        $disk = Storage::disk('local');
        if (! $disk->exists($orgChart->storage_path)) {
            abort(404);
        }

        $mime = (string) ($orgChart->mime_type ?: 'application/octet-stream');
        $disposition = request()->string('mode')->toString() === 'download' ? 'attachment' : 'inline';

        return response($disk->get($orgChart->storage_path), 200, [
            'Content-Type' => $mime,
            // Nome file messo in sicurezza: un " nel nome caricato dal cliente
            // altererebbe l'intestazione.
            'Content-Disposition' => HeaderUtils::makeDisposition($disposition, (string) $orgChart->original_filename, 'organigramma'),
            // L'originale può essere un SVG: stessa sandbox dell'anteprima
            // ridisegnata, così un file caricato non esegue codice in linea.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    public function previewRedrawnOrgChart(Project $project, ProjectOrgChart $orgChart)
    {
        abort_if($orgChart->project_id !== $project->id, 404);
        if (! is_string($orgChart->redrawn_storage_path) || $orgChart->redrawn_storage_path === '') {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($orgChart->redrawn_storage_path)) {
            abort(404);
        }

        return response($disk->get($orgChart->redrawn_storage_path), 200, [
            'Content-Type' => 'image/svg+xml; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="organigramma-ridisegnato.svg"',
            // Un SVG è servito in linea sull'origine dell'app: se contenesse
            // uno script (il filtro a regex si aggira), `sandbox` senza
            // `allow-scripts` ne impedisce l'esecuzione. Difesa che non
            // dipende dalla bontà della pulizia.
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; sandbox",
        ]);
    }

    public function updateRedrawnOrgChart(Request $request, Project $project, ProjectOrgChart $orgChart)
    {
        abort_if($orgChart->project_id !== $project->id, 404);

        $validated = $request->validate([
            'svg' => ['required', 'string', 'min:20'],
        ]);

        $sanitizedSvg = $this->sanitizeSvg((string) $validated['svg']);
        if (! is_string($sanitizedSvg) || $sanitizedSvg === '') {
            return back()->with('error', 'SVG non valido: impossibile salvare il ridisegno.');
        }

        $disk = Storage::disk('local');
        if (! is_string($orgChart->redrawn_storage_path) || $orgChart->redrawn_storage_path === '') {
            $orgChart->redrawn_storage_path = 'org-charts/redrawn/org-chart-'.$orgChart->id.'-'.Str::random(8).'.svg';
        }
        $disk->put($orgChart->redrawn_storage_path, $sanitizedSvg);

        $orgChart->update([
            'redraw_status' => 'ready',
            'redraw_error' => null,
            'redrawn_generated_at' => now(),
        ]);

        return back()->with('success', 'Ridisegno organigramma aggiornato manualmente.');
    }

    public function suggestOwnerFromOrgChart(
        Request $request,
        Project $project,
        GeminiSurveyReportService $surveyReportService
    ) {
        $validated = $request->validate([
            'org_chart_id' => ['required', 'integer', 'exists:project_org_charts,id'],
            'process_name' => ['required', 'string', 'max:255'],
            'process_area' => ['nullable', 'string', 'max:100'],
            'focus' => ['nullable', 'string', 'max:1000'],
        ]);

        $orgChart = ProjectOrgChart::query()
            ->where('project_id', $project->id)
            ->whereKey((int) $validated['org_chart_id'])
            ->first();
        if (! $orgChart) {
            return back()->with('error', 'Organigramma non valido per questo progetto.');
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($orgChart->storage_path)) {
            return back()->with('error', 'File organigramma non trovato in archivio.');
        }

        $analysis = $surveyReportService->forProject($project)->suggestProcessOwnerFromOrgChart(
            (string) $disk->get($orgChart->storage_path),
            (string) ($orgChart->mime_type ?: 'application/pdf'),
            [
                'process_name' => (string) $validated['process_name'],
                'process_area' => (string) ($validated['process_area'] ?? ''),
            ],
            (string) ($validated['focus'] ?? '')
        );
        if (! is_array($analysis)) {
            return back()->with('error', (string) ($surveyReportService->getLastErrorMessage() ?? 'Gemini non ha prodotto un suggerimento owner valido.'));
        }

        $payload = json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        AiInteraction::query()->create([
            'tenant_id' => (string) ($project->tenant_id ?? 'default'),
            'project_id' => $project->id,
            'interaction_type' => 'custom',
            'prompt_sent' => 'Suggerimento owner da organigramma',
            'response_received' => is_string($payload) ? $payload : 'Risposta non serializzabile',
            'model_used' => (string) ($analysis['_model'] ?? config('services.gemini.model', 'gemini-2.5-flash')),
        ]);

        return back()->with('success', 'Suggerimento owner da organigramma aggiornato.');
    }

    public function storeOperator(Request $request, Project $project)
    {
        abort_if(! $project->client, 422, 'Cliente non associato al progetto.');

        $validated = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $project->client->operators()->create([
            'full_name' => trim((string) $validated['full_name']),
            'role' => trim((string) ($validated['role'] ?? '')) ?: null,
            'department' => trim((string) ($validated['department'] ?? '')) ?: null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
        ]);

        return back()->with('success', 'Operatore aziendale aggiunto.');
    }

    public function updateOperator(Request $request, Project $project, ClientOperator $operator)
    {
        abort_if(! $project->client || (int) $operator->client_id !== (int) $project->client->id, 404);

        $validated = $request->validate([
            'full_name' => ['required', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $operator->update([
            'full_name' => trim((string) $validated['full_name']),
            'role' => trim((string) ($validated['role'] ?? '')) ?: null,
            'department' => trim((string) ($validated['department'] ?? '')) ?: null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
            'notes' => trim((string) ($validated['notes'] ?? '')) ?: null,
        ]);

        return back()->with('success', 'Operatore aziendale aggiornato.');
    }

    public function deleteOperator(Project $project, ClientOperator $operator)
    {
        abort_if(! $project->client || (int) $operator->client_id !== (int) $project->client->id, 404);
        $operator->delete();

        return back()->with('success', 'Operatore aziendale eliminato.');
    }

    public function assistCompilation(
        Request $request,
        Project $project,
        GeminiSurveyReportService $surveyReportService
    ) {
        if (! $project->orgCharts()->exists()) {
            return back()->with('error', 'Carica prima un organigramma aziendale per attivare il supporto alla mappatura processi.');
        }

        $validated = $request->validate([
            'focus' => ['nullable', 'string', 'max:1000'],
            'draft' => ['required', 'array', 'min:1'],
        ]);

        $analysis = $surveyReportService->forProject($project)->reviewCompilationDraft(
            'Mappatura Processi',
            $validated['draft'],
            (string) ($validated['focus'] ?? '')
        );

        if (! is_array($analysis)) {
            return back()->with('error', (string) ($surveyReportService->getLastErrorMessage() ?? 'Gemini non disponibile per la revisione processi.'));
        }

        $payload = json_encode($analysis, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        AiInteraction::query()->create([
            'tenant_id' => (string) ($project->tenant_id ?? 'default'),
            'project_id' => $project->id,
            'interaction_type' => 'custom',
            'prompt_sent' => 'Supporto compilazione mappatura processi',
            'response_received' => is_string($payload) ? $payload : 'Risposta non serializzabile',
            'model_used' => (string) ($analysis['_model'] ?? config('services.gemini.model', 'gemini-2.5-flash')),
        ]);

        return back()->with('success', 'Suggerimenti Gemini per Mappatura Processi aggiornati.');
    }

    public function exportWord(Project $project): HttpResponse
    {
        $payload = $this->buildExportPayload($project);
        $html = view('exports.process-map', $payload + ['for_pdf' => false])->render();

        $filename = 'mappatura_processi_progetto_'.$project->id.'.doc';

        return response($html, 200, [
            'Content-Type' => 'application/msword; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function exportPdf(Request $request, Project $project)
    {
        // Prevent OOM on large exports with many long process sheets.
        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $payload = $this->buildExportPayload($project, $this->resolveProcessExportFilters($request));
        $pdf = Pdf::loadView('exports.process-map', $payload + ['for_pdf' => true])
            ->setOption('dpi', 96)
            ->setPaper('a4', 'portrait');

        return $pdf->download('mappatura_processi_progetto_'.$project->id.'.pdf');
    }

    public function exportValidationPdf(
        Request $request,
        Project $project,
        ProcessValidationExportBuilder $builder
    ) {
        @ini_set('memory_limit', '512M');
        @set_time_limit(180);

        $operator = $this->resolveValidationOperator($request, $project);
        $payload = $builder->build($project, $operator);
        $filename = $this->validationExportFilename($project, $operator, 'pdf');

        $pdf = Pdf::loadView('exports.process-validation-export', $payload + ['for_pdf' => true])
            ->setOption('dpi', 96)
            ->setPaper('a4', 'portrait');

        return $pdf->download($filename);
    }

    public function exportValidationWord(
        Request $request,
        Project $project,
        ProcessValidationExportBuilder $builder
    ): HttpResponse {
        $operator = $this->resolveValidationOperator($request, $project);
        $payload = $builder->build($project, $operator);
        $html = view('exports.process-validation-export', $payload + ['for_pdf' => false])->render();
        $filename = $this->validationExportFilename($project, $operator, 'doc');

        return response($html, 200, [
            'Content-Type' => 'application/msword; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function exportValidationBundle(
        Request $request,
        Project $project,
        ProcessValidationExportBuilder $builder
    ): StreamedResponse|HttpResponse {
        @ini_set('memory_limit', '768M');
        @set_time_limit(300);

        $validated = $request->validate([
            'format' => ['nullable', 'in:pdf,word,both'],
        ]);
        $format = (string) ($validated['format'] ?? 'both');

        if (! class_exists(ZipArchive::class)) {
            return response('Estensione PHP ZipArchive non disponibile sul server.', 500);
        }

        $operators = $builder->resolveOperatorsForExport($project);
        if ($operators->isEmpty()) {
            abort(404, 'Nessun operatore disponibile per l\'export di validazione.');
        }

        $zipFilename = 'validazione_processi_progetto_'.$project->id.'_'.now()->format('Ymd_His').'.zip';

        return response()->streamDownload(function () use ($project, $builder, $operators, $format): void {
            $tempZip = tempnam(sys_get_temp_dir(), 'pan4a_validation_');
            if (! is_string($tempZip)) {
                return;
            }

            $zip = new ZipArchive;
            if ($zip->open($tempZip, ZipArchive::OVERWRITE) !== true) {
                @unlink($tempZip);

                return;
            }

            foreach ($operators as $operator) {
                $payload = $builder->build($project, $operator);
                $baseName = 'validazione_'.$builder->slugForOperator($operator);

                if ($format === 'pdf' || $format === 'both') {
                    $pdf = Pdf::loadView('exports.process-validation-export', $payload + ['for_pdf' => true])
                        ->setOption('dpi', 96)
                        ->setPaper('a4', 'portrait');
                    $zip->addFromString('PDF/'.$baseName.'.pdf', $pdf->output());
                }

                if ($format === 'word' || $format === 'both') {
                    $html = view('exports.process-validation-export', $payload + ['for_pdf' => false])->render();
                    $zip->addFromString('Word/'.$baseName.'.doc', $html);
                }
            }

            $zip->close();
            readfile($tempZip);
            @unlink($tempZip);
        }, $zipFilename, [
            'Content-Type' => 'application/zip',
        ]);
    }

    public function exportGeneratedOrgChartPdf(Project $project, ProjectOrgChart $orgChart)
    {
        abort_if((int) $orgChart->project_id !== (int) $project->id, 404);
        if (! is_string($orgChart->redrawn_storage_path) || $orgChart->redrawn_storage_path === '') {
            abort(404);
        }

        $disk = Storage::disk('local');
        abort_if(! $disk->exists($orgChart->redrawn_storage_path), 404);

        $svg = $disk->get($orgChart->redrawn_storage_path);
        $operators = $this->resolveOrgChartOperators($project, $orgChart);

        $pdf = Pdf::loadView('exports.org-chart', [
            'project' => $project->loadMissing('client:id,company_name'),
            'orgChart' => $orgChart,
            'svg' => is_string($svg) ? $svg : '',
            'operators' => $operators,
            'generated_at' => now()->format('Y-m-d H:i'),
        ])->setPaper('a4', 'portrait');

        return $pdf->download('organigramma_progetto_'.$project->id.'_chart_'.$orgChart->id.'.pdf');
    }

    public function exportGeneratedOrgChartXlsx(Project $project, ProjectOrgChart $orgChart)
    {
        abort_if((int) $orgChart->project_id !== (int) $project->id, 404);
        $project->loadMissing('client:id,company_name');
        $operators = $this->resolveOrgChartOperators($project, $orgChart);

        return response()->streamDownload(function () use ($project, $orgChart, $operators): void {
            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Organigramma');

            $sheet->fromArray([['Progetto', 'Cliente', 'Organigramma ID', 'File', 'Generato il']], null, 'A1');
            $sheet->fromArray([[
                (string) $project->name,
                (string) ($project->client?->company_name ?? '-'),
                (string) $orgChart->id,
                (string) $orgChart->original_filename,
                (string) optional($orgChart->redrawn_generated_at)->format('Y-m-d H:i'),
            ]], null, 'A2');

            $sheet->fromArray([['Operatore', 'Ruolo', 'Reparto', 'Stato', 'Note']], null, 'A4');
            $line = 5;
            foreach ($operators as $operator) {
                $sheet->fromArray([[
                    (string) ($operator['full_name'] ?? ''),
                    (string) ($operator['role'] ?? ''),
                    (string) ($operator['department'] ?? ''),
                    (string) ($operator['is_active'] ? 'attivo' : 'non attivo'),
                    (string) ($operator['notes'] ?? ''),
                ]], null, 'A'.$line);
                $line++;
            }

            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, 'organigramma_progetto_'.$project->id.'_chart_'.$orgChart->id.'.xlsx');
    }

    private function buildExportPayload(Project $project, array $filters = []): array
    {
        $project->load([
            'client:id,company_name',
            'processes:id,project_id,org_chart_id,client_operator_id,kind,code,parent_process_id,area,name,operator_name,functional_area,geographic_area,target_customers,requests_summary,recurring_tasks,description,owner_role,has_written_procedure,input_description,output_description,tools_used,criticalities,trigger_event,participants_by_step,documents_modules,improvement_opportunities,is_centralized,consultant_observations,created_at',
            'processes.clientOperator:id,full_name,department',
            'processes.parentProcess:id,name,code',
        ]);

        $processes = $project->processes
            ->filter(function (ProcessMap $process) use ($filters): bool {
                if (($filters['area'] ?? '') !== '' && $process->area !== $filters['area']) {
                    return false;
                }

                $department = (string) ($process->clientOperator?->department ?: $process->functional_area ?: '');
                if (($filters['department'] ?? '') !== '' && $department !== $filters['department']) {
                    return false;
                }

                if (($filters['figure'] ?? '') !== '' && (string) ($process->owner_role ?? '') !== $filters['figure']) {
                    return false;
                }

                $operatorName = (string) ($process->clientOperator?->full_name ?: $process->operator_name ?: '');
                if (($filters['operator'] ?? '') !== '' && $operatorName !== $filters['operator']) {
                    return false;
                }

                if (($filters['procedure'] ?? '') !== '' && (string) ($process->has_written_procedure ?? '') !== $filters['procedure']) {
                    return false;
                }

                return true;
            })
            ->sortBy('id')
            ->values();

        return [
            'project' => $project,
            'processes' => $processes,
            'applied_filters' => $filters,
            'export_mode' => ($filters['mode'] ?? 'full') === 'compact' ? 'compact' : 'full',
            'generated_at' => now()->format('Y-m-d H:i'),
        ];
    }

    private function resolveProcessExportFilters(Request $request): array
    {
        $validated = $request->validate([
            'area' => ['nullable', 'string', 'max:100'],
            'department' => ['nullable', 'string', 'max:255'],
            'figure' => ['nullable', 'string', 'max:255'],
            'operator' => ['nullable', 'string', 'max:255'],
            'procedure' => ['nullable', 'in:yes,partial,no'],
            'mode' => ['nullable', 'in:compact,full'],
        ]);

        return [
            'area' => trim((string) ($validated['area'] ?? '')),
            'department' => trim((string) ($validated['department'] ?? '')),
            'figure' => trim((string) ($validated['figure'] ?? '')),
            'operator' => trim((string) ($validated['operator'] ?? '')),
            'procedure' => trim((string) ($validated['procedure'] ?? '')),
            'mode' => trim((string) ($validated['mode'] ?? 'full')),
        ];
    }

    private function resolveValidationOperator(Request $request, Project $project): ClientOperator
    {
        $validated = $request->validate([
            'operator' => ['required', 'integer', 'min:1'],
        ]);

        abort_if(! $project->client, 404);

        $operator = $project->client->operators()
            ->whereKey((int) $validated['operator'])
            ->first();

        abort_if(! $operator, 404, 'Operatore non trovato per questo progetto.');

        return $operator;
    }

    private function validationExportFilename(Project $project, ClientOperator $operator, string $extension): string
    {
        $slug = Str::slug($operator->full_name, '_');

        return 'validazione_'.$slug.'_progetto_'.$project->id.'.'.$extension;
    }

    private function sanitizeSvg(string $svg): ?string
    {
        $cleaned = trim($svg);
        $cleaned = preg_replace('/^```svg\s*|\s*```$/m', '', $cleaned) ?? $cleaned;
        $cleaned = trim($cleaned);

        if (! str_contains($cleaned, '<svg') || ! str_contains($cleaned, '</svg>')) {
            return null;
        }

        $cleaned = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace('/on[a-z]+\s*=\s*"[^"]*"/i', '', $cleaned) ?? $cleaned;
        $cleaned = preg_replace("/on[a-z]+\s*=\s*'[^']*'/i", '', $cleaned) ?? $cleaned;
        $cleaned = $this->escapeSvgTextNodes($cleaned);

        return trim($cleaned);
    }

    private function escapeSvgTextNodes(string $svg): string
    {
        return (string) preg_replace_callback(
            '/>([^<]+)</',
            static function (array $matches): string {
                $text = $matches[1];
                if (trim($text) === '') {
                    return '>'.$text.'<';
                }
                $escaped = preg_replace('/&(?!(?:amp|lt|gt|quot|apos|#\d+|#x[\da-fA-F]+);)/', '&amp;', $text) ?? $text;

                return '>'.$escaped.'<';
            },
            $svg
        );
    }

    private function readRedrawnSvg(ProjectOrgChart $chart): ?string
    {
        if (! is_string($chart->redrawn_storage_path) || $chart->redrawn_storage_path === '') {
            return null;
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($chart->redrawn_storage_path)) {
            return null;
        }

        $raw = (string) $disk->get($chart->redrawn_storage_path);

        return $this->sanitizeSvg($raw);
    }

    private function resolveOrgChartOperators(Project $project, ProjectOrgChart $orgChart): array
    {
        if (! $project->client) {
            return [];
        }

        $fromChart = $project->client->operators()
            ->where('source_org_chart_id', $orgChart->id)
            ->orderBy('full_name')
            ->get(['full_name', 'role', 'department', 'is_active', 'notes'])
            ->map(fn (ClientOperator $operator): array => [
                'full_name' => $operator->full_name,
                'role' => $operator->role,
                'department' => $operator->department,
                'is_active' => (bool) $operator->is_active,
                'notes' => $operator->notes,
            ])
            ->values()
            ->all();

        if ($fromChart !== []) {
            return $fromChart;
        }

        return $project->client->operators()
            ->orderBy('full_name')
            ->get(['full_name', 'role', 'department', 'is_active', 'notes'])
            ->map(fn (ClientOperator $operator): array => [
                'full_name' => $operator->full_name,
                'role' => $operator->role,
                'department' => $operator->department,
                'is_active' => (bool) $operator->is_active,
                'notes' => $operator->notes,
            ])
            ->values()
            ->all();
    }

    private function defaultCodingConvention(): string
    {
        return implode("\n", [
            'SISTEMA DI CODIFICA - CONVENZIONE ADOTTATA',
            'CGE = Contabilita Generale (Reparto)',
            'CCA = Contabilita Cantieri (Reparto)',
            'PRG = Progettazione e Pratiche Edilizie (Reparto)',
            'CGE.Pnn = Processo macro Contabilita Generale',
            'CGE.PRnn = Procedura operativa Contabilita Generale',
            'CCA.PRnn = Procedura operativa Contabilita Cantieri',
            'PRG.Pnn = Processo macro Progettazione Privata',
            'PRG.PRnn = Procedura operativa Progettazione Privata',
            'DIPENDENZE: indicare input precedente e output verso procedura successiva.',
        ]);
    }

    private function persistGeneratedOrgChart(
        Request $request,
        Project $project,
        array $generated,
        string $filename,
        string $defaultNotes,
        string $promptSent,
        string $sourceTag
    ): bool {
        $sanitizedSvg = $this->sanitizeSvg((string) $generated['svg']);
        if (! $sanitizedSvg) {
            return false;
        }

        $disk = Storage::disk('local');
        $generatedPath = 'org-charts/redrawn/generated-org-chart-'.$project->id.'-'.Str::random(8).'.svg';
        $disk->put($generatedPath, $sanitizedSvg);

        $notes = is_array($generated['notes'] ?? null) ? implode('; ', array_map('strval', $generated['notes'])) : null;

        $orgChart = $project->orgCharts()->create([
            'uploaded_by' => $request->user()?->id,
            'original_filename' => $filename,
            'storage_path' => $generatedPath,
            'redrawn_storage_path' => $generatedPath,
            'mime_type' => 'image/svg+xml',
            'notes' => $notes ?: $defaultNotes,
            'redraw_status' => 'ready',
            'redraw_error' => null,
            'redrawn_generated_at' => now(),
        ]);

        $this->syncOperatorsFromGemini($project, $orgChart, $generated);

        $payload = json_encode([
            'title' => $generated['title'] ?? 'Organigramma generato',
            'notes' => $generated['notes'] ?? [],
            'operators_count' => is_array($generated['operators'] ?? null) ? count($generated['operators']) : 0,
            'source' => $sourceTag,
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

        AiInteraction::query()->create([
            'tenant_id' => (string) ($project->tenant_id ?? 'default'),
            'project_id' => $project->id,
            'interaction_type' => 'custom',
            'prompt_sent' => $promptSent,
            'response_received' => is_string($payload) ? $payload : 'Risposta non serializzabile',
            'model_used' => (string) ($generated['_model'] ?? config('services.gemini.model', 'gemini-2.5-flash')),
        ]);

        return true;
    }

    private function syncOperatorsFromGemini(Project $project, ProjectOrgChart $orgChart, array $redraw): void
    {
        if (! $project->client) {
            return;
        }

        $operators = $redraw['operators'] ?? [];
        if (! is_array($operators)) {
            return;
        }

        foreach ($operators as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $fullName = trim((string) ($entry['full_name'] ?? ''));
            if ($fullName === '') {
                continue;
            }

            $role = trim((string) ($entry['role'] ?? ''));

            $existing = $project->client->operators()
                ->whereRaw('LOWER(full_name) = ?', [mb_strtolower($fullName)])
                ->first();

            if ($existing) {
                $department = trim((string) ($entry['department'] ?? ''));
                $updates = ['source_org_chart_id' => $orgChart->id];
                if ($existing->role === null && $role !== '') {
                    $updates['role'] = $role;
                }
                if ($existing->department === null && $department !== '') {
                    $updates['department'] = $department;
                }
                if (count($updates) > 1) {
                    $existing->update($updates);
                }

                continue;
            }

            $project->client->operators()->create([
                'source_org_chart_id' => $orgChart->id,
                'full_name' => $fullName,
                'role' => $role !== '' ? $role : null,
                'department' => trim((string) ($entry['department'] ?? '')) ?: null,
                'is_active' => true,
            ]);
        }
    }
}
