<?php

namespace App\Http\Controllers;

use App\Enums\ClientNotice;
use App\Enums\GrantApplicationStatus;
use App\Enums\GrantDeadlineType;
use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\UserRole;
use App\Http\Requests\StoreGrantApplicationRequest;
use App\Http\Requests\TransitionGrantApplicationRequest;
use App\Http\Requests\UpdateGrantApplicationRequest;
use App\Models\Client;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\GrantApplicationDocument;
use App\Models\GrantDocumentChange;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\GrantRule;
use App\Models\GrantRuleOverride;
use App\Models\Project;
use App\Models\User;
use App\Rules\InOwnCatalogue;
use App\Services\Documents\ClientDocumentService;
use App\Services\Grants\CompassService;
use App\Services\Grants\Documents\ArchiveLinker;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\GrantApplicationStateMachine;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Grants\GrantPhaseService;
use App\Services\Grants\GrantProgramDates;
use App\Services\Grants\GrantRuleOverrideService;
use App\Services\Grants\Reading\ReadingEvidence;
use App\Services\Grants\Validation\GrantValidationService;
use App\Services\Work\WorkAssignmentAlerts;
use App\Services\Work\WorkItemService;
use App\Services\Work\WorkloadService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Pratiche di finanza agevolata.
 *
 * Controller sottile. La visibilità per cliente è garantita a due livelli: il
 * middleware `resource.access` sulle rotte con {grantApplication}, e lo scope
 * `visibleTo` su ogni elenco. Il doppio controllo è voluto: un elenco non
 * passa dal middleware, perché non ha un id nell'URL.
 */
class GrantApplicationController extends Controller
{
    public function __construct(
        private readonly GrantApplicationService $applications,
        private readonly GrantApplicationStateMachine $stateMachine,
        private readonly WorkloadService $workload,
        private readonly WorkItemService $workItems,
        private readonly GrantProgramDates $programDates,
        private readonly GrantCatalogueService $catalogue,
        private readonly CompassService $compass,
        private readonly GrantRuleOverrideService $ruleOverrides,
        private readonly GrantPhaseService $phases,
        private readonly ClientDocumentService $clientDocuments,
        private readonly ArchiveLinker $archive,
        private readonly ReadingEvidence $evidence,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', GrantApplication::class);

        $user = $request->user();

        $filters = $this->normalizeFilters($request->query());

        $applications = GrantApplication::query()
            ->visibleTo($user)
            ->with(['client:id,company_name', 'program:id,name,funding_entity', 'owner:id,name'])
            ->when($filters['search'] !== '', fn ($query) => $query->where(function ($inner) use ($filters): void {
                $search = $filters['search'];
                $inner->where('code', 'like', "%{$search}%")
                    ->orWhere('cup', 'like', "%{$search}%")
                    ->orWhere('protocol_number', 'like', "%{$search}%");
            }))
            ->when(
                GrantApplicationStatus::tryFrom($filters['status']) !== null,
                fn ($query) => $query->where('status', $filters['status'])
            )
            ->when($filters['client_id'] > 0, fn ($query) => $query->where('client_id', $filters['client_id']))
            ->when($filters['program_id'] > 0, fn ($query) => $query->where('grant_program_id', $filters['program_id']))
            /*
             * Responsabile.
             *
             * Zero non vuol dire «qualsiasi»: la stringa `nessuno` filtra le
             * pratiche SENZA responsabile, che e' la domanda piu' utile delle
             * due (a chi le assegno?). Un filtro numerico da solo non
             * permetterebbe di esprimerla.
             */
            ->when(
                $filters['owner_id'] === 'nessuno',
                fn ($query) => $query->whereNull('owner_user_id')
            )
            ->when(
                is_numeric($filters['owner_id']) && (int) $filters['owner_id'] > 0,
                fn ($query) => $query->where('owner_user_id', (int) $filters['owner_id'])
            )
            /*
             * Scadenza entro N giorni.
             *
             * Guarda le tre date di scadenza della pratica, non una sola: una
             * pratica con il SAL fra dieci giorni e il rendiconto fra un anno
             * deve comparire, e filtrare solo sul rendiconto la nasconderebbe.
             */
            ->when($filters['due_within'] > 0, function ($query) use ($filters): void {
                $limit = now()->addDays($filters['due_within'])->toDateString();

                $query->where(function ($inner) use ($limit): void {
                    foreach (['investment_end_date', 'interim_report_due_date', 'final_reporting_due_date'] as $campo) {
                        $inner->orWhere(fn ($c) => $c->whereNotNull($campo)->where($campo, '<=', $limit));
                    }
                });
            })
            ->when($filters['only_open'], fn ($query) => $query->open())
            ->orderByDesc('updated_at')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (GrantApplication $application): array => [
                'id' => $application->id,
                'code' => $application->code,
                'client_id' => $application->client_id,
                'client_name' => $application->client?->company_name,
                'program_name' => $application->program?->name,
                'funding_entity' => $application->program?->funding_entity,
                'owner_name' => $application->owner?->name,
                'status' => $application->status->value,
                'status_label' => $application->status->label(),
                'status_classes' => $application->status->badgeClasses(),
                'days_in_status' => $application->daysInCurrentStatus(),
                'planned_investment_amount' => $application->planned_investment_amount,
                'granted_aid_amount' => $application->granted_aid_amount,
                'final_reporting_due_date' => $application->final_reporting_due_date?->toDateString(),
            ]);

