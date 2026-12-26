<?php

namespace App\Http\Controllers;

use App\Enums\AidForm;
use App\Enums\AidScheme;
use App\Enums\CompanySizeClass;
use App\Enums\GrantDeadlineType;
use App\Enums\GrantPhase;
use App\Enums\GrantProgramStatus;
use App\Enums\GrantRuleType;
use App\Enums\NeedCategory;
use App\Enums\RuleSeverity;
use App\Enums\SpendingConstraint;
use App\Exceptions\DuplicateGrantProgramException;
use App\Http\Requests\StoreGrantProgramRequest;
use App\Http\Requests\UpdateGrantProgramRequest;
use App\Models\DocumentType;
use App\Models\ExpenseOpinion;
use App\Models\GrantApplication;
use App\Models\GrantDocumentRequirement;
use App\Models\GrantProgram;
use App\Models\GrantProgramChange;
use App\Rules\FourDigitYear;
use App\Services\Drive\DriveFolderProvisioner;
use App\Services\Grants\Documents\DocumentChangeApproval;
use App\Services\Grants\Fit\FundableProjects;
use App\Services\Grants\Fit\GrantRequirements;
use App\Services\Grants\GrantArea;
use App\Services\Grants\GrantCatalogueService;
use App\Services\Grants\GrantPhaseConversion;
use App\Services\Grants\GrantPhaseService;
use App\Services\Grants\GrantRuleReview;
use App\Services\Grants\Reading\GrantFieldCatalog;
use App\Services\Grants\Reading\GrantReadingService;
use App\Services\Grants\Space\GrantFaqService;
use App\Services\Grants\Validation\GrantValidationService;
use App\Services\Work\WorkItemTemplateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Catalogo dei bandi.
 *
 * Controller sottile: la scrittura sta in GrantCatalogueService, la
 * validazione nei FormRequest, l'autorizzazione nella GrantProgramPolicy.
 */
