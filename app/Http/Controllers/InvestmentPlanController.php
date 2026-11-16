<?php

namespace App\Http\Controllers;

use App\Models\GrantApplication;
use App\Models\InvestmentPlanVersion;
use App\Models\Supplier;
use App\Services\Grants\InvestmentPlanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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
    public function __construct(private readonly InvestmentPlanService $plans) {}

    public function index(GrantApplication $grantApplication): Response
    {
        Gate::authorize('view', $grantApplication);

        $grantApplication->load([
            'client:id,company_name',
            'program:id,name',
            'program.expenseCategories',
            'planVersions.items.category',
            'planVersions.items.supplier',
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
                    'max_amount' => $category->max_amount,
                ])->values()->all() ?? [],
            'suppliers' => Supplier::query()
                ->where('client_id', $grantApplication->client_id)
                ->orderBy('name')
                ->get(['id', 'name', 'vat_number'])
                ->all(),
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
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Versione del piano salvata.');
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

        try {
            $this->plans->confirmDraft($planVersion, $request->user());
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
            ],
            'from' => $this->versionPayload($from->load('items.category')),
            'to' => $this->versionPayload($to->load('items.category')),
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
            'items.*.quote_reference' => ['nullable', 'string', 'max:255'],
            'items.*.expected_invoice_date' => ['nullable', 'date'],
            'items.*.notes' => ['nullable', 'string', 'max:1000'],
            'items.*.sort_order' => ['nullable', 'integer', 'min:0'],
        ], [
            'items.*.grant_expense_category_id.in' => 'Il capitolo di spesa non appartiene al bando di questa pratica.',
            'items.*.supplier_id.in' => "Il fornitore non è in anagrafica per quest'azienda.",
        ]);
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
            'created_by_name' => $version->creator?->name,
            'confirmed_by_name' => $version->confirmer?->name,
            'confirmed_at' => $version->confirmed_at?->toDateTimeString(),
            'created_at' => $version->created_at?->toDateTimeString(),
            'total_planned' => $version->totalPlanned(),
            'items' => $version->items->map(fn ($item): array => [
                'id' => $item->id,
                'grant_expense_category_id' => $item->grant_expense_category_id,
                'category_code' => $item->category?->code,
                'category_name' => $item->category?->name,
                'description' => $item->description,
                'planned_amount' => $item->planned_amount,
                'supplier_id' => $item->supplier_id,
                'supplier_name' => $item->supplier?->name,
                'quote_reference' => $item->quote_reference,
                'expected_invoice_date' => $item->expected_invoice_date?->toDateString(),
                'notes' => $item->notes,
                'sort_order' => $item->sort_order,
            ])->values()->all(),
        ];
    }
}
