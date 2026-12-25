<?php

namespace App\Http\Controllers;

use App\Exceptions\DuplicateGrantProgramException;
use App\Http\Requests\SendProjectUpdateEmailRequest;
use App\Http\Requests\StoreProjectRequest;
use App\Http\Requests\UpdateProjectRequest;
use App\Jobs\AnalyzeClosedGrantPractice;
use App\Jobs\ProcessContractPlanUpload;
use App\Jobs\ProvisionDriveFolders;
use App\Mail\ProjectUpdateMail;
use App\Models\ActionPlan;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Project;
use App\Models\ProjectContractUpload;
use App\Models\ProjectEmailLog;
use App\Models\ProjectGrantChecklist;
use App\Models\User;
use App\Rules\FourDigitYear;
use App\Services\Drive\DriveFolderProvisioner;
use App\Services\Drive\GoogleDriveBrowser;
use App\Services\Drive\GoogleDriveUploader;
use App\Services\Gemini\GeminiContractPlannerService;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Monitoring\PlanVarianceService;
use App\Support\SafeFormulaValueBinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ProjectController extends Controller
{
    private const BOARD_FILTER_KEYS = ['responsible', 'role', 'priority', 'due_from', 'due_to', 'process_prefix', 'process_code', 'horizon'];

    public function __construct(private readonly GrantCatalogueService $catalogue) {}

    public function index(Request $request): Response
    {
        $projects = Project::query()
            ->visibleTo($request->user())
            ->with(['client:id,company_name', 'grantReference:id,name'])
            ->latest('id')
            ->paginate(10)
            ->through(fn (Project $project): array => [
                'id' => $project->id,
                'name' => $project->name,
                'cig_code' => $project->cig_code,
                'status' => $project->status,
                'current_phase' => $project->current_phase,
                'start_date' => optional($project->start_date)->format('Y-m-d'),
                'visura_sync_status' => $project->visura_sync_status,
                'grant_reference_name' => $project->grantReference?->name,
                'client' => $project->client ? [
                    'id' => $project->client->id,
                    'company_name' => $project->client->company_name,
                ] : null,
            ]);

        return Inertia::render('Projects/Index', [
            'projects' => $projects,
        ]);
    }

    public function create(Request $request): Response
    {
        // Le select mostrano solo clienti e progetti visibili all'utente:
        // altrimenti un editor potrebbe agganciare la commessa a un cliente
        // che non gli è assegnato semplicemente passandone l'ID.
        $preselectedClientId = (int) $request->integer('client_id');
        $clientExists = $preselectedClientId > 0
            ? Client::query()->visibleTo($request->user())->whereKey($preselectedClientId)->exists()
            : false;

        return Inertia::render('Projects/Form', [
            'project' => null,
            'mode' => 'create',
            'preselectedClientId' => $clientExists ? $preselectedClientId : null,
            'clients' => Client::query()->visibleTo($request->user())->orderBy('company_name')->get(['id', 'company_name']),
            'parentProjects' => Project::query()->visibleTo($request->user())->orderBy('name')->get(['id', 'name']),
            'grantReferences' => GrantProgram::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function store(StoreProjectRequest $request)
    {
        $payload = $request->validated();
        $payload['grant_reference_id'] = $this->resolveGrantReferenceId($payload, $request->user());

        $project = Project::create([
            ...$this->extractProjectPayload($payload),
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        $this->handleContractUpload($request, $project);

        ProvisionDriveFolders::queueFor(ProvisionDriveFolders::TARGET_PROJECT, $project->id);

        return redirect()
            ->route('projects.show', $project)
            ->with('success', 'Progetto creato con successo.');
    }

    public function browseDrive(Request $request, GoogleDriveBrowser $browser): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['nullable', 'in:folder,file'],
            'parent_id' => ['nullable', 'string', 'max:255'],
            'source' => ['nullable', 'in:my_drive,shared_with_me,shared_drives,computers'],
        ]);

        $items = $browser->browse(
            (string) ($validated['type'] ?? 'folder'),
            isset($validated['parent_id']) ? (string) $validated['parent_id'] : null,
            $request->user(),
            (string) ($validated['source'] ?? 'my_drive')
        );

        return response()->json([
            'items' => $items,
        ]);
    }

    public function show(Request $request, Project $project, PlanVarianceService $variance): Response
    {
        $this->authorize('view', $project);

        $project->load([
            'client:id,company_name,contact_email,notification_email',
            'grantReference:id,name,funding_entity,description,google_drive_folder_id,awarded_practice_drive_file_id,closed_practice_drive_file_id',
            'grantChecklists:id,project_id,document_name,description,status,due_date,delivered_at,google_drive_file_id,google_drive_file_url,notes',
            'timeEntries:id,project_id,hours',
            'actionPlans:id,project_id,parent_action_plan_id,source_contract_upload_id,title,description,status,responsible,role,priority,progress_percentage,due_date,expected_output,planned_days,contractual_scope,contractual_quote_item,is_generated_from_contract',
            'contractUploads:id,project_id,uploaded_by,original_filename,processing_status,extracted_json,suggested_changes_json,context_notes,processed_at,created_at',
        ]);

        $emailRecipient = $project->client?->notification_email ?: $project->client?->contact_email;
        $kpi = $this->buildProjectKpi($project);
        $latestGrantOutcomeAnalysis = $project->aiInteractions()
            ->where('interaction_type', 'custom')
            ->where('prompt_sent', 'like', 'Analisi pratica evasa%')
            ->latest('id')
            ->first();

        // Senza un bando sulla commessa vale quello della sua pratica, se la persona la vede.
        $draftsProgramId = $project->grant_reference_id
            ?? GrantApplication::query()->visibleTo($request->user())->where('project_id', $project->id)->latest('id')->value('grant_program_id');

        return Inertia::render('Projects/Show', [
            'draftsProgramId' => $draftsProgramId,
            'project' => [
                ...$project->only([
                    'id',
                    'name',
                    'cig_code',
                    'description',
                    'total_investment_amount',
                    'intervention_amount',
                    'final_reporting_due_date',
                    'status',
                    'current_phase',
                    'start_date',
                    'expected_end_date',
                    'actual_end_date',
                    'visura_sync_status',
                    'last_visura_synced_at',
                ]),
                'start_date' => optional($project->start_date)->format('Y-m-d'),
                'expected_end_date' => optional($project->expected_end_date)->format('Y-m-d'),
                'actual_end_date' => optional($project->actual_end_date)->format('Y-m-d'),
                'final_reporting_due_date' => optional($project->final_reporting_due_date)->format('Y-m-d'),
                'last_visura_synced_at' => optional($project->last_visura_synced_at)->format('Y-m-d H:i'),
                'client' => $project->client ? [
                    'id' => $project->client->id,
                    'company_name' => $project->client->company_name,
                    'contact_email' => $project->client->contact_email,
                    'notification_email' => $project->client->notification_email,
                ] : null,
                'grant_reference' => $project->grantReference ? $project->grantReference->only([
                    'id',
                    'name',
                    'funding_entity',
                    'description',
                    'google_drive_folder_id',
                    'awarded_practice_drive_file_id',
                    'closed_practice_drive_file_id',
                ]) : null,
                'grant_checklists' => $project->grantChecklists->map(fn (ProjectGrantChecklist $item): array => [
                    'id' => $item->id,
                    'document_name' => $item->document_name,
                    'description' => $item->description,
                    'status' => $item->status,
                    'due_date' => optional($item->due_date)->format('Y-m-d'),
                    'delivered_at' => optional($item->delivered_at)->format('Y-m-d'),
                    'google_drive_file_id' => $item->google_drive_file_id,
                    'google_drive_file_url' => $item->google_drive_file_url,
                    'notes' => $item->notes,
                ])->values(),
                'kpi' => $kpi,
                'email_recipient_default' => $emailRecipient,
                'email_logs' => $project->emailLogs()
                    ->latest('sent_at')
                    ->limit(15)
                    ->get()
                    ->map(fn (ProjectEmailLog $log): array => [
                        'id' => $log->id,
                        'recipient_email' => $log->recipient_email,
                        'cc_emails' => $log->cc_emails,
                        'subject' => $log->subject,
                        'report_scope' => $log->report_scope,
                        'has_csv_attachment' => $log->has_csv_attachment,
                        'has_xlsx_attachment' => $log->has_xlsx_attachment,
                        'sent_at' => optional($log->sent_at)->format('Y-m-d H:i'),
                    ])
                    ->values(),
                'contract_uploads' => $project->contractUploads
                    ->sortByDesc('id')
                    ->values()
                    ->map(fn (ProjectContractUpload $upload): array => [
                        'id' => $upload->id,
                        'original_filename' => $upload->original_filename,
                        'processing_status' => $upload->processing_status,
                        'processed_at' => optional($upload->processed_at)->format('Y-m-d H:i'),
                        'created_at' => optional($upload->created_at)->format('Y-m-d H:i'),
                        'context_notes' => $upload->context_notes,
                        'processing_message' => (string) data_get($upload->extracted_json, 'error_message', ''),
                        'suggested_changes' => $upload->suggested_changes_json['suggestions'] ?? [],
                    ]),
                'generated_contract_actions' => $project->actionPlans
                    ->where('is_generated_from_contract', true)
                    ->whereNull('parent_action_plan_id')
                    ->values()
                    ->map(fn (ActionPlan $action): array => [
                        'id' => $action->id,
                        'source_contract_upload_id' => $action->source_contract_upload_id,
                        'title' => $action->title,
                        'description' => $action->description,
                        'expected_output' => $action->expected_output,
                        'planned_days' => $action->planned_days,
                        'contractual_scope' => $action->contractual_scope,
                        'contractual_quote_item' => $action->contractual_quote_item,
                        'status' => $action->status,
                        'progress_percentage' => $action->progress_percentage,
                        'due_date' => optional($action->due_date)->format('Y-m-d'),
                        'suggested_change' => $this->resolveSuggestionForAction(
                            $action->title,
                            $project->contractUploads
                        ),
                    ]),
                'contract_execution_overview' => $this->buildContractExecutionOverview($project),
                'grant_outcome_analysis' => $latestGrantOutcomeAnalysis ? [
                    'created_at' => optional($latestGrantOutcomeAnalysis->created_at)->format('Y-m-d H:i'),
                    'response_received' => (string) ($latestGrantOutcomeAnalysis->response_received ?? ''),
                ] : null,
                'grant_practice_analysis_status' => (string) ($project->grant_practice_analysis_status ?? 'idle'),
                'grant_practice_analysis_error' => (string) ($project->grant_practice_analysis_error ?? ''),
                'grant_practice_analysis_completed_at' => optional($project->grant_practice_analysis_completed_at)->format('Y-m-d H:i'),
            ],

            /*
             * Ore lavorate e confronto con le giornate previste.
             *
             * I numeri arrivano da PlanVarianceService, che li calcola in modo
             * deterministico: non e' un calcolo che si rifa' a video, perche'
             * la stessa domanda la fa anche l'assistente AI e le due risposte
             * devono coincidere.
             */
            'timeEntries' => $variance->timeEntriesFor($project),
            'hoursByAction' => $variance->hoursByAction($project),
            'actionsVariance' => $variance->actions($project),
            'actionOptions' => $project->actionPlans
                ->reject(fn (ActionPlan $action): bool => $action->status === ActionPlan::STATUS_CANCELLED)
                ->map(fn (ActionPlan $action): array => [
                    'id' => $action->id,
                    'title' => $action->title,
                    'planned_days' => $action->planned_days === null ? null : (float) $action->planned_days,
                ])
                ->values()
                ->all(),

            'can' => [
                'manage' => (bool) $request->user()?->can('update', $project),
            ],
        ]);
    }

    public function uploadContractPlan(Request $request, Project $project)
    {
        // Il caricamento innesca un job che manda il documento a Gemini.
        $this->authorize('runAi', $project);

        $validated = $request->validate([
            'document' => ['required', 'file', 'mimes:pdf,doc,docx,txt', 'max:20480'],
            'context_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $file = $validated['document'];
        $path = $file->store('contract-plans', 'local');

        $upload = $project->contractUploads()->create([
            'uploaded_by' => $request->user()?->id,
            'original_filename' => $file->getClientOriginalName(),
            'storage_path' => $path,
            'mime_type' => $file->getMimeType(),
            'processing_status' => 'queued',
            'context_notes' => $validated['context_notes'] ?? null,
        ]);

        dispatch((new ProcessContractPlanUpload($upload->id))->conAiDiChiLoChiede());

        return back()->with('success', 'Preventivo/contratto caricato. Gemini sta generando automaticamente le azioni.');
    }

    public function generateContractSuggestions(
        Request $request,
        Project $project,
        ProjectContractUpload $contractUpload,
        GeminiContractPlannerService $planner
    ) {
        $this->authorize('runAi', $project);
        abort_if($contractUpload->project_id !== $project->id, 404);

        $validated = $request->validate([
            'context_notes' => ['required', 'string', 'max:2000'],
        ]);

        $tasks = $project->actionPlans()
            ->where('source_contract_upload_id', $contractUpload->id)
            ->where('is_generated_from_contract', true)
            ->whereNull('parent_action_plan_id')
            ->get([
                'id',
                'title',
                'description',
                'expected_output',
                'planned_days',
                'contractual_scope',
                'contractual_quote_item',
            ])
            ->map(fn (ActionPlan $task): array => [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'expected_output' => $task->expected_output,
                'planned_days' => $task->planned_days,
                'scope' => $task->contractual_scope,
                'quote_item' => $task->contractual_quote_item,
            ])
            ->values()
            ->all();

        $suggestions = $planner->forProject($project)
            ->suggestTaskAdjustments($validated['context_notes'], $tasks);
        if (! is_array($suggestions)) {
            return back()->with('error', 'Gemini non ha prodotto suggerimenti validi, riprova.');
        }

        $contractUpload->update([
            'context_notes' => $validated['context_notes'],
            'suggested_changes_json' => $suggestions,
        ]);

        return back()->with('success', 'Suggerimenti AI aggiornati. Verificali nelle schede azione.');
    }

    public function analyzeClosedPractice(
        Request $request,
        Project $project
    ) {
        $this->authorize('runAi', $project);

        $validated = $request->validate([
            'context_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $closedFileId = trim((string) ($project->grantReference?->closed_practice_drive_file_id ?? ''));
        if ($closedFileId === '') {
            return back()->with('error', 'File ID pratica evasa non configurato nel bando associato.');
        }

        $project->update([
            'grant_practice_analysis_status' => 'queued',
            'grant_practice_analysis_error' => null,
        ]);
        dispatch((new AnalyzeClosedGrantPractice($project->id, (string) ($validated['context_notes'] ?? '')))->conAiDiChiLoChiede());

        return back()->with('success', 'Analisi pratica evasa accodata. Attendi completamento automatico (refresh ogni 5 secondi).');
    }

    public function deleteContractUpload(Request $request, Project $project, ProjectContractUpload $contractUpload)
    {
        $this->authorize('update', $project);

        abort_if($contractUpload->project_id !== $project->id, 404);

        if (is_string($contractUpload->storage_path) && $contractUpload->storage_path !== '') {
            $disk = Storage::disk('local');
            if ($disk->exists($contractUpload->storage_path)) {
                $disk->delete($contractUpload->storage_path);
            }
        }

        $project->actionPlans()
            ->where('source_contract_upload_id', $contractUpload->id)
            ->delete();

        $contractUpload->delete();

        return back()->with('success', 'File preventivo/contratto eliminato con successo.');
    }

    public function sendUpdateEmail(SendProjectUpdateEmailRequest $request, Project $project)
    {
        $project->load([
            'client:id,company_name,contact_email,notification_email',
            'timeEntries:id,project_id,hours',
            'actionPlans:id,project_id,title,status,responsible,role,priority,progress_percentage,due_date',
        ]);

        if (! $project->client) {
            return back()->with('error', 'Impossibile inviare email: cliente non associato al progetto.');
        }

        $validated = $request->validated();
        $scope = $validated['report_scope'];
        $kpi = $this->buildProjectKpi($project);
        $details = $scope === 'detail' ? $this->buildDetailedLines($project) : [];
        $ccEmails = $this->parseCcEmails((string) ($validated['cc_emails'] ?? ''));
        $attachments = $this->buildProjectReportAttachments(
            $project,
            (bool) ($validated['attach_csv'] ?? false),
            (bool) ($validated['attach_xlsx'] ?? false)
        );

        $payload = [
            'subject' => $validated['subject'] ?: sprintf(
                'Aggiornamento progetto %s - %s',
                $project->name,
                now()->format('d/m/Y')
            ),
            'intro' => $scope === 'detail'
                ? 'Di seguito trovi il report di dettaglio con stato di avanzamento e attivita operative.'
                : 'Di seguito trovi un aggiornamento sintetico sullo stato di avanzamento del progetto.',
            'project_name' => $project->name,
            'client_name' => $project->client->company_name,
            'current_phase' => $project->current_phase,
            'status' => $project->status,
            'kpi' => $kpi,
            'details' => $details,
            'custom_message' => $validated['message'] ?? '',
            'attachments' => $attachments,
        ];

        $mailer = Mail::to($validated['recipient_email']);
        if ($ccEmails !== []) {
            $mailer->cc($ccEmails);
        }
        $mailer->send(new ProjectUpdateMail($payload));

        $project->emailLogs()->create([
            'sent_by' => $request->user()?->id,
            'recipient_email' => $validated['recipient_email'],
            'cc_emails' => $ccEmails === [] ? null : implode(', ', $ccEmails),
            'subject' => $payload['subject'],
            'report_scope' => $scope,
            'has_csv_attachment' => isset($attachments['csv']),
            'has_xlsx_attachment' => isset($attachments['xlsx']),
            'sent_at' => now(),
            'notes' => $validated['message'] ?? null,
        ]);

        return back()->with('success', 'Email di aggiornamento inviata con successo.');
    }

    public function actionsBoard(Project $project): Response
    {
        $this->authorize('view', $project);

        $boardFilters = $this->resolveBoardFilters(request());

        $project->load([
            'client:id,company_name',
            'client.operators:id,client_id,full_name,role,department,is_active',
            'actionPlans:id,project_id,title,description,responsible,role,priority,status,progress_percentage,due_date,completed_date,expected_output,planned_days,contractual_scope,contractual_quote_item,created_at',
        ]);

        $actions = $project->actionPlans
            ->sortBy([
                ['priority', 'desc'],
                ['due_date', 'asc'],
                ['created_at', 'desc'],
            ])
            ->values()
            ->map(fn (ActionPlan $action): array => [
                'id' => $action->id,
                'title' => $action->title,
                'description' => $action->description,
                'expected_output' => $action->expected_output,
                'planned_days' => $action->planned_days,
                'contractual_scope' => $action->contractual_scope,
                'contractual_quote_item' => $action->contractual_quote_item,
                'responsible' => $action->responsible,
                'role' => $action->role,
                'priority' => $action->priority,
                'status' => $action->status,
                'progress_percentage' => $action->progress_percentage,
                'due_date' => optional($action->due_date)->format('Y-m-d'),
                'completed_date' => optional($action->completed_date)->format('Y-m-d'),
            ]);

        $kpi = [
            'total' => $actions->count(),
            'todo' => $actions->where('status', 'planned')->count(),
            'in_progress' => $actions->where('status', 'in_progress')->count(),
            'completed' => $actions->where('status', 'completed')->count(),
            'critical' => $actions->where('priority', 'critical')->count(),
            'overdue' => $actions->filter(function (array $action): bool {
                return in_array($action['status'], ['planned', 'in_progress'], true)
                    && ! empty($action['due_date'])
                    && $action['due_date'] < now()->format('Y-m-d');
            })->count(),
        ];

        return Inertia::render('Projects/ActionsBoard', [
            'project' => [
                'id' => $project->id,
                'name' => $project->name,
                'client_name' => $project->client?->company_name,
                'current_phase' => $project->current_phase,
                'status' => $project->status,
            ],
            'actions' => $actions,
            'kpi' => $kpi,
            'boardFilters' => $boardFilters,
            'operators' => $project->client
                ? $project->client->operators
                    ->sortBy('full_name')
                    ->values()
                    ->map(fn ($operator): array => [
                        'id' => $operator->id,
                        'full_name' => $operator->full_name,
                        'role' => $operator->role,
                        'department' => $operator->department,
                        'is_active' => (bool) $operator->is_active,
                    ])
                : [],
        ]);
    }

    public function storeAction(Request $request, Project $project)
    {
        $this->authorize('update', $project);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'responsible' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'max:255'],
            'priority' => ['required', 'in:low,medium,high,critical'],
            'status' => ['required', 'in:planned,in_progress,completed,cancelled'],
            'progress_percentage' => ['nullable', 'integer', 'min:0', 'max:100'],
            'due_date' => ['nullable', 'date', new FourDigitYear],
        ]);

        if ($validated['status'] === 'completed') {
            $validated['completed_date'] = now()->toDateString();
            $validated['progress_percentage'] = 100;
        }

        $project->actionPlans()->create($validated);

        return back()->with('success', 'Azione aggiunta in board.');
    }

    public function updateAction(Request $request, Project $project, ActionPlan $actionPlan)
    {
        $this->authorize('update', $project);

        abort_if($actionPlan->project_id !== $project->id, 404);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'responsible' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'max:255'],
            'priority' => ['required', 'in:low,medium,high,critical'],
            'status' => ['required', 'in:planned,in_progress,completed,cancelled'],
            'progress_percentage' => ['required', 'integer', 'min:0', 'max:100'],
            'due_date' => ['nullable', 'date', new FourDigitYear],
            'completed_date' => ['nullable', 'date', new FourDigitYear],
        ]);

        if ($validated['status'] === 'completed' && empty($validated['completed_date'])) {
            $validated['completed_date'] = now()->toDateString();
            $validated['progress_percentage'] = 100;
        }

        if ($validated['status'] !== 'completed') {
            $validated['completed_date'] = null;
        }

        $actionPlan->update($validated);

        return back()->with('success', 'Azione aggiornata.');
    }

    public function destroyAction(Project $project, ActionPlan $actionPlan)
    {
        $this->authorize('update', $project);

        abort_if($actionPlan->project_id !== $project->id, 404);
        $actionPlan->delete();

        return back()->with('success', 'Azione eliminata dalla board.');
    }

    public function bulkUpdateActions(Request $request, Project $project)
    {
        $this->authorize('update', $project);

        $validated = $request->validate([
            'action_ids' => ['required', 'array', 'min:1'],
            'action_ids.*' => ['integer'],
            'status' => ['nullable', 'in:planned,in_progress,completed,cancelled'],
            'priority' => ['nullable', 'in:low,medium,high,critical'],
            'responsible' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'max:255'],
            'due_date' => ['nullable', 'date', new FourDigitYear],
        ]);

        $updates = collect($validated)
            ->only(['status', 'priority', 'responsible', 'role', 'due_date'])
            ->filter(fn ($value) => $value !== null)
            ->all();

        if ($updates === []) {
            return back()->with('error', 'Nessun campo da aggiornare nella modifica massiva.');
        }

        if (($updates['status'] ?? null) === 'completed') {
            $updates['progress_percentage'] = 100;
            $updates['completed_date'] = now()->toDateString();
        }

        $project->actionPlans()
            ->whereIn('id', $validated['action_ids'])
            ->update($updates);

        return back()->with('success', 'Azioni selezionate aggiornate.');
    }

    public function saveActionsBoardPreset(Request $request, Project $project)
    {
        $this->authorize('view', $project);

        $validated = $request->validate([
            'responsible' => ['nullable', 'string', 'max:255'],
            'role' => ['nullable', 'string', 'max:255'],
            'priority' => ['nullable', 'in:low,medium,high,critical'],
            'due_from' => ['nullable', 'date', new FourDigitYear],
            'due_to' => ['nullable', 'date', new FourDigitYear],
            'process_prefix' => ['nullable', 'string', 'max:10'],
            'process_code' => ['nullable', 'string', 'max:30'],
            'horizon' => ['nullable', 'in:immediate,short,medium,structural'],
        ]);

        $request->user()->forceFill([
            'actions_board_filters_preset' => $this->normalizeBoardFilters($validated),
        ])->save();

        return back()->with('success', 'Preset filtri board salvato.');
    }

    public function applyActionsBoardPreset(Request $request, Project $project)
    {
        $this->authorize('view', $project);

        $preset = $request->user()?->actions_board_filters_preset;
        $query = $this->normalizeBoardFilters(is_array($preset) ? $preset : []);

        return redirect()
            ->route('projects.actions-board', ['project' => $project->id, ...$query])
            ->with('success', 'Preset filtri board caricato.');
    }

    public function edit(Request $request, Project $project): Response
    {
        $this->authorize('update', $project);

        $project->load('grantReference:id,funding_entity,description,google_drive_folder_id,awarded_practice_drive_file_id,closed_practice_drive_file_id');
        $grantReference = $project->grantReference;
        $latestContractUpload = $project->contractUploads()
            ->latest('id')
            ->first(['id', 'original_filename', 'processing_status', 'created_at']);

        return Inertia::render('Projects/Form', [
            'project' => [
                ...$project->only([
                    'id',
                    'client_id',
                    'parent_project_id',
                    'grant_reference_id',
                    'name',
                    'cig_code',
                    'description',
                    'total_investment_amount',
                    'intervention_amount',
                    'final_reporting_due_date',
                    'status',
                    'current_phase',
                ]),
                'start_date' => optional($project->start_date)->format('Y-m-d'),
                'expected_end_date' => optional($project->expected_end_date)->format('Y-m-d'),
                'actual_end_date' => optional($project->actual_end_date)->format('Y-m-d'),
                'new_grant_funding_entity' => (string) ($grantReference?->funding_entity ?? ''),
                'new_grant_description' => (string) ($grantReference?->description ?? ''),
                'new_grant_drive_folder_id' => (string) ($grantReference?->google_drive_folder_id ?? ''),
                'new_grant_awarded_file_id' => (string) ($grantReference?->awarded_practice_drive_file_id ?? ''),
                'new_grant_closed_file_id' => (string) ($grantReference?->closed_practice_drive_file_id ?? ''),
                'latest_contract_upload' => $latestContractUpload ? [
                    'id' => $latestContractUpload->id,
                    'original_filename' => $latestContractUpload->original_filename,
                    'processing_status' => $latestContractUpload->processing_status,
                    'created_at' => optional($latestContractUpload->created_at)->format('Y-m-d H:i'),
                ] : null,
            ],
            'mode' => 'edit',
            'clients' => Client::query()->visibleTo($request->user())->orderBy('company_name')->get(['id', 'company_name']),
            'parentProjects' => Project::query()
                ->visibleTo($request->user())
                ->where('id', '!=', $project->id)
                ->orderBy('name')
                ->get(['id', 'name']),
            'grantReferences' => GrantProgram::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name']),
        ]);
    }

    public function update(UpdateProjectRequest $request, Project $project)
    {
        $payload = $request->validated();
        $payload['grant_reference_id'] = $this->resolveGrantReferenceId($payload, $request->user());

        $project->update([
            ...$this->extractProjectPayload($payload),
            'updated_by' => $request->user()->id,
        ]);
        $this->handleContractUpload($request, $project);

        return redirect()
            ->route('projects.show', $project)
            ->with('success', 'Progetto aggiornato con successo.');
    }

    public function destroy(Request $request, Project $project)
    {
        $this->authorize('update', $project);

        $project->delete();

        return redirect()
            ->route('projects.index')
            ->with('success', 'Progetto eliminato con successo.');
    }

    public function storeGrantChecklist(Request $request, Project $project)
    {
        $this->authorize('update', $project);

        $validated = $request->validate([
            'document_name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'status' => ['nullable', 'in:todo,in_progress,done'],
            'due_date' => ['nullable', 'date', new FourDigitYear],
            'delivered_at' => ['nullable', 'date', new FourDigitYear],
            'google_drive_file_id' => ['nullable', 'string', 'max:255'],
            'google_drive_file_url' => ['nullable', 'url', 'max:2048'],
            'notes' => ['nullable', 'string'],
        ]);

        $project->grantChecklists()->create($validated);

        return back()->with('success', 'Documento checklist aggiunto.');
    }

    public function updateGrantChecklist(Request $request, Project $project, ProjectGrantChecklist $checklist)
    {
        $this->authorize('update', $project);

        abort_if($checklist->project_id !== $project->id, 404);

        $validated = $request->validate([
            'document_name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'status' => ['required', 'in:todo,in_progress,done'],
            'due_date' => ['nullable', 'date', new FourDigitYear],
            'delivered_at' => ['nullable', 'date', new FourDigitYear],
            'google_drive_file_id' => ['nullable', 'string', 'max:255'],
            'google_drive_file_url' => ['nullable', 'url', 'max:2048'],
            'notes' => ['nullable', 'string'],
        ]);

        $checklist->update($validated);

        return back()->with('success', 'Documento checklist aggiornato.');
    }

    public function deleteGrantChecklist(Request $request, Project $project, ProjectGrantChecklist $checklist)
    {
        $this->authorize('update', $project);

        abort_if($checklist->project_id !== $project->id, 404);
        $checklist->delete();

        return back()->with('success', 'Documento checklist eliminato.');
    }

    public function uploadGrantChecklistFile(
        Request $request,
        Project $project,
        ProjectGrantChecklist $checklist,
        GoogleDriveUploader $uploader,
        DriveFolderProvisioner $drive
    ) {
        abort_if($checklist->project_id !== $project->id, 404);

        if (! $drive->allowsClientDocuments()) {
            return back()->with('error', DriveFolderProvisioner::CLIENTS_OFF);
        }

        $validated = $request->validate([
            'document' => ['required', 'file', 'max:20480'],
        ]);

        $folderId = $project->grantReference?->google_drive_folder_id;
        if (! is_string($folderId) || $folderId === '') {
            return back()->with('error', 'Folder Google Drive del bando non configurato.');
        }

        $uploaded = $uploader->uploadToFolder($folderId, $validated['document']);
        if (! $uploaded) {
            return back()->with('error', 'Upload su Google Drive non riuscito.');
        }

        $checklist->update([
            'google_drive_file_id' => $uploaded['id'] ?? null,
            'google_drive_file_url' => $uploaded['webViewLink'] ?? null,
        ]);

        return back()->with('success', 'File caricato su Google Drive e collegato alla checklist.');
    }

    private function buildProjectKpi(Project $project): array
    {
        $actionsTotal = $project->actionPlans->count();
        $actionsCompleted = $project->actionPlans->where('status', 'completed')->count();

        $phaseMap = [
            'ascolto' => 25,
            'analisi' => 50,
            'azioni' => 75,
            'assistenza' => 100,
        ];

        $phaseProgress = $phaseMap[$project->current_phase] ?? 0;
        $actionsProgress = $actionsTotal > 0 ? (int) round(($actionsCompleted / $actionsTotal) * 100) : 0;
        $progressPercentage = (int) round(($phaseProgress * 0.7) + ($actionsProgress * 0.3));

        return [
            'total_hours' => round((float) $project->timeEntries->sum('hours'), 2),
            'actions_total' => $actionsTotal,
            'actions_completed' => $actionsCompleted,
            'progress_percentage' => min(100, $progressPercentage),
        ];
    }

    private function buildDetailedLines(Project $project): array
    {
        $openActions = $project->actionPlans
            ->where('status', '!=', 'completed')
            ->take(5)
            ->map(function ($plan): string {
                $owner = $plan->responsible ? " - responsabile: {$plan->responsible}" : '';
                $title = $plan->title ?: 'Azione senza titolo';

                return "{$title}{$owner}";
            })
            ->values()
            ->all();

        if ($openActions === []) {
            return ['Nessuna azione aperta al momento.'];
        }

        return $openActions;
    }

    private function resolveGrantReferenceId(array $payload, User $actor): ?int
    {
        $existingGrantReferenceId = isset($payload['grant_reference_id']) ? (int) $payload['grant_reference_id'] : null;
        $newName = trim((string) ($payload['new_grant_reference_name'] ?? ''));

        // Il catalogo bandi lo scrive solo chi amministra (GrantProgramPolicy).
        // Chi non è autorizzato collega il bando scelto senza toccarne i dati.
        $puoScrivereCatalogo = $actor->can('create', GrantProgram::class);

        if ($newName === '') {
            // Se e' selezionato un bando esistente e sono stati compilati campi dettagli, aggiorna il bando.
            if ($puoScrivereCatalogo && $existingGrantReferenceId !== null && $existingGrantReferenceId > 0) {
                $grant = GrantProgram::query()->find($existingGrantReferenceId);
                if ($grant && $actor->can('update', $grant)) {
                    $updates = array_filter([
                        'funding_entity' => $payload['new_grant_funding_entity'] ?? null,
                        'description' => $payload['new_grant_description'] ?? null,
                        'google_drive_folder_id' => $payload['new_grant_drive_folder_id'] ?? null,
                        'awarded_practice_drive_file_id' => $payload['new_grant_awarded_file_id'] ?? null,
                        'closed_practice_drive_file_id' => $payload['new_grant_closed_file_id'] ?? null,
                    ], fn ($value) => $value !== null && trim((string) $value) !== '');

                    if ($updates !== []) {
                        $this->catalogue->update($grant, $updates, $actor);
                    }
                }
            }

            return $existingGrantReferenceId;
        }

        // Creare un bando nuovo è atto da amministratore: chi non lo è resta
        // con il bando già selezionato (o nessuno).
        if (! $puoScrivereCatalogo) {
            return $existingGrantReferenceId;
        }

        try {
            $grant = $this->catalogue->create([
                'name' => $newName,
                'funding_entity' => $payload['new_grant_funding_entity'] ?? null,
                'description' => $payload['new_grant_description'] ?? null,
                'google_drive_folder_id' => $payload['new_grant_drive_folder_id'] ?? null,
                'awarded_practice_drive_file_id' => $payload['new_grant_awarded_file_id'] ?? null,
                'closed_practice_drive_file_id' => $payload['new_grant_closed_file_id'] ?? null,
                'is_active' => true,
            ], $actor);
        } catch (DuplicateGrantProgramException $e) {
            throw ValidationException::withMessages([
                'new_grant_reference_name' => $e->getMessage().' Sceglilo dall\'elenco, oppure scrivi un nome che li distingua.',
            ]);
        }

        return $grant->id;
    }

    private function extractProjectPayload(array $payload): array
    {
        unset(
            $payload['new_grant_reference_name'],
            $payload['new_grant_funding_entity'],
            $payload['new_grant_description'],
            $payload['new_grant_drive_folder_id'],
            $payload['new_grant_awarded_file_id'],
            $payload['new_grant_closed_file_id'],
            $payload['contract_document'],
            $payload['contract_context_notes'],
        );

        return $payload;
    }

    private function handleContractUpload(Request $request, Project $project): void
    {
        if (! $request->hasFile('contract_document')) {
            return;
        }

        $file = $request->file('contract_document');
        if (! $file) {
            return;
        }

        $path = $file->store('contract-plans', 'local');
        $upload = $project->contractUploads()->create([
            'uploaded_by' => $request->user()?->id,
            'original_filename' => $file->getClientOriginalName(),
            'storage_path' => $path,
            'mime_type' => $file->getMimeType(),
            'processing_status' => 'queued',
            'context_notes' => (string) ($request->input('contract_context_notes') ?? ''),
        ]);

        dispatch((new ProcessContractPlanUpload($upload->id))->conAiDiChiLoChiede());
    }

    private function parseCcEmails(string $raw): array
    {
        return collect(explode(',', $raw))
            ->map(fn (string $email): string => trim($email))
            ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }

    private function buildProjectReportAttachments(Project $project, bool $attachCsv, bool $attachXlsx): array
    {
        $rows = $project->actionPlans
            ->map(fn (ActionPlan $action): array => [
                $action->title,
                $action->responsible,
                $action->role,
                $action->status,
                $action->priority,
                $action->progress_percentage,
                optional($action->due_date)->format('Y-m-d'),
            ])
            ->values();

        $attachments = [];

        if ($attachCsv) {
            $stream = fopen('php://temp', 'w+');
            fputcsv($stream, ['Titolo', 'Responsabile', 'Ruolo', 'Stato', 'Priorita', 'Avanzamento %', 'Scadenza']);
            foreach ($rows as $row) {
                // Titolo e responsabile sono testo inserito: niente formule nel CSV.
                fputcsv($stream, array_map([SafeFormulaValueBinder::class, 'forCsv'], $row));
            }
            rewind($stream);
            $attachments['csv'] = [
                'name' => 'report_progetto_'.$project->id.'.csv',
                'content' => stream_get_contents($stream),
            ];
            fclose($stream);
        }

        if ($attachXlsx) {
            Cell::setValueBinder(new SafeFormulaValueBinder);

            try {
                $spreadsheet = new Spreadsheet;
                $sheet = $spreadsheet->getActiveSheet();
                $sheet->fromArray([
                    ['Titolo', 'Responsabile', 'Ruolo', 'Stato', 'Priorita', 'Avanzamento %', 'Scadenza'],
                ], null, 'A1');

                $line = 2;
                foreach ($rows as $row) {
                    $sheet->fromArray([$row], null, 'A'.$line);
                    $line++;
                }

                $writer = new Xlsx($spreadsheet);
                ob_start();
                $writer->save('php://output');
                $content = (string) ob_get_clean();
            } finally {
                // Binder statico e globale: ripristinato comunque, anche se la
                // scrittura lancia, per non lasciarlo attivo nel worker.
                Cell::setValueBinder(new DefaultValueBinder);
            }

            $attachments['xlsx'] = [
                'name' => 'report_progetto_'.$project->id.'.xlsx',
                'content' => $content,
            ];
        }

        return $attachments;
    }

    private function resolveBoardFilters(Request $request): array
    {
        $raw = $this->normalizeBoardFilters([
            'responsible' => (string) $request->string('responsible'),
            'role' => (string) $request->string('role'),
            'priority' => (string) $request->string('priority'),
            'due_from' => (string) $request->string('due_from'),
            'due_to' => (string) $request->string('due_to'),
            'process_prefix' => (string) $request->string('process_prefix'),
            'process_code' => (string) $request->string('process_code'),
            'horizon' => (string) $request->string('horizon'),
        ]);

        $hasExplicit = collect(self::BOARD_FILTER_KEYS)->contains(
            fn (string $key): bool => $request->filled($key)
        );

        if (! $hasExplicit) {
            $preset = $request->user()?->actions_board_filters_preset;
            if (is_array($preset)) {
                $raw = array_merge($raw, $this->normalizeBoardFilters($preset));
            }
        }

        return $raw;
    }

    private function normalizeBoardFilters(array $filters): array
    {
        return [
            'responsible' => (string) ($filters['responsible'] ?? ''),
            'role' => (string) ($filters['role'] ?? ''),
            'priority' => (string) ($filters['priority'] ?? ''),
            'due_from' => (string) ($filters['due_from'] ?? ''),
            'due_to' => (string) ($filters['due_to'] ?? ''),
            'process_prefix' => strtoupper((string) ($filters['process_prefix'] ?? '')),
            'process_code' => strtoupper((string) ($filters['process_code'] ?? '')),
            'horizon' => (string) ($filters['horizon'] ?? ''),
        ];
    }

    private function buildContractExecutionOverview(Project $project): array
    {
        $actions = $project->actionPlans
            ->where('is_generated_from_contract', true)
            ->whereNull('parent_action_plan_id')
            ->values();

        $total = $actions->count();
        $completed = $actions->where('status', 'completed')->count();
        $inProgress = $actions->where('status', 'in_progress')->count();
        $planned = $actions->where('status', 'planned')->count();
        $overdue = $actions->filter(function (ActionPlan $action): bool {
            return in_array($action->status, ['planned', 'in_progress'], true)
                && $action->due_date !== null
                && $action->due_date->format('Y-m-d') < now()->format('Y-m-d');
        })->count();

        $avgProgress = $total > 0
            ? (int) round((float) $actions->avg('progress_percentage'))
            : 0;

        return [
            'total' => $total,
            'completed' => $completed,
            'in_progress' => $inProgress,
            'planned' => $planned,
            'overdue' => $overdue,
            'avg_progress' => $avgProgress,
        ];
    }

    private function resolveSuggestionForAction(string $actionTitle, $uploads): ?array
    {
        foreach ($uploads as $upload) {
            $suggestions = $upload->suggested_changes_json['suggestions'] ?? [];
            if (! is_array($suggestions)) {
                continue;
            }

            foreach ($suggestions as $suggestion) {
                if (! is_array($suggestion)) {
                    continue;
                }

                $taskTitle = (string) ($suggestion['task_title'] ?? '');
                if (trim(mb_strtolower($taskTitle)) === trim(mb_strtolower($actionTitle))) {
                    return [
                        'suggested_title' => (string) ($suggestion['suggested_title'] ?? ''),
                        'suggested_description' => (string) ($suggestion['suggested_description'] ?? ''),
                        'reason' => (string) ($suggestion['reason'] ?? ''),
                    ];
                }
            }
        }

        return null;
    }
}