class GrantProgramController extends Controller
{
    public function __construct(
        private readonly GrantCatalogueService $catalogue,
        private readonly WorkItemTemplateService $workTemplates,
        private readonly GrantRuleReview $ruleReview,
        private readonly GrantPhaseService $phases,
        private readonly GrantValidationService $validation,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', GrantProgram::class);

        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        $toCheck = $request->boolean('deadline_to_check');
        $toValidate = $request->boolean('to_validate');

        $scope = array_key_exists((string) $request->query('scope'), GrantArea::SCOPES) ? (string) $request->query('scope') : '';
        $region = in_array($request->query('region'), GrantArea::regions(), true) ? (string) $request->query('region') : '';

        $query = GrantProgram::query()
            ->withCount(['expenseCategories', 'rules', 'documentRequirements', 'projects'])
            ->when($search !== '', fn ($query) => $query->where(function ($inner) use ($search): void {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('funding_entity', 'like', "%{$search}%")
                    ->orWhere('measure', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%")
                    ->orWhere('edition', 'like', "%{$search}%");
            }))
            ->when(
                GrantProgramStatus::tryFrom($status) !== null,
                fn ($query) => $query->withEffectiveStatus(GrantProgramStatus::from($status))
            )
            ->when($toCheck, fn ($query) => $query->deadlineToCheck())
            ->when($toValidate, fn ($query) => $query->toValidate());

        $area = app(GrantArea::class);
        $areas = $area->filter(
            (clone $query)->get()->mapWithKeys(fn (GrantProgram $program): array => [$program->id => $area->ofProgram($program)]),
            $scope, $region
        );

        $programs = $query
            ->when($scope !== '' || $region !== '', fn ($query) => $query->whereIntegerInRaw('id', $areas['ids']))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (GrantProgram $program): array => $program->windowPayload() + [
                'id' => $program->id,
                'name' => $program->name,
                'code' => $program->code,
                'edition' => $program->edition,
                'slug' => $program->slug,
                'funding_entity' => $program->funding_entity,
                'measure' => $program->measure,
                'territory' => $program->territory,
                'area' => $area->label($area->ofProgram($program)),
                'aid_scheme_label' => $program->aid_scheme->label(),
                'is_active' => $program->is_active,
                'validation_state' => $program->validation_state->value,
                'validation_label' => $program->validation_state->programLabel(),
                'expense_categories_count' => $program->expense_categories_count,
                'rules_count' => $program->rules_count,
                'document_requirements_count' => $program->document_requirements_count,
                'projects_count' => $program->projects_count,
            ]);

        return Inertia::render('Grants/Programs/Index', [
            'programs' => $programs,
            'filters' => ['search' => $search, 'status' => $status, 'deadline_to_check' => $toCheck, 'to_validate' => $toValidate, 'scope' => $scope, 'region' => $region],
            'areas' => ['labels' => GrantArea::SCOPES, 'scopes' => (object) $areas['scopes'], 'regions' => (object) $areas['regions']],
            'deadlineToCheckCount' => GrantProgram::query()->deadlineToCheck()->count(),
            'toValidateCount' => GrantProgram::query()->toValidate()->count(),
            'statusOptions' => GrantProgramStatus::options(),
            'phasesToConvert' => Gate::allows('create', GrantProgram::class)
                && app(GrantPhaseConversion::class)->isPending((string) $request->user()->tenant_id),
            'can' => [
                'create' => Gate::allows('create', GrantProgram::class),
            ],
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', GrantProgram::class);

        return Inertia::render('Grants/Programs/Form', [
            'program' => null,
            ...$this->formOptions(),
        ]);
    }

    public function store(StoreGrantProgramRequest $request): RedirectResponse
    {
        Gate::authorize('create', GrantProgram::class);

        try {
            $program = $this->catalogue->create(
                $request->validated(),
                $request->user(),
                $request->boolean('confirm_duplicate')
            );
        } catch (DuplicateGrantProgramException $e) {
            return back()->withErrors(['duplicate' => $e->getMessage()])->with('duplicates', $e->duplicates);
        }

        return redirect()
            ->route('grant-programs.show', $program)
            ->with('success', 'Bando creato. Le regole restano «da validare» finché non le confermi.');
    }

    /**
     * Un bando già in catalogo scelto al posto di un doppione.
     */
    public function option(GrantProgram $grantProgram): JsonResponse
    {
        Gate::authorize('view', $grantProgram);

        return response()->json(['program' => $this->catalogue->option($grantProgram)]);
    }

    /**
     * Bozza con i dati minimi, aggiunta dalla pagina «Nuova pratica».
     *
     * Risponde in JSON: la pratica che si sta scrivendo resta aperta com'è.
     */
    public function storeDraft(Request $request): JsonResponse
    {
        Gate::authorize('propose', GrantProgram::class);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'code' => ['nullable', 'string', 'max:100'],
            'edition' => ['nullable', 'string', 'max:100'],
            'funding_entity' => ['nullable', 'string', 'max:255'],
            'territory' => ['nullable', 'string', 'max:255'],
            'official_url' => ['nullable', 'url', 'max:255'],
            'window_closes_at' => ['nullable', 'date', new FourDigitYear, 'required_if:deadline_type,'.GrantDeadlineType::Fixed->value],
            'deadline_type' => ['nullable', Rule::enum(GrantDeadlineType::class)],
            'status' => ['required', Rule::enum(GrantProgramStatus::class)],
        ], [], ['name' => 'nome del bando', 'official_url' => 'link ufficiale', 'window_closes_at' => 'chiusura sportello', 'deadline_type' => 'tipo di scadenza']);

        try {
            $program = $this->catalogue->create(
                ['is_active' => false] + $data,
                $request->user(),
                $request->boolean('confirm_duplicate')
            );
        } catch (DuplicateGrantProgramException $e) {
            return response()->json(['message' => $e->getMessage(), 'duplicates' => $e->duplicates], 409);
        }

        return response()->json(['program' => $this->catalogue->option($program)], 201);
    }