        return Inertia::render('Grants/Applications/Index', [
            'applications' => $applications,
            'filters' => [
                'search' => $filters['search'],
                'status' => $filters['status'],
                'client_id' => $filters['client_id'] > 0 ? $filters['client_id'] : '',
                'program_id' => $filters['program_id'] > 0 ? $filters['program_id'] : '',
                'owner_id' => $filters['owner_id'],
                'due_within' => $filters['due_within'] > 0 ? $filters['due_within'] : '',
                'only_open' => $filters['only_open'],
            ],
            'statusOptions' => GrantApplicationStatus::options(),
            'clients' => $this->visibleClients($user),
            'programs' => GrantProgram::query()
                ->orderBy('name')
                ->get(['id', 'name'])
                ->all(),
            // Solo admin ed editor possono essere responsabili di una pratica.
            'owners' => User::query()
                ->whereIn('role', [UserRole::Admin->value, UserRole::Editor->value])
                ->orderBy('name')
                ->get(['id', 'name'])
                ->all(),
            'hasPreset' => filled($user->grant_filters_preset),
            'toComplete' => GrantApplication::query()->visibleTo($user)
                ->whereNotNull('import_started_at')->whereNull('import_completed_at')->count(),
            'can' => ['create' => Gate::allows('create', GrantApplication::class)],
        ]);
    }

    /**
     * Salva i filtri correnti come preset dell'utente.
     *
     * Stesso meccanismo della dashboard del Metodo 4A, colonna diversa: i
     * filtri sono altri, e condividere la colonna significherebbe che salvare
     * il preset di una pagina cancella quello dell'altra.
     */
    public function savePreset(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', GrantApplication::class);

        $request->user()->forceFill([
            'grant_filters_preset' => $this->normalizeFilters($request->all()),
        ])->save();

        return back()->with('success', 'Filtri salvati: li ritrovi con «Applica i miei filtri».');
    }

    public function applyPreset(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', GrantApplication::class);

        $preset = $request->user()->grant_filters_preset;

        if (! is_array($preset) || $preset === []) {
            return redirect()
                ->route('grant-applications.index')
                ->with('error', 'Non hai ancora salvato nessun filtro.');
        }

        $query = $this->normalizeFilters($preset);

        // I valori vuoti non vanno nell'URL: una query string con otto
        // parametri vuoti e' illeggibile e non si incolla in una chat.
        $query = array_filter(
            $query,
            fn ($value): bool => $value !== '' && $value !== 0 && $value !== false
        );

        return redirect()->route('grant-applications.index', $query);
    }

    public function forgetPreset(Request $request): RedirectResponse
    {
        Gate::authorize('viewAny', GrantApplication::class);

        $request->user()->forceFill(['grant_filters_preset' => null])->save();

        return back()->with('success', 'Filtri salvati rimossi.');
    }

    /**
     * Normalizza i filtri, da query string o da preset.
     *
     * Un solo posto, usato sia in lettura dalla pagina sia in scrittura dal
     * preset: cosi' un preset salvato prima che esistesse un filtro nuovo
     * continua a funzionare, e un filtro arrivato con un valore assurdo non
     * arriva alla query.
     *
     * @param  array<string, mixed>  $input
     * @return array{search: string, status: string, client_id: int, program_id: int, owner_id: string, due_within: int, only_open: bool}
     */
    private function normalizeFilters(array $input): array
    {
        $ownerId = (string) ($input['owner_id'] ?? '');

        if ($ownerId !== 'nessuno' && ! is_numeric($ownerId)) {
            $ownerId = '';
        }

        $dueWithin = (int) ($input['due_within'] ?? 0);

        return [
            'search' => mb_substr(trim((string) ($input['search'] ?? '')), 0, 100),
            'status' => GrantApplicationStatus::tryFrom((string) ($input['status'] ?? '')) !== null
                ? (string) $input['status']
                : '',
            'client_id' => max(0, (int) ($input['client_id'] ?? 0)),
            'program_id' => max(0, (int) ($input['program_id'] ?? 0)),
            'owner_id' => $ownerId,
            // Limitato a un anno: oltre, il filtro «in scadenza» non
            // seleziona piu' niente e tanto vale non filtrare.
            'due_within' => $dueWithin > 0 ? min(365, $dueWithin) : 0,
            'only_open' => filter_var($input['only_open'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', GrantApplication::class);

        return Inertia::render('Grants/Applications/Form', [
            'application' => null,
            ...$this->formOptions($request->user(), null),
        ]);
    }

    public function store(StoreGrantApplicationRequest $request): RedirectResponse
    {
        Gate::authorize('create', GrantApplication::class);

        // La policy di creazione non conosce l'azienda: va verificata a parte,
        // altrimenti un operatore potrebbe aprire una pratica su un cliente
        // che non gli è assegnato.
        $client = Client::query()->findOrFail($request->validated('client_id'));
        Gate::authorize('view', $client);

        $application = $this->applications->create($request->validated(), $request->user());

        $message = 'Pratica creata. I documenti richiesti dal bando sono già in elenco.';

        // Come per le lavorazioni: lo diciamo solo se il responsabile ha
        // ottenuto ADESSO l'accesso al cliente.
        if ($this->applications->lastOwnerAccessGranted) {
            $message .= ' Il responsabile ora vede questo cliente e la pratica.';
        }

        return redirect()
            ->route('grant-applications.show', $application)
            ->with('success', $message);
    }

    public function show(Request $request, GrantApplication $grantApplication): Response
    {
        Gate::authorize('view', $grantApplication);

        // Le scadenze dei documenti passano senza che nessuno tocchi la
        // pratica: ricontrollarle all'apertura evita che un requisito
        // soddisfatto da una visura scaduta continui a sembrare completo.
        $this->applications->refreshDocumentStatuses($grantApplication);

        $grantApplication->load([
            'client:id,company_name,vat_number',
            'program',
            'program.rules',
            'project:id,name',
            'owner:id,name',
            'documents.documentType',
            'documents.clientDocument',
            'documents.requirement',
            'documents.notRequiredBy:id,name',
            'documentChanges.user:id,name',
            'statusHistory.user:id,name',
            'cumulations',
        ]);

        return Inertia::render('Grants/Applications/Show', [
            'application' => $this->payload($grantApplication),
            'codeHints' => (object) $this->codeHints($grantApplication),
            'transitions' => $this->stateMachine->availableTransitions($grantApplication),
            'phases' => $this->phases->overview($grantApplication),
            // Solo a chi può collegarli: chi guarda soltanto non deve vederne l'elenco.
            'linkable' => $grantApplication->status->isOpen() && Gate::allows('update', $grantApplication)
                ? $this->archive->candidates($grantApplication)
                : (object) [],
            'openablePhases' => $this->phases->openable($grantApplication),
            'documentTypes' => DocumentType::query()->active()->orderBy('name')->get(['id', 'name', 'is_base_document']),
            'grantDocument' => $grantApplication->grantDocument === null ? null : [
                'title' => $grantApplication->grantDocument->title,
                'url' => route('clients.documents.download', [$grantApplication->client_id, $grantApplication->grantDocument->id]),
            ],

            /*
             * Il lavoro della pratica: attivita', avanzamento in peso, e come
             * si divide fra le persone.
             *
             * Avanzamento in PESO e non in numero di attivita': «8 su 10
             * fatte» con le due pesanti ancora aperte racconta una pratica
             * quasi finita che invece e' a meta'.
             */
            'work' => $this->workload->forApplication($grantApplication),

            /*
             * A chi conviene darlo: carico ed esperienza, non un punteggio.
             *
             * Resta un suggerimento - chi distribuisce il lavoro sa cose che
             * il conteggio non sa: ferie, un cliente difficile, una persona
             * che sta imparando.
             */
            'assignees' => $this->workload->suggestFor($grantApplication),

            'ruleBlocks' => $this->ruleBlocks($grantApplication),

            'workReadiness' => $this->workItems->readiness($grantApplication),
            'referenceLabel' => $this->programDates->referenceLabelFor($grantApplication),

            'can' => [
                'update' => Gate::allows('update', $grantApplication),
                'edit_documents' => $grantApplication->status->isOpen() && Gate::allows('update', $grantApplication),
                'add_to_program' => $grantApplication->program !== null && Gate::allows('update', $grantApplication->program),
                'transition' => Gate::allows('transition', $grantApplication),
                'override_rules' => Gate::allows('overrideRules', $grantApplication),
                'delete' => Gate::allows('delete', $grantApplication),
                'verify_work' => $request->user()?->role?->seesFullPortfolio() ?? false,
            ],
        ]);
    }

    public function edit(Request $request, GrantApplication $grantApplication): Response
    {
        Gate::authorize('update', $grantApplication);

        $grantApplication->load(['client:id,company_name', 'program:id,name']);

        return Inertia::render('Grants/Applications/Form', [
            'application' => $this->payload($grantApplication),
            'codeHints' => (object) $this->codeHints($grantApplication),
            ...$this->formOptions($request->user(), $grantApplication),
        ]);
    }

    /**
     * Che cosa cambia passando a un altro bando, prima di confermare.
     */
    public function programChange(Request $request, GrantApplication $grantApplication): JsonResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $request->validate(['grant_program_id' => ['required', 'integer', new InOwnCatalogue]]);
        $program = GrantProgram::query()->findOrFail((int) $data['grant_program_id']);

        $plan = $this->applications->programChangePlan($grantApplication, $program);
        $title = fn (GrantApplicationDocument $d): string => $d->title ?? $d->documentType->name ?? 'Documento';

        return response()->json([
            'added' => $plan['added']->map(fn (GrantDocumentRequirement $r): string => $r->documentType->name ?? 'Documento')->values(),
            'removed' => $plan['removed']->map($title)->values(),
            'kept' => $plan['kept']->map(fn (array $k): string => $title($k['document']))->values(),
            'released' => $plan['released']->map($title)->values(),
            'has_plan' => $grantApplication->planVersions()->exists(),
        ]);
    }

    public function update(
        UpdateGrantApplicationRequest $request,
        GrantApplication $grantApplication
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->applications->update($grantApplication, $request->validated(), $request->user());

        $message = 'Pratica aggiornata.';

        if ($this->applications->lastOwnerAccessGranted) {
            $message .= ' Il responsabile ora vede questo cliente e la pratica.';
        }

        return redirect()
            ->route('grant-applications.show', $grantApplication)
            ->with('success', $message);
    }

    /**
     * Passaggio di stato.
     *
     * Le precondizioni le verifica la state machine: il controller si limita a
     * riportare all'operatore cosa manca.
     */
    public function transition(
        TransitionGrantApplicationRequest $request,
        GrantApplication $grantApplication
    ): RedirectResponse {
        Gate::authorize('transition', $grantApplication);

        $missing = $request->targetStatus() === GrantApplicationStatus::Chiusa && ! $request->boolean('accept_missing')
            ? $this->stateMachine->missingBefore($grantApplication, GrantApplicationStatus::Chiusa)
            : [];

        if ($missing !== []) {
            return back()->with('error', 'La pratica non è stata chiusa. Prima di confermare controlla che cosa manca: '.implode(' ', $missing));
        }

        try {
            $updated = $this->applications->transition(
                $grantApplication,
                $request->targetStatus(),
                $request->user(),
                $request->input('note'),
                $request->safe()->only(['granted_at', 'granted_aid_amount', 'admitted_investment_amount']),
                ClientNotice::wantsEmail($request->input('client_notice')),
                $request->input('client_text'),
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $message = 'Stato della pratica aggiornato.';

        if ($request->targetStatus() === GrantApplicationStatus::Ammessa) {
            $message = 'Concessione registrata.'.$this->phaseNotice($updated);

            // Dopo il passaggio: se il file non va, la concessione resta scritta.
            if ($request->hasFile('grant_document')
                && ! $this->storeGrantDocument($updated, $request->file('grant_document'), $request->user())) {
                return back()->with('error', $message.' Il provvedimento però non è stato salvato: caricalo dall\'archivio del cliente.');
            }
        }

        return back()->with('success', $message);
    }

    /**
     * Apre un altro SAL o la rendicontazione finale, su questa pratica.
     */
    public function openPhase(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('transition', $grantApplication);

        $data = $request->validate(['phase' => ['required', Rule::in(array_keys(GrantPhase::options()))]]);

        try {
            $opened = $this->applications->openPhase($grantApplication, GrantPhase::from($data['phase']), $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', sprintf(
            'Fase «%s» aperta.%s',
            $opened->phase->label($opened->number),
            $this->phaseNotice($grantApplication->refresh(), $opened->phase)
        ));
    }

    /**
     * La fase di un documento «da rivedere», confermata da una persona.
     */
    public function reviewDocument(Request $request, GrantApplication $grantApplication, int $document): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $row = $grantApplication->documents()->whereKey($document)->where('needs_review', true)->firstOrFail();
        $phases = $this->phases->overview($grantApplication);
        $data = $request->validate(['phase' => ['required', Rule::in(array_column($phases, 'key'))]]);

        [$phase, $number] = array_pad(explode(':', $data['phase']), 2, '1');
        $row->update(['phase' => $phase, 'phase_number' => (int) $number, 'needs_review' => false]);

        return back()->with('success', 'Fase del documento confermata.');
    }

    /**
     * Se la fase è vuota nel bando lo si dice subito, a chi ha aperto la fase.
     */
    private function phaseNotice(GrantApplication $application, ?GrantPhase $phase = null): string
    {
        $phase ??= $this->phases->open($application)->last()['phase'] ?? null;

        if ($phase === null || $application->program === null || $application->program->isPhaseConfigured($phase)) {
            return $phase === null ? '' : ' Ora il cliente vede i documenti della fase «'.$phase->label().'».';
        }

        return ' I documenti della fase «'.$phase->label().'» sono ancora da configurare nel bando: '
            .'abbiamo avvisato chi lo gestisce.';
    }

    private function storeGrantDocument(GrantApplication $application, UploadedFile $file, User $actor): bool
    {
        $type = DocumentType::query()->where('code', 'provvedimento_concessione')->first();
        $client = $application->client;

        if ($type === null || $client === null) {
            return false;
        }

        try {
            $document = $this->clientDocuments->store(
                client: $client,
                type: $type,
                file: $file,
                data: [
                    'title' => trim('Provvedimento di concessione '.$application->code),
                    'document_date' => $application->granted_at?->toDateString(),
                ],
                actor: $actor,
            );
        } catch (RuntimeException) {
            return false;
        }

        // Resta attaccato alla pratica, fuori dall'elenco dei documenti da chiedere.
        $application->update(['grant_document_id' => $document->id]);

        return true;
    }

    /**
     * Supera un «Blocco» del bando su questa pratica, con un motivo.
     */
    public function overrideRule(Request $request, GrantApplication $grantApplication, GrantRule $grantRule): RedirectResponse
    {
        Gate::authorize('overrideRules', $grantApplication);
        abort_unless((int) $grantRule->grant_program_id === (int) $grantApplication->grant_program_id, 404);

        $data = $request->validate(
            ['reason' => ['required', 'string', 'min:10', 'max:2000']],
            [],
            ['reason' => 'motivo']
        );

        try {
            $this->ruleOverrides->override($grantApplication, $grantRule, trim($data['reason']), $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Blocco superato: il motivo resta scritto sulla pratica.');
    }

    public function revokeRuleOverride(Request $request, GrantApplication $grantApplication, GrantRuleOverride $override): RedirectResponse
    {
        Gate::authorize('overrideRules', $grantApplication);
        abort_unless((int) $override->grant_application_id === (int) $grantApplication->id, 404);

        $this->ruleOverrides->revoke($grantApplication, $override, $request->user());

        return back()->with('success', 'Superamento revocato: il blocco vale di nuovo.');
    }

    /**
     * I blocchi violati adesso e la storia dei superamenti.
     *
     * @return array{current: array<int, array<string, mixed>>, history: array<int, array<string, mixed>>}
     */
    private function ruleBlocks(GrantApplication $application): array
    {
        $describe = fn (GrantRuleOverride $o): array => [
            'id' => $o->id,
            'violation' => $o->violation,
            'reason' => $o->reason,
            'by' => $o->user?->name,
            'at' => $o->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i'),
            'revoked' => $o->revoked_at !== null,
        ];

        $current = array_map(fn (array $block): array => [
            'rule_id' => $block['rule_id'],
            'text' => $block['text'],
            'override' => $block['override'] === null ? null : $describe($block['override']),
        ], $this->compass->violatedBlocks($application));

        $shown = array_filter(array_map(fn (array $b): ?int => $b['override']['id'] ?? null, $current));

        return [
            'current' => $current,
            'history' => $application->ruleOverrides()->with('user:id,name')->get()
                ->reject(fn (GrantRuleOverride $o): bool => in_array($o->id, $shown, true))
                ->map($describe)->values()->all(),
        ];
    }

    public function destroy(
        Request $request,
        GrantApplication $grantApplication,
        WorkAssignmentAlerts $assignmentAlerts
    ): RedirectResponse {
        Gate::authorize('delete', $grantApplication);

        // Prima di eliminarla, chiudo i fili di avvisi: altrimenti resterebbero
        // aperti (e contati fra i «miei») puntando a una pratica che non c'è
        // più.
        $assignmentAlerts->closeAll($grantApplication);

        $grantApplication->delete();

        return redirect()
            ->route('grant-applications.index')
            ->with('success', 'Pratica eliminata.');
    }

    /**
     * Che cosa dice il bando di CUP e CIG, solo dove nessuno ha ancora scelto.
     *
     * È un aiuto a decidere: la risposta resta «Non indicato» finché una persona non la dà.
     *
     * @return array<string, array{document: string, page: int, passage: string, url: string}>
     */
    private function codeHints(GrantApplication $application): array
    {
        $open = array_values(array_filter(
            ['requires_cup_in_invoice', 'requires_cup_in_payment_reason', 'requires_cig'],
            fn (string $key): bool => $application->getAttribute($key) === null
        ));
        $program = $application->program;

        if ($open === [] || $program === null || Gate::denies('view', $program)) {
            return [];
        }

        return array_map(fn (array $hint): array => [
            'document' => $hint['document'],
            'page' => $hint['page'],
            'passage' => $hint['passage'],
            'url' => route('grant-programs.documents.show', [$program->id, $hint['document_id']]).'#page='.$hint['page'],
        ], $this->evidence->codeMentions($program->officialDocuments()->get(), $open));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(GrantApplication $application): array
    {
        return [
            'id' => $application->id,
            'client_id' => $application->client_id,
            'client_name' => $application->client?->company_name,
            'client_vat_number' => $application->client?->vat_number,
            'being_imported' => $application->isBeingImported(),
            'grant_program_id' => $application->grant_program_id,
            'program_name' => $application->program?->name,
            'program_funding_entity' => $application->program?->funding_entity,
            'program_has_unvalidated_rules' => $application->program?->hasUnvalidatedRules() ?? false,
            'project_id' => $application->project_id,
            'project_name' => $application->project?->name,

            'code' => $application->code,
            'cup' => $application->cup,
            'cig' => $application->cig,
            'requires_cup_in_invoice' => $application->requires_cup_in_invoice,
            'requires_cup_in_payment_reason' => $application->requires_cup_in_payment_reason,
            'requires_cig' => $application->requires_cig,
            'protocol_number' => $application->protocol_number,
            'owner_user_id' => $application->owner_user_id,
            'owner_name' => $application->owner?->name,

            'requested_at' => $application->requested_at?->toDateString(),
            'submitted_at' => $application->submitted_at?->toDateString(),
            'granted_at' => $application->granted_at?->toDateString(),
            'investment_start_date' => $application->investment_start_date?->toDateString(),
            'investment_end_date' => $application->investment_end_date?->toDateString(),
            'interim_report_due_date' => $application->interim_report_due_date?->toDateString(),
            'final_reporting_due_date' => $application->final_reporting_due_date?->toDateString(),

            'planned_investment_amount' => $application->planned_investment_amount,
            'admitted_investment_amount' => $application->admitted_investment_amount,
            'requested_aid_amount' => $application->requested_aid_amount,
            'granted_aid_amount' => $application->granted_aid_amount,
            'disbursed_aid_amount' => $application->disbursed_aid_amount,
            'reference_investment_amount' => $application->referenceInvestmentAmount(),

            'status' => $application->status->value,
            'status_label' => $application->status->label(),
            'status_client_label' => $application->status->clientLabel(),
            'status_client_description' => $application->status->clientDescription(),
            'status_classes' => $application->status->badgeClasses(),
            'days_in_status' => $application->daysInCurrentStatus(),

            // Note interne: visibili allo staff, mai all'Area Cliente.
            'internal_notes' => $application->internal_notes,
            'migrated_from_project_id' => $application->migrated_from_project_id,

            // Quello che il bando ha tolto e non ha un file non lascia traccia nell'elenco: resta nello storico.
            'documents' => $application->documents->reject(
                fn (GrantApplicationDocument $document): bool => $document->not_required_cause === GrantApplicationDocument::CAUSE_PROGRAM && ! $document->hasFile()
            )->map(fn (GrantApplicationDocument $document): array => [
                'id' => $document->id,
                'title' => $document->displayTitle(),
                'phase' => $document->phaseKey(),
                'phase_label' => $document->phaseLabel(),
                'needs_review' => $document->needs_review,
                'internal_notes' => $document->requirement?->internal_notes,
                'is_mandatory' => $document->is_mandatory,
                'status' => $document->status,
                // Lo staff e il cliente leggono due vocabolari distinti: «Rifiutato»
                // da una parte, «Da sostituire» dall'altra.
                'status_label' => GrantApplicationDocument::statusOptions()[$document->status]
                    ?? $document->status,
                'client_status_label' => $document->clientStatusLabel(),
                'client_document_id' => $document->client_document_id,
                'client_document_title' => $document->clientDocument?->title,
                'expires_at' => $document->clientDocument?->validUntil($document->maxAgeDays())?->toDateString(),
                'max_age_days' => $document->maxAgeDays(),
                'due_date' => $document->due_date?->toDateString(),
                'delivered_at' => $document->delivered_at?->toDateString(),
                'client_instructions' => $document->instructionsForClient(),
                'origin_label' => $document->originLabel(),
                'not_required' => $document->not_required_at === null ? null : [
                    'by_program' => $document->not_required_cause === GrantApplicationDocument::CAUSE_PROGRAM,
                    'reason' => $document->not_required_reason,
                    'by' => $document->notRequiredBy?->name,
                    'at' => $document->not_required_at->toDateString(),
                ],
                'is_reusable' => $document->requirement?->isReusableFromArchive() ?? false,
                'google_drive_file_url' => $document->google_drive_file_url,
                'note' => $document->note,
            ])->values()->all(),

            'document_history' => $application->documentChanges->map(fn (GrantDocumentChange $change): array => [
                'id' => $change->id,
                'text' => GrantDocumentChange::LABELS[$change->action] ?? $change->action,
                'title' => $change->title,
                'phase_label' => $change->phase->label($change->phase_number),
                'scope_label' => $change->scope === GrantDocumentChange::SCOPE_PROGRAM ? 'Per tutto il bando' : 'Solo questa pratica',
                'reason' => $change->reason,
                'user_name' => $change->user?->name,
                'changed_at' => $change->created_at->toDateTimeString(),
            ])->values()->all(),

            'status_history' => $application->statusHistory->map(fn ($change): array => [
                'id' => $change->id,
                'from_label' => $change->from_status?->label(),
                'to_label' => $change->to_status->label(),
                'user_name' => $change->user?->name,
                'note' => $change->note,
                'changed_at' => $change->changed_at->toDateTimeString(),
            ])->values()->all(),

            'cumulations' => $application->cumulations->map(fn ($cumulation): array => [
                'id' => $cumulation->id,
                'description' => $cumulation->description,
                'authority' => $cumulation->authority,
                'aid_scheme_label' => $cumulation->aid_scheme->label(),
                'amount' => $cumulation->amount,
                'overlapping_costs_note' => $cumulation->overlapping_costs_note,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(?User $user, ?GrantApplication $application): array
    {
        $clientId = $application?->client_id;

        return [
            'options' => [
                'clients' => $this->visibleClients($user),
                'programs' => $this->catalogue->selectable($application?->grant_program_id),
                'program_statuses' => GrantProgramStatus::options(),
                'deadline_types' => GrantDeadlineType::options(),

                // Per avvisare se l'azienda ha già una pratica su quel bando.
                'existing' => GrantApplication::query()
                    ->visibleTo($user)
                    ->when($application !== null, fn ($query) => $query->whereKeyNot($application?->id))
                    ->get(['id', 'client_id', 'grant_program_id', 'code'])
                    ->all(),
                'can_propose' => Gate::allows('propose', GrantProgram::class),
                'requires_validation' => app(GrantValidationService::class)->isRequired((string) $user?->tenant_id),
                // Solo le commesse dell'azienda della pratica: proporre quelle
                // di altri clienti sarebbe un invito a sbagliare.
                'projects' => $clientId === null
                    ? []
                    : Project::query()
                        ->where('client_id', $clientId)
                        ->orderBy('name')
                        ->get(['id', 'name'])
                        ->all(),
                'owners' => User::query()
                    ->whereIn('role', UserRole::group('write'))
                    ->orderBy('name')
                    ->get(['id', 'name'])
                    ->all(),
            ],
        ];
    }

    /**
     * @return array<int, Client>
     */
    private function visibleClients(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        $visible = $user->visibleClientIds();

        return Client::query()
            ->when($visible !== null, fn ($query) => $query->whereIn('id', $visible))
            ->orderBy('company_name')
            ->get(['id', 'company_name'])
            ->all();
    }
}
