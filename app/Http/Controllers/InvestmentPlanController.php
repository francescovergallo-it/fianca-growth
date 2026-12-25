<?php

namespace App\Http\Controllers;

use App\Models\ClientDocument;
use App\Models\DocumentType;
use App\Models\GrantApplication;
use App\Models\InvestmentPlanVersion;
use App\Models\Supplier;
use App\Rules\FourDigitYear;
use App\Services\Grants\InvestmentPlanExporter;
use App\Services\Grants\InvestmentPlanImporter;
use App\Services\Grants\InvestmentPlanService;
use App\Support\ItalianNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Piano investimenti di una pratica.
 *
 * Controller sottile: la regola «il piano non si sovrascrive» vive in
 * InvestmentPlanService, perché dovrà valere anche per l'import da Excel e
 * per l'estrazione assistita dalla domanda presentata.
 */
class InvestmentPlanController extends Controller
{
    public function __construct(
        private readonly InvestmentPlanService $plans,
        private readonly InvestmentPlanExporter $exporter,
        private readonly InvestmentPlanImporter $importer,
    ) {}

    /**
     * Il piano su carta intestata, in PDF.
     *
     * L'intestazione arriva dal partial condiviso, quindi e' quella dello
     * studio corrente: lo stesso documento generato per due studi diversi
     * esce con due intestazioni diverse.
     */
    public function exportPdf(
        Request $request,
        GrantApplication $grantApplication,
        InvestmentPlanVersion $planVersion
    ) {
        Gate::authorize('view', $grantApplication);

        $binary = $this->exporter->pdf($planVersion, $request->user());

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            // «inline» apre il PDF nel browser, da dove si stampa.
            'Content-Disposition' => ($request->boolean('stampa') ? 'inline' : 'attachment').'; filename="'.$this->exporter->filename($planVersion).'"',
        ]);
    }

    /**
     * Il modello Excel da far compilare.
     *
     * Esiste perche' l'alternativa e' spiegare le colonne per telefono ogni
     * volta, e un foglio con le colonne sbagliate fa fallire l'import senza
     * che chi l'ha scritto capisca cosa manca. La seconda scheda elenca i
     * capitoli ammessi dal bando, con il codice da ricopiare.
     */
    public function template(GrantApplication $grantApplication)
    {
        Gate::authorize('view', $grantApplication);

        /*
         * File temporaneo con nome proprio, non `tempnam(...).'.xlsx'`.
         *
         * Quella forma lascia sul disco anche il file senza estensione creato
         * da tempnam: uno ogni download, e nessuno lo cancella mai.
         */
        $cartella = storage_path('app/tmp');
        File::ensureDirectoryExists($cartella);

        $path = $cartella.'/piano-'.Str::uuid()->toString().'.xlsx';

        $this->importer->writeTemplate($grantApplication, $path);

        return response()->download(
            $path,
            'modello-piano-investimenti-'.mb_strtolower($grantApplication->code).'.xlsx'
        )->deleteFileAfterSend();
    }

    /**
     * Che cosa succederebbe importando il foglio: non salva niente.
     */
    public function previewImport(Request $request, GrantApplication $grantApplication): JsonResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $this->validateImport($request);

        try {
            $preview = $this->importer->preview($grantApplication, $data['path'], $data['mapping'], $data['excluded']);
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            ...Arr::only($preview, ['columns', 'mapping', 'missing', 'rows', 'total']),
            'fields' => InvestmentPlanImporter::FIELDS,
        ]);
    }

    /**
     * Importa un piano da foglio Excel: crea una BOZZA, o non salva niente.
     */
    public function import(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $data = $this->validateImport($request);

        try {
            $esito = $this->importer->import($grantApplication, $data['path'], $request->user(), $data['mapping'], $data['excluded']);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', sprintf(
            '%d voci importate in una bozza da confermare (%s €).',
            $esito['imported'],
            number_format($esito['total'], 2, ',', '.')
        ));
    }

    /**
     * @return array{path: string, mapping: array<string, int>|null, excluded: array<int, int>}
     */
    private function validateImport(Request $request): array
    {
        $data = $request->validate([
            // Un CSV è testo semplice: dal contenuto risulta «txt».
            'file' => ['required', 'file', 'extensions:xlsx,xls,ods,csv', 'mimes:xlsx,xls,ods,csv,txt', 'max:5120'],
            'mapping' => ['nullable', 'array:'.implode(',', array_keys(InvestmentPlanImporter::FIELDS))],
            'mapping.*' => ['nullable', 'integer', 'min:0', 'max:500'],
            'excluded' => ['nullable', 'array', 'max:5000'],
            'excluded.*' => ['integer', 'min:1'],
        ], [
            'file.required' => 'Scegli il foglio di calcolo.',
            'file.extensions' => 'Il file deve essere un foglio Excel, ODS o CSV.',
            'file.mimes' => 'Il file deve essere un foglio Excel, ODS o CSV.',
            'file.max' => 'Il file è troppo grande: al massimo 5 MB.',
        ], ['file' => 'foglio di calcolo']);

        return [
            'path' => (string) $request->file('file')->getRealPath(),
            'mapping' => isset($data['mapping'])
                ? array_map(intval(...), array_filter($data['mapping'], fn (mixed $column): bool => $column !== null))
                : null,
            'excluded' => array_map(intval(...), $data['excluded'] ?? []),
        ];
    }

    public function index(GrantApplication $grantApplication): Response
    {
        Gate::authorize('view', $grantApplication);

        $grantApplication->load([
            'client:id,company_name',
            'program:id,name',
            'program.expenseCategories',
            'planVersions.items.category',
            'planVersions.items.supplier',
            'planVersions.items.quoteDocument:id,title',
            'planVersions.creator:id,name',
            'planVersions.confirmer:id,name',
        ]);

        $current = $grantApplication->planVersions
            ->firstWhere(fn (InvestmentPlanVersion $version): bool => $version->is_current && ! $version->is_draft);

        return Inertia::render('Grants/Plan/Index', [
            'application' => [
                'id' => $grantApplication->id,
                'code' => $grantApplication->code,
                'client_id' => $grantApplication->client_id,
                'client_name' => $grantApplication->client?->company_name,
                'program_name' => $grantApplication->program?->name,
                'status_label' => $grantApplication->status->label(),
                'is_submitted' => $grantApplication->submitted_at !== null,
                'admitted_investment_amount' => $grantApplication->admitted_investment_amount,
                'planned_investment_amount' => $grantApplication->planned_investment_amount,
            ],
            'versions' => $grantApplication->planVersions
                ->map(fn (InvestmentPlanVersion $version): array => $this->versionPayload($version))
                ->values()
                ->all(),
            'currentVersionId' => $current?->id,
            'categories' => $grantApplication->program?->expenseCategories
                ->where('is_active', true)
                ->map(fn ($category): array => [
                    'id' => $category->id,
                    'code' => $category->code,
                    'name' => $category->name,
                    'min_share_percent' => $category->min_share_percent,
                    'max_share_percent' => $category->max_share_percent,
                    'min_amount' => $category->min_amount,
                    'max_amount' => $category->max_amount,
                ])->values()->all() ?? [],
            'suppliers' => Supplier::query()
                ->where('client_id', $grantApplication->client_id)
                ->orderBy('name')
                ->get(['id', 'name', 'vat_number'])
                ->all(),
            'quoteDocuments' => $this->quoteDocuments($grantApplication),
            'kindOptions' => InvestmentPlanVersion::kindOptions(),
            'can' => [
                'manage' => Gate::allows('update', $grantApplication),
            ],
        ]);
    }

    public function store(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $validated = $this->validatePayload($request, $grantApplication);

        try {
            $this->plans->createVersion(
                application: $grantApplication,
                kind: $validated['kind'],
                items: $validated['items'] ?? [],
                actor: $request->user(),
                reason: $validated['reason'] ?? null,
                isDraft: $request->boolean('is_draft'),
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', $request->boolean('is_draft')
            ? 'Bozza salvata: il piano vigente non è cambiato.'
            : 'Versione del piano salvata.');
    }

    public function update(
        Request $request,
        GrantApplication $grantApplication,
        InvestmentPlanVersion $planVersion
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $validated = $this->validatePayload($request, $grantApplication, requireKind: false);

        try {
            $this->plans->updateItems($planVersion, $validated['items'] ?? [], $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Piano aggiornato.');
    }

    public function confirm(
        Request $request,
        GrantApplication $grantApplication,
        InvestmentPlanVersion $planVersion
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $data = $request->validate([
            'kind' => ['nullable', Rule::in(array_keys(InvestmentPlanVersion::kindOptions()))],
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->plans->confirmDraft($planVersion, $request->user(), $data['kind'] ?? null, $data['reason'] ?? null);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Bozza confermata: è il piano vigente.');
    }

    public function destroy(
        GrantApplication $grantApplication,
        InvestmentPlanVersion $planVersion
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        try {
            $this->plans->discardDraft($planVersion);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Bozza eliminata.');
    }

    /**
     * Confronto fra due versioni.
     *
     * Senza un confronto leggibile, «il piano è cambiato» non dice a nessuno
     * cosa è cambiato.
     */
    public function compare(Request $request, GrantApplication $grantApplication): Response
    {
        Gate::authorize('view', $grantApplication);

        $validated = $request->validate([
            'from' => ['required', 'integer'],
            'to' => ['required', 'integer'],
        ]);

        // Le versioni devono appartenere a QUESTA pratica: altrimenti si
        // confronterebbero piani di aziende diverse.
        $from = $grantApplication->planVersions()->whereKey($validated['from'])->firstOrFail();
        $to = $grantApplication->planVersions()->whereKey($validated['to'])->firstOrFail();

        return Inertia::render('Grants/Plan/Compare', [
            'application' => [
                'id' => $grantApplication->id,
                'code' => $grantApplication->code,
                'client_name' => $grantApplication->client?->company_name,
                'program_name' => $grantApplication->program?->name,
                'status_label' => $grantApplication->status->label(),
            ],
            'from' => $this->versionPayload($from->load(['items.category', 'items.supplier'])),
            'to' => $this->versionPayload($to->load(['items.category', 'items.supplier'])),
            'rows' => $this->plans->compare($from, $to),
        ]);
    }

    /**
     * Crea un fornitore per l'azienda della pratica.
     *
     * Sta qui e non in un controller suo perché il fornitore si inserisce
     * mentre si compila il piano: costringere a uscire dalla pagina per
     * crearlo è il modo più sicuro per farlo scrivere a mano nella
     * descrizione.
     */
    public function storeSupplier(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'vat_number' => ['nullable', 'string', 'max:30'],
            'fiscal_code' => ['nullable', 'string', 'max:30'],
            'city' => ['nullable', 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:5'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);

        $supplier = $this->plans->findOrCreateSupplier(
            clientId: (int) $grantApplication->client_id,
            data: $validated,
            actor: $request->user(),
        );

        return back()->with(
            'success',
            $supplier->wasRecentlyCreated
                ? 'Fornitore aggiunto.'
                : 'Il fornitore era già in anagrafica: ho usato quello esistente.'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(
        Request $request,
        GrantApplication $application,
        bool $requireKind = true
    ): array {
        $categoryIds = $application->program?->expenseCategories()->pluck('id')->all() ?? [];
        $supplierIds = Supplier::query()
            ->where('client_id', $application->client_id)
            ->pluck('id')
            ->all();

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), [
            'items.*.planned_amount',
        ]));

        return $request->validate([
            'kind' => [
                $requireKind ? 'required' : 'nullable',
                Rule::in(array_keys(InvestmentPlanVersion::kindOptions())),
            ],
            'reason' => ['nullable', 'string', 'max:2000'],

            'items' => ['array'],
            // Il capitolo deve appartenere al bando DI QUESTA pratica:
            // `exists` da solo lascerebbe scegliere un capitolo di un altro
            // bando, e la bussola calcolerebbe quote su categorie estranee.
            'items.*.grant_expense_category_id' => ['required', 'integer', Rule::in($categoryIds)],
            'items.*.description' => ['required', 'string', 'max:500'],
            'items.*.planned_amount' => ['required', 'numeric', 'min:0'],
            // Stessa ragione: un fornitore di un altro cliente non deve
            // comparire sul piano di questo.
            'items.*.supplier_id' => ['nullable', 'integer', Rule::in($supplierIds)],
            'items.*.quote_document_id' => ['nullable', 'integer', Rule::in($this->quoteDocuments($application)->pluck('id'))],
            'items.*.quote_reference' => ['nullable', 'string', 'max:255'],
            'items.*.expected_invoice_date' => ['nullable', 'date', new FourDigitYear],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
            'items.*.sort_order' => ['nullable', 'integer', 'min:0'],
            // Da quale riga del piano è stata copiata: serve a portarsi dietro
            // le fatture anche se la descrizione cambia. Un id estraneo non ha
            // effetto: si cercano solo voci di questa pratica.
            'items.*.previous_item_id' => ['nullable', 'integer'],
        ], [
            'items.*.grant_expense_category_id.in' => 'Il capitolo di spesa non appartiene al bando di questa pratica.',
            'items.*.quote_document_id.in' => "Il preventivo scelto non è nell'archivio di quest'azienda.",
            'items.*.supplier_id.in' => "Il fornitore non è in anagrafica per quest'azienda.",
        ]);
    }

    /**
     * I documenti dell'azienda che si possono collegare come preventivo.
     *
     * Quelli già collegati restano anche se sostituiti da una versione nuova.
     *
     * @return Collection<int, array{id: int, label: string}>
     */
    private function quoteDocuments(GrantApplication $application): Collection
    {
        return ClientDocument::query()
            ->where('client_id', $application->client_id)
            ->where(fn ($query) => $query->where('is_current', true)
                ->orWhereIn('id', $application->planVersions()->join('investment_plan_items', 'investment_plan_items.investment_plan_version_id', '=', 'investment_plan_versions.id')
                    ->whereNotNull('quote_document_id')->select('quote_document_id')))
            ->whereDoesntHave('documentType', fn ($query) => $query->whereIn('code', DocumentType::RESERVED_CODES))
            ->with('documentType:id,name')
            ->orderByDesc('id')
            ->get()
            ->map(fn (ClientDocument $document): array => [
                'id' => (int) $document->id,
                'label' => $document->title.($document->documentType === null ? '' : " ({$document->documentType->name})"),
            ])
            ->toBase();
    }

    /**
     * @return array<string, mixed>
     */
    private function versionPayload(InvestmentPlanVersion $version): array
    {
        return [
            'id' => $version->id,
            'version_number' => $version->version_number,
            'kind' => $version->kind,
            'kind_label' => $version->kindLabel(),
            'source_label' => $version->sourceLabel(),
            'effective_from' => $version->effective_from?->toDateString(),
            'reason' => $version->reason,
            'is_current' => $version->is_current,
            'is_draft' => $version->is_draft,
            'can_edit' => $this->plans->isEditable($version),
            'created_by_name' => $version->creator?->name,
            'confirmed_by_name' => $version->confirmer?->name,
            'confirmed_at' => $version->confirmed_at?->toDateTimeString(),
            'created_at' => $version->created_at?->toDateTimeString(),
            'total_planned' => $version->totalPlanned(),
            'items' => $version->items->map(fn ($item): array => [
                'id' => $item->id,
                'previous_item_id' => $item->previous_item_id,
                'grant_expense_category_id' => $item->grant_expense_category_id,
                'category_code' => $item->category?->code,
                'category_name' => $item->category?->name,
                'description' => $item->description,
                'planned_amount' => $item->planned_amount,
                'supplier_id' => $item->supplier_id,
                'supplier_name' => $item->supplier?->name,
                'quote_reference' => $item->quote_reference,
                'quote_document_id' => $item->quote_document_id,
                'quote_document_title' => $item->quoteDocument?->title,
                'expected_invoice_date' => $item->expected_invoice_date?->toDateString(),
                'notes' => $item->notes,
                'sort_order' => $item->sort_order,
            ])->values()->all(),
        ];
    }
}