    public function show(GrantProgram $grantProgram): Response
    {
        Gate::authorize('view', $grantProgram);

        $grantProgram->load([
            'expenseCategories',
            'aidIntensities.expenseCategory',
            'rules',
            'documentRequirements.documentType',
            'validatedBy',
        ]);

        $user = request()->user();

        return Inertia::render('Grants/Programs/Show', [
            'program' => $this->programPayload($grantProgram),
            'projects' => app(FundableProjects::class)->for($grantProgram),
            'windowHistory' => $this->windowHistory($grantProgram),
            'driveFolderId' => app(DriveFolderProvisioner::class)->programFolderId($grantProgram),
            'sourceWarnings' => $this->sourceWarnings($grantProgram),
            'reading' => GrantReadingController::state($grantProgram),
            // Senza link ufficiale né documenti non c'è niente da leggere: prima si caricano.
            'canStartReading' => filled($grantProgram->official_url) || $grantProgram->officialDocuments()->exists(),
            'sources' => GrantSourceController::state($grantProgram),
            // Le note proposte rispondendo ai clienti: le decide chi modifica il bando.
            'proposedNotes' => Gate::allows('update', $grantProgram) ? ExpenseOpinion::query()
                ->where('grant_program_id', $grantProgram->id)
                ->where('program_note_status', ExpenseOpinion::NOTE_PROPOSED)
                ->with('noteAuthor:id,name')
                ->get()
                ->map(fn (ExpenseOpinion $opinion): array => [
                    'id' => $opinion->id,
                    'text' => $opinion->program_note,
                    'by' => $opinion->noteAuthor?->name,
                ])
                ->all() : [],
            'faqs' => ['rows' => app(GrantFaqService::class)->rows($grantProgram), 'can_write' => $user->canWrite()],
            'validation' => [
                'blocks' => $this->validation->blocks($grantProgram),
                'changes' => $this->validation->changesSinceValidation($grantProgram),
                'history' => $this->validation->history($grantProgram),
                'empty_to_confirm' => GrantRequirements::emptyToConfirm($grantProgram),
                'summary' => Gate::allows('validate', $grantProgram) ? $this->validation->summary($grantProgram) : null,
            ],

            /*
             * Le attività dell'istruttoria di questo bando.
             *
             * Vive qui e non in una pagina sua perché la domanda «cosa si fa
             * per questo bando» si fa guardando il bando. Porta con sé anche i
             * modelli generici dello studio e **quale dei due gruppi vale**:
             * due elenchi vicini senza quella riga si finirebbe per duplicare
             * i generici su ogni bando.
             */
            'workTemplates' => $this->workTemplates->overviewFor($grantProgram),

            'reportingLabels' => [
                'rules' => GrantProgram::REPORTING_RULES,
                'appraisals' => GrantProgram::APPRAISALS,
                'constraints' => SpendingConstraint::options(),
                'spending_starts' => GrantProgram::INCENTIVE_EVENTS,
            ],

            'can' => [
                'update' => Gate::allows('update', $grantProgram),
                'apply' => Gate::allows('create', GrantApplication::class),
                'delete' => Gate::allows('delete', $grantProgram),
                'validate' => Gate::allows('validate', $grantProgram),

                // I modelli di attività li scrive chi distribuisce il lavoro,
                // non chi tiene il catalogo: sono due competenze diverse.
                'manageWorkTemplates' => $user?->role?->seesFullPortfolio() ?? false,
            ],
        ]);
    }

    public function edit(GrantProgram $grantProgram): Response
    {
        Gate::authorize('update', $grantProgram);

        $grantProgram->load([
            'expenseCategories',
            'aidIntensities.expenseCategory',
            'rules',
            'documentRequirements',
        ]);

        return Inertia::render('Grants/Programs/Form', [
            'program' => $this->programPayload($grantProgram),
            'suggestedDocuments' => app(GrantReadingService::class)->suggestedDocuments($grantProgram),
            ...$this->formOptions(),
        ]);
    }

    public function update(UpdateGrantProgramRequest $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        $this->catalogue->update($grantProgram, $request->validated(), $request->user(), DocumentChangeApproval::fromRequest($request));

        return redirect()
            ->route('grant-programs.show', $grantProgram)
            ->with('success', 'Bando aggiornato.');
    }

    public function destroy(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('delete', $grantProgram);

        try {
            $this->catalogue->delete($grantProgram, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('grant-programs.index')->with('success', 'Bando eliminato.');
    }

    /**
     * Valida il bando: il token dice quale riepilogo è stato guardato.
     */
    public function validateProgram(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('validate', $grantProgram);

        $data = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'note' => ['nullable', 'string', 'max:2000'],
        ], ['token.required' => 'Apri il riepilogo del bando prima di confermare.'], ['note' => 'nota']);

        $this->validation->validate($grantProgram, $request->user(), $data['token'], $data['note'] ?? null);

        return back()->with('success', 'Bando validato.');
    }

    public function uploadReleaseModel(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        $request->validate(
            ['file' => ['required', 'file', 'mimes:pdf,doc,docx,odt', 'max:10240']],
            [],
            ['file' => 'modello di liberatoria']
        );

        $this->catalogue->setReleaseFile($grantProgram, $request->file('file'), $request->user());

        return back()->with('success', 'Modello di liberatoria collegato.');
    }

    public function removeReleaseModel(Request $request, GrantProgram $grantProgram): RedirectResponse
    {
        Gate::authorize('update', $grantProgram);

        $this->catalogue->setReleaseFile($grantProgram, null, $request->user());

        return back()->with('success', 'Modello di liberatoria tolto.');
    }

    public function downloadReleaseModel(GrantProgram $grantProgram): StreamedResponse
    {
        Gate::authorize('view', $grantProgram);

        $path = $grantProgram->supplier_release_file_path;
        abort_if($path === null || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->download($path, $grantProgram->supplier_release_file_name ?? 'liberatoria');
    }

    /**
     * @return array<string, mixed>
     */
    private function programPayload(GrantProgram $program): array
    {
        return [
            'id' => $program->id,
            'name' => $program->name,
            'slug' => $program->slug,
            'funding_entity' => $program->funding_entity,
            'measure' => $program->measure,
            'code' => $program->code,
            'edition' => $program->edition,
            'territory' => $program->territory,
            'description' => $program->description,
            'official_url' => $program->official_url,
            'aid_scheme' => $program->aid_scheme->value,
            'aid_scheme_label' => $program->aid_scheme->label(),
            'aid_forms' => $program->aid_forms ?? [],
            'aid_form_labels' => $program->aidFormLabels(),
            'cumulation_notes' => $program->cumulation_notes,
            'cumulation_source' => $program->cumulation_source,
            ...$program->windowPayload(),
            'status_locked' => $program->status_locked,
            'window_source' => $program->window_source,
            'window_note' => $program->window_note,
            'eligible_company_sizes' => $program->eligible_company_sizes ?? [],
            'ownership_requirements' => $program->ownership_requirements ?? [],
            'ownership_labels' => array_values(array_intersect_key(GrantProgram::OWNERSHIP, array_flip($program->ownership_requirements ?? []))),
            'ateco_included' => $program->ateco_included ?? [],
            'ateco_excluded' => $program->ateco_excluded ?? [],
            'need_categories' => $program->need_categories ?? [],
            'tags' => $program->tags ?? [],
            'notes' => $program->notes,
            'google_drive_folder_id' => $program->google_drive_folder_id,
            'awarded_practice_drive_file_id' => $program->awarded_practice_drive_file_id,
            'closed_practice_drive_file_id' => $program->closed_practice_drive_file_id,
            'is_active' => $program->is_active,

            // Vincolo e rendicontazione: i dati che si leggono sull'Avviso.
            'retention_months' => $program->retention_months,
            'partial_payment_reporting' => $program->partial_payment_reporting,
            'spending_constraint' => $program->spending_constraint->value,
            'spending_constraint_note' => $program->spending_constraint_note,
            'requires_cup_in_payment_reason' => $program->requires_cup_in_payment_reason,
            'requires_invoice_in_payment_reason' => $program->requires_invoice_in_payment_reason,
            'integration_response_days' => $program->integration_response_days,
            'requires_supplier_release' => $program->requires_supplier_release,
            'supplier_release_template' => $program->supplier_release_template,
            'requires_sworn_appraisal_related' => $program->requires_sworn_appraisal_related,
            'requires_cup_in_invoice' => $program->requires_cup_in_invoice,
            'sworn_appraisal' => $program->sworn_appraisal,
            'sworn_appraisal_condition' => $program->sworn_appraisal_condition,
            'supplier_release_url' => $program->supplier_release_url,
            'supplier_release_file_name' => $program->supplier_release_file_name,
            'max_aid_amount' => $program->max_aid_amount,
            'min_aid_amount' => $program->min_aid_amount,
            'territory_level' => $program->territory_level,
            'territory_level_label' => GrantProgram::TERRITORY_LEVELS[$program->territory_level] ?? null,
            'selection_mode' => $program->selection_mode,
            'selection_mode_label' => GrantProgram::SELECTION_MODES[$program->selection_mode] ?? null,
            'beneficiaries' => $program->beneficiaries,
            'total_budget' => $program->total_budget,
            'min_investment_amount' => $program->min_investment_amount,
            'max_investment_amount' => $program->max_investment_amount,
            'amount_notes' => $program->amount_notes,
            'excluded_expenses' => $program->excluded_expenses,
            'reporting_rules' => $program->reporting_rules,
            'requires_cig' => $program->requires_cig,
            'reporting_sources' => (object) ($program->reporting_sources ?? []),
            'is_in_use' => $program->isInUse(),
            'rule_issues' => $this->ruleReview->issues($program),
            'incentive_reference_event' => $program->incentive_reference_event,
            'incentive_reference_date' => $program->incentive_reference_date?->toDateString(),

            'validation_state' => $program->validation_state->value,
            'validation_label' => $program->validation_state->programLabel(),
            'validated_by_name' => $program->validatedBy?->name,
            'validated_at' => $program->validated_at?->toIso8601String(),
            'has_unvalidated_rules' => $program->hasUnvalidatedRules(),

            'expense_categories' => $program->expenseCategories->map(fn ($category): array => [
                'id' => $category->id,
                'code' => $category->code,
                'name' => $category->name,
                'description' => $category->description,
                'min_share_percent' => $category->min_share_percent,
                'max_share_percent' => $category->max_share_percent,
                'min_amount' => $category->min_amount,
                'max_amount' => $category->max_amount,
                'counts_toward_threshold' => $category->counts_toward_threshold,
                'threshold_group' => $category->threshold_group,
                'sort_order' => $category->sort_order,
                'is_active' => $category->is_active,
                'validation_state' => $category->validation_state->value,
            ])->values()->all(),

            'aid_intensities' => $program->aidIntensities->map(fn ($intensity): array => [
                'id' => $intensity->id,
                'category_code' => $intensity->expenseCategory?->code,
                'category_name' => $intensity->expenseCategory?->name,
                'company_size' => $intensity->company_size?->value,
                'company_size_label' => $intensity->company_size?->label(),
                'percentage' => $intensity->percentage,
                'max_amount' => $intensity->max_amount,
                'description' => $intensity->describe(),
                'notes' => $intensity->notes,
                'validation_state' => $intensity->validation_state->value,
            ])->values()->all(),

            'rules' => $program->rules->map(fn ($rule): array => [
                'id' => $rule->id,
                'type' => $rule->type->value,
                'type_label' => $rule->type->label(),
                'required_params' => $rule->type->requiredParams(),
                'scope' => $rule->scope ?? [],
                'params' => $rule->params ?? [],
                'message' => $rule->message,
                'source' => $rule->source,
                'note' => $rule->note,
                'severity' => $rule->severity->value,
                'severity_label' => $rule->severity->label(),
                'severity_classes' => $rule->severity->badgeClasses(),
                'is_active' => $rule->is_active,
                'sort_order' => $rule->sort_order,
                'validation_state' => $rule->validation_state->value,
                'is_incomplete' => $rule->isIncomplete(),
            ])->values()->all(),

            'has_interim_reports' => $program->has_interim_reports,
            'phases_without_documents' => $program->phases_without_documents ?? [],
            'document_phases' => $this->phases->forProgram($program),

            'document_requirements' => $program->documentRequirements->reject(fn (GrantDocumentRequirement $r): bool => ! $r->is_active && $r->phase === GrantPhase::Evaluation)->map(fn ($requirement): array => [
                'id' => $requirement->id,
                'document_type_id' => $requirement->document_type_id,
                'document_type_name' => $requirement->documentType?->name,
                'phase' => $requirement->phase->current()->value,
                'phase_label' => $requirement->phase->label(),
                'is_mandatory' => $requirement->is_mandatory,
                'scope' => $requirement->scope,
                'client_instructions' => $requirement->client_instructions,
                'internal_notes' => $requirement->internal_notes,
                'needs_review' => $requirement->needs_review,
                'min_investment_amount' => $requirement->min_investment_amount === null ? null : (float) $requirement->min_investment_amount,
                'max_age_days' => $requirement->max_age_days,
                'template_path' => $requirement->template_path,
                'template_url' => $requirement->template_url,
                'sort_order' => $requirement->sort_order,
                'is_active' => $requirement->is_active,
            ])->values()->all(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function windowHistory(GrantProgram $program): array
    {
        return $program->windowChanges()->with('user:id,name')->limit(50)->get()
            ->map(fn (GrantProgramChange $change): array => [
                'id' => $change->id,
                'field' => GrantProgramChange::FIELDS[$change->field] ?? $change->field,
                'from' => $change->old_value,
                'to' => $change->new_value,
                'source' => $change->source,
                'note' => $change->note,
                'author' => $change->user->name ?? (str_starts_with($change->field, 'read_') ? 'Lettura automatica' : null),
                'at' => $change->created_at?->timezone('Europe/Rome')->format('d/m/Y H:i'),
            ])->values()->all();
    }

    /**
     * La pagina letta dal radar dice altro? Si avvisa, non si sovrascrive.
     *
     * @return array<int, string>
     */
    private function sourceWarnings(GrantProgram $program): array
    {
        $item = $program->radarItem;

        // La stessa pagina, se è fra le fonti, si confronta già lì.
        if ($item === null || $program->sources()->where('url', $item->url)->whereNotNull('last_success_at')->exists()) {
            return [];
        }

        $warnings = [];
        $read = $item->programStatus();
        $here = $program->effectiveStatus();

        // Una pagina che dice «aperto» non smentisce una data passata.
        if ($read !== null && $read !== $here && ! ($read === GrantProgramStatus::Open && $program->hasPassedDeadline())) {
            $warnings[] = sprintf('La pagina letta dal radar indica lo stato «%s», qui è «%s».', $read->label(), $here->label());
        }

        if ($item->deadline_on !== null && $item->deadline_on->toDateString() !== $program->window_closes_at?->toDateString()) {
            $warnings[] = sprintf(
                'La pagina letta dal radar indica come scadenza il %s, qui: %s.',
                $item->deadline_on->format('d/m/Y'),
                lcfirst($program->deadlineText())
            );
        }

        return $warnings;
    }

    /**
     * Opzioni delle tendine, prese dagli enum: così l'interfaccia non può
     * offrire un valore che il database non accetta.
     *
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'options' => [
                'aid_schemes' => AidScheme::options(),
                'aid_forms' => AidForm::options(),
                'statuses' => GrantProgramStatus::options(),
                'deadline_types' => GrantDeadlineType::options(),
                'company_sizes' => CompanySizeClass::options(),
                'ownership' => GrantProgram::OWNERSHIP,
                'territory_levels' => GrantProgram::TERRITORY_LEVELS,
                'selection_modes' => GrantProgram::SELECTION_MODES,
                'needs' => NeedCategory::options(),
                'tags' => app(GrantFieldCatalog::class)->platformTags(),
                'rule_types' => GrantRuleType::options(),
                'rule_required_params' => collect(GrantRuleType::cases())
                    ->mapWithKeys(fn (GrantRuleType $type): array => [
                        $type->value => $type->requiredParams(),
                    ])->all(),
                'severities' => RuleSeverity::options(),
                'spending_constraints' => SpendingConstraint::options(),
                'appraisals' => GrantProgram::APPRAISALS,
                'reporting_rules' => GrantProgram::REPORTING_RULES,
                'incentive_events' => GrantProgram::INCENTIVE_EVENTS,
                'phases' => GrantPhase::options(),
                'document_types' => DocumentType::query()
                    ->active()
                    ->orderBy('name')
                    ->get()
                    ->map(fn (DocumentType $type): array => $type->option())
                    ->all(),
            ],
        ];
    }
}
