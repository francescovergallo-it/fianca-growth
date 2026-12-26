<?php

namespace App\Http\Controllers;

use App\Enums\ExpenseNature;
use App\Enums\InvoicingMode;
use App\Enums\ProcurementDocumentRole;
use App\Enums\TechnicalRequirementStatus;
use App\Models\ClientDocument;
use App\Models\DocumentIntake;
use App\Models\ExpenseLine;
use App\Models\ExpenseLineAllocation;
use App\Models\ExpensePayment;
use App\Models\ExpenseTaxonomySubcategory;
use App\Models\GrantApplication;
use App\Models\GrantApplicationTechnicalRequirement;
use App\Models\GrantProgram;
use App\Models\ImportBatch;
use App\Models\IntegrationRequest;
use App\Models\IntegrationRequestItem;
use App\Models\Procurement;
use App\Models\ProcurementDocument;
use App\Models\SupplierRelease;
use App\Models\VariationRequest;
use App\Rules\FourDigitYear;
use App\Services\Documents\Import\PracticeImportProgress;
use App\Services\Documents\ImportBatchService;
use App\Services\Documents\Intake\DocumentIntakeService;
use App\Services\Grants\ArchivedInvoiceService;
use App\Services\Grants\IntegrationRequestService;
use App\Services\Grants\MatchingService;
use App\Services\Grants\PaymentProofService;
use App\Services\Grants\PracticeFactsService;
use App\Services\Grants\ProcurementService;
use App\Services\Grants\RegionalSummarySheet;
use App\Services\Grants\SupplierReleaseService;
use App\Services\Grants\TechnicalRequirementService;
use App\Services\Grants\VariationRequestService;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Il dossier di rendicontazione di una pratica.
 *
 * Una pagina sola per le cose che si guardano insieme: gli acquisti con il loro
 * ciclo documentale, la coda delle righe da abbinare, i titoli tecnici, le
 * richieste d'integrazione e quello che entrerebbe nel riepilogo per l'ente.
 *
 * Il controller non decide niente: ogni regola sta nei servizi, che sono
 * coperti dai loro test. Qui si leggono gli input, si chiama il servizio, e
 * l'errore che il servizio solleva **si mostra com'è** — i messaggi dei servizi
 * sono scritti per chi deve rimediare, e riformularli li impoverirebbe.
 *
 * Gli oggetti che non hanno la pratica nell'URL (un'imputazione, un
 * pagamento, un elemento d'integrazione) si controllano a mano con
 * `appartiene()`: senza, cambiando un numero si confermerebbe l'imputazione
 * di un'altra pratica.
 */
class ReportingDossierController extends Controller
{
    public function __construct(
        private readonly ProcurementService $procurements,
        private readonly MatchingService $matching,
        private readonly PaymentProofService $payments,
        private readonly TechnicalRequirementService $technical,
        private readonly IntegrationRequestService $integrations,
        private readonly RegionalSummarySheet $summary,
        private readonly SupplierReleaseService $releases,
        private readonly VariationRequestService $variations,
        private readonly ImportBatchService $importBatches,
    ) {}

    public function index(Request $request, GrantApplication $grantApplication): Response
    {
        Gate::authorize('view', $grantApplication);

        $grantApplication->load(['client:id,company_name,ai_processing_consent', 'program']);

        $acquisti = $grantApplication->procurements()
            ->with(['supplier', 'subcategory', 'documents', 'expenses.payments'])
            ->get()
            ->map(fn (Procurement $a): array => $this->procurements->summary($a))
            ->values()
            ->all();

        return Inertia::render('Grants/Dossier/Index', [
            'application' => $this->intestazione($grantApplication),
            'procurements' => $acquisti,
            'queue' => $this->matching->pendingQueue($grantApplication->id),
            'technical' => $this->technical->checklist($grantApplication),
            'integrations' => $this->integrations->summary($grantApplication),
            'regional' => $this->summary->preview($grantApplication),
            'planItems' => $this->vociDiPiano($grantApplication),
            'variations' => $this->variations->openFor($grantApplication),

            /*
             * Gli import della pratica, con quello che è già usato.
             *
             * «Già usato» è il numero che decide se l'annullamento è ancora
             * possibile: dirlo prima evita di premere «annulla» e scoprirlo
             * dal rifiuto.
             */
            // I file già portati per questa pratica, che aspettano una conferma.
            'waitingFiles' => DocumentIntake::query()->visibleTo($request->user())
                ->where('grant_application_id', $grantApplication->id)
                ->withCount(['files as open_files' => fn ($query) => $query->open()])
                ->latest('id')->get()
                ->filter(fn (DocumentIntake $intake): bool => (int) $intake->getAttribute('open_files') > 0)
                ->map(fn (DocumentIntake $intake): array => ['id' => $intake->id, 'label' => $intake->label, 'files' => (int) $intake->getAttribute('open_files')])
                ->values()->all(),
            'upload' => app(DocumentIntakeService::class)->uploadLimits(),
            'drive' => app(DocumentIntakeService::class)->readsDrive(),
            'importProgress' => app(PracticeImportProgress::class)->for($grantApplication),
            'importFacts' => app(PracticeFactsService::class)->overview($grantApplication),
            'archivedInvoices' => app(ArchivedInvoiceService::class)->pending($grantApplication),
            'aiConsent' => (bool) $grantApplication->client?->ai_processing_consent,
            'imports' => ImportBatch::query()
                ->where('grant_application_id', $grantApplication->id)
                ->with('creator:id,name')
                ->latest('id')
                ->limit(20)
                ->get()
                ->map(fn (ImportBatch $i): array => [
                    'id' => $i->id,
                    'source' => $i->source,
                    'source_label' => $i->source_label,
                    'status' => $i->status,
                    'status_label' => $i->statusLabel(),
                    'files_imported' => $i->files_imported,
                    'files_skipped' => $i->files_skipped,
                    'created_by' => $i->creator?->name,
                    'created_at' => $i->created_at?->toDateTimeString(),
                    'in_use' => $i->isPending() ? count($this->importBatches->documentsInUse($i)) : null,
                ])
                ->values()
                ->all(),
            'chapters' => $grantApplication->program
                ? $grantApplication->program->expenseCategories()
                    ->where('is_active', true)
                    ->orderBy('sort_order')
                    ->get(['id', 'code', 'name'])
                    ->map(fn ($c): array => ['id' => $c->id, 'name' => $c->label()])
                    ->values()
                    ->all()
                : [],
            'subcategories' => ExpenseTaxonomySubcategory::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn ($s): array => ['id' => $s->id, 'name' => $s->name])
                ->values()
                ->all(),

            /*
             * I giorni per rispondere a un'integrazione, se il bando li
             * dichiara: la pagina PROPONE il termine nel modulo, e chi registra
             * la PEC lo conferma o lo corregge. Senza il dato del bando il
             * campo resta vuoto: un termine calcolato su un numero inventato
             * farebbe organizzare il lavoro su una data che l'ente non
             * riconosce.
             */
            'integrationResponseDays' => $grantApplication->program?->integration_response_days,

            'options' => [
                'natures' => ExpenseNature::options(),
                'invoicingModes' => InvoicingMode::options(),
                'technicalStatuses' => TechnicalRequirementStatus::options(),
                'variationTypes' => VariationRequest::TYPES,
                'itemResponsibles' => IntegrationRequestItem::RESPONSIBLES,
            ],
            'can' => [
                'update' => Gate::allows('update', $grantApplication),
            ],
        ]);
    }

    public function show(GrantApplication $grantApplication, Procurement $procurement): Response
    {
        Gate::authorize('view', $grantApplication);

        $this->appartiene((int) $procurement->grant_application_id === (int) $grantApplication->id);

        $grantApplication->load(['client:id,company_name', 'program']);
        $procurement->load([
            'supplier', 'subcategory', 'planItem.category', 'planItem.supplier',
            'documents.document.documentType', 'expenses.payments', 'expenses.lines',
        ]);

        $bando = $grantApplication->program;

        $pagamenti = [];

        foreach ($procurement->expenses as $fattura) {
            foreach ($fattura->payments as $p) {
                $pagamenti[] = [
                    'id' => $p->id,
                    'invoice_number' => $fattura->invoice_number,
                    'amount' => (float) $p->amount,
                    'paid_at' => $p->paid_at->toDateString(),
                    'method' => $p->method,
                    'bank_reference' => $p->bank_reference,
                    'verification_status' => $p->verification_status,
                    'is_verified' => $p->verification_status === ExpensePayment::VERIFICATION_VERIFIED,
                    'is_rejected' => $p->verification_status === ExpensePayment::VERIFICATION_REJECTED,
                    'verification_note' => $p->verification_note,
                    'review' => $this->payments->review($p, $grantApplication),
                ];
            }
        }

        $documenti = $procurement->documents
            ->map(fn (ProcurementDocument $r): array => [
                'id' => $r->id,
                'role' => $r->role->value,
                'role_label' => $r->role->label(),
                'title' => $r->document?->title,
                'type' => $r->document?->documentType?->name,
                'notes' => $r->notes,
            ])
            ->values()
            ->all();

        /*
         * I documenti allegabili: solo quelli dell'azienda della pratica.
         *
         * Il servizio rifiuterebbe comunque il documento di un'altra azienda,
         * ma offrirlo nell'elenco sarebbe proporre una scelta sbagliata per
         * poi rifiutarla.
         */
        $allegabili = ClientDocument::query()
            ->where('client_id', $grantApplication->client_id)
            ->with('documentType:id,name')
            ->orderByDesc('id')
            ->limit(300)
            ->get(['id', 'title', 'document_type_id'])
            ->map(fn (ClientDocument $d): array => [
                'id' => $d->id,
                'label' => trim(($d->documentType->name ?? 'Documento').' — '.($d->title ?? '#'.$d->id)),
            ])
            ->values()
            ->all();

        return Inertia::render('Grants/Dossier/Show', [
            'application' => $this->intestazione($grantApplication),
            'procurement' => $this->procurements->summary($procurement),
            'comparison' => $this->matching->comparison($procurement),
            'documents' => $documenti,
            'payments' => $pagamenti,
            'leasePlan' => $procurement->nature === ExpenseNature::Leasing
                ? $this->payments->leasePlan($procurement)
                : null,
            'release' => $this->releases->requirement($procurement) + [
                'record' => $this->liberatoria($procurement),
            ],
            'attachable' => $allegabili,
            'roles' => ProcurementDocumentRole::options(),
            'can' => [
                'update' => Gate::allows('update', $grantApplication),
            ],
        ]);
    }

    // ------------------------------------------------------------------
    // Acquisti e documenti
    // ------------------------------------------------------------------

    public function storeProcurement(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['contract_amount']));

        $dati = $request->validate([
            'description' => ['required', 'string', 'max:500'],
            'investment_plan_item_id' => [
                'nullable', 'integer',
                Rule::exists('investment_plan_items', 'id'),
            ],
            'contract_amount' => ['nullable', 'numeric', 'min:0'],
            'nature' => ['nullable', Rule::enum(ExpenseNature::class)],
            'invoicing_mode' => ['nullable', Rule::enum(InvoicingMode::class)],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $acquisto = $this->procurements->create($grantApplication, $dati, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()
            ->route('grant-applications.dossier.show', [$grantApplication, $acquisto])
            ->with('success', 'Acquisto registrato: la checklist dei documenti è pronta.');
    }

    public function attachDocument(
        Request $request,
        GrantApplication $grantApplication,
        Procurement $procurement,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene((int) $procurement->grant_application_id === (int) $grantApplication->id);

        $dati = $request->validate([
            'client_document_id' => ['required', 'integer'],
            'role' => ['required', Rule::enum(ProcurementDocumentRole::class)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $documento = ClientDocument::query()->find($dati['client_document_id']);

        if ($documento === null) {
            return back()->with('error', 'Documento non trovato.');
        }

        try {
            $this->procurements->attach(
                $procurement,
                $documento,
                ProcurementDocumentRole::from($dati['role']),
                $request->user(),
                $dati['notes'] ?? null,
            );
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Documento allegato all\'acquisto.');
    }

    public function detachDocument(
        GrantApplication $grantApplication,
        Procurement $procurement,
        ProcurementDocument $procurementDocument,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene((int) $procurement->grant_application_id === (int) $grantApplication->id);

        $this->appartiene((int) $procurementDocument->procurement_id === (int) $procurement->id);

        $this->procurements->detach($procurementDocument);

        return back()->with('success', 'Documento staccato dall\'acquisto. Resta in archivio.');
    }

    // ------------------------------------------------------------------
    // Abbinamento
    // ------------------------------------------------------------------

    public function confirmAllocation(
        Request $request,
        GrantApplication $grantApplication,
        ExpenseLineAllocation $allocation,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene(
            (int) $allocation->line?->expense?->grant_application_id === (int) $grantApplication->id
        );

        try {
            $this->matching->confirm($allocation, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Imputazione confermata a tuo nome.');
    }

    public function allocateLine(
        Request $request,
        GrantApplication $grantApplication,
        ExpenseLine $expenseLine,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene(
            (int) $expenseLine->expense?->grant_application_id === (int) $grantApplication->id
        );

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['amount']));

        $dati = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0'],
            'investment_plan_item_id' => ['nullable', 'integer', Rule::exists('investment_plan_items', 'id')],
            'procurement_id' => [
                'nullable', 'integer',
                Rule::exists('procurements', 'id')->where('grant_application_id', $grantApplication->id),
            ],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->matching->allocate($expenseLine, $dati, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Riga imputata e confermata.');
    }

    // ------------------------------------------------------------------
    // Pagamenti
    // ------------------------------------------------------------------

    public function verifyPayment(
        Request $request,
        GrantApplication $grantApplication,
        ExpensePayment $expensePayment,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene(
            (int) $expensePayment->expense?->grant_application_id === (int) $grantApplication->id
        );

        $dati = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        try {
            $this->payments->verify($expensePayment, $request->user(), $dati['note'] ?? null);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pagamento verificato.');
    }

    public function rejectPayment(
        Request $request,
        GrantApplication $grantApplication,
        ExpensePayment $expensePayment,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene(
            (int) $expensePayment->expense?->grant_application_id === (int) $grantApplication->id
        );

        $dati = $request->validate(['reason' => ['required', 'string', 'max:1000']], [
            'reason.required' => 'Un pagamento si rifiuta con il motivo: senza, chi lo deve correggere non sa che cosa correggere.',
        ]);

        try {
            $this->payments->reject($expensePayment, $request->user(), $dati['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Pagamento rifiutato, con il motivo.');
    }

    // ------------------------------------------------------------------
    // Titoli tecnici
    // ------------------------------------------------------------------

    public function confirmTechnical(
        Request $request,
        GrantApplication $grantApplication,
        GrantApplicationTechnicalRequirement $requirement,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene((int) $requirement->grant_application_id === (int) $grantApplication->id);

        $this->technical->confirm($requirement, $request->user());

        return back()->with('success', 'Titolo confermato come requisito della pratica.');
    }

    public function transitionTechnical(
        Request $request,
        GrantApplication $grantApplication,
        GrantApplicationTechnicalRequirement $requirement,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene((int) $requirement->grant_application_id === (int) $grantApplication->id);

        $dati = $request->validate([
            'status' => ['required', Rule::enum(TechnicalRequirementStatus::class)],
            'not_needed_reason' => ['nullable', 'string', 'max:2000'],
            'protocol_reference' => ['nullable', 'string', 'max:255'],
            'actual_date' => ['nullable', 'date', new FourDigitYear],
        ]);

        try {
            $this->technical->transition(
                $requirement,
                TechnicalRequirementStatus::from($dati['status']),
                $request->user(),
                $dati,
            );
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Stato del titolo aggiornato.');
    }

    // ------------------------------------------------------------------
    // Integrazioni
    // ------------------------------------------------------------------

    public function provideItem(
        Request $request,
        GrantApplication $grantApplication,
        IntegrationRequestItem $item,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene(
            (int) $item->request?->grant_application_id === (int) $grantApplication->id
        );

        $dati = $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        $this->integrations->provideItem($item, null, $dati['note'] ?? null);

        return back()->with('success', 'Elemento segnato come fornito.');
    }

    public function dismissItem(
        Request $request,
        GrantApplication $grantApplication,
        IntegrationRequestItem $item,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene(
            (int) $item->request?->grant_application_id === (int) $grantApplication->id
        );

        $dati = $request->validate(['reason' => ['required', 'string', 'max:1000']], [
            'reason.required' => 'Un elemento si scarta con il motivo: fra un mese «non serviva» senza spiegazione non si distingue da una dimenticanza.',
        ]);

        try {
            $this->integrations->dismissItem($item, $dati['reason']);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Elemento scartato, con il motivo.');
    }

    public function markIntegrationSent(
        GrantApplication $grantApplication,
        IntegrationRequest $integrationRequest,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene((int) $integrationRequest->grant_application_id === (int) $grantApplication->id);

        try {
            $this->integrations->markSent($integrationRequest);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Risposta all\'integrazione segnata come inviata.');
    }

    public function storeIntegration(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $dati = $request->validate([
            'received_at' => ['required', 'date', 'before_or_equal:today', new FourDigitYear],
            'due_date' => ['nullable', 'date', 'after_or_equal:received_at', new FourDigitYear],
            'subject' => ['nullable', 'string', 'max:255'],
            'portal_reference' => ['nullable', 'string', 'max:255'],
        ], [
            'received_at.required' => 'Serve la data di ricezione della PEC: il termine decorre da lì.',
            'due_date.after_or_equal' => 'Il termine non può essere prima della ricezione.',
        ]);

        try {
            $this->integrations->create($grantApplication, [
                'received_at' => Carbon::parse($dati['received_at']),
                'due_date' => filled($dati['due_date'] ?? null) ? Carbon::parse($dati['due_date']) : null,
                'subject' => $dati['subject'] ?? null,
                'portal_reference' => $dati['portal_reference'] ?? null,
            ], $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Richiesta d\'integrazione registrata: aggiungi gli elementi da fornire.');
    }

    public function addIntegrationItem(
        Request $request,
        GrantApplication $grantApplication,
        IntegrationRequest $integrationRequest,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $this->appartiene((int) $integrationRequest->grant_application_id === (int) $grantApplication->id);

        $dati = $request->validate([
            'description' => ['required', 'string', 'max:1000'],
            'responsible' => ['required', Rule::in(array_keys(IntegrationRequestItem::RESPONSIBLES))],
        ]);

        try {
            $this->integrations->addItem($integrationRequest, $dati);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Elemento aggiunto alla richiesta.');
    }

    public function suggestTechnical(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $creati = $this->technical->suggestFromPlan($grantApplication);

        return back()->with('success', count($creati) === 0
            ? 'Nessun titolo nuovo da suggerire: le voci del piano sono già state guardate.'
            : sprintf('%d titoli suggeriti dal piano: sono suggerimenti, confermali uno per uno.', count($creati)));
    }

    // ------------------------------------------------------------------
    // Riepilogo per l'ente
    // ------------------------------------------------------------------

    public function downloadSummary(GrantApplication $grantApplication): BinaryFileResponse
    {
        Gate::authorize('export', $grantApplication);

        $percorso = tempnam(sys_get_temp_dir(), 'riepilogo-').'.xlsx';

        $this->summary->write($grantApplication, $percorso);

        $nome = sprintf('riepilogo-%s.xlsx', $grantApplication->code ?? $grantApplication->id);

        return response()->download($percorso, $nome)->deleteFileAfterSend();
    }

    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function intestazione(GrantApplication $pratica): array
    {
        return [
            'id' => $pratica->id,
            'code' => $pratica->code,
            'client_id' => $pratica->client_id,
            'client_name' => $pratica->client?->company_name,
            'program_name' => $pratica->program?->name,
            'status_label' => $pratica->status->label(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function vociDiPiano(GrantApplication $pratica): array
    {
        $versione = $pratica->planVersions()
            ->where('is_current', true)
            ->where('is_draft', false)
            ->with('items')
            ->first();

        if ($versione === null) {
            return [];
        }

        return $versione->items
            ->map(fn ($v): array => [
                'id' => $v->id,
                'description' => $v->description,
                'planned_amount' => (float) $v->planned_amount,
            ])
            ->values()
            ->all();
    }

    /**
     * La liberatoria dell'acquisto, se è stata aperta.
     *
     * Il token NON si manda alla pagina: chi lo vede potrebbe caricare al
     * posto del fornitore. La pagina sa solo se un link è attivo e fino a
     * quando.
     *
     * @return array<string, mixed>|null
     */
    private function liberatoria(Procurement $acquisto): ?array
    {
        $r = SupplierRelease::query()->where('procurement_id', $acquisto->id)->first();

        if ($r === null) {
            return null;
        }

        return [
            'status' => $r->status,
            'status_label' => $r->statusLabel(),
            'sent_to_email' => $r->sent_to_email,
            'sent_at' => $r->sent_at?->toDateString(),
            'received_at' => $r->received_at?->toDateString(),
            'has_signed_document' => $r->signed_document_id !== null,
            'link_active' => $r->tokenIsValid(),
            'link_expires_at' => $r->upload_token_expires_at?->toDateString(),
            'notes' => $r->notes,
            'is_settled' => $r->isSettled(),
            'official_model' => $this->modelloUfficiale($acquisto->application?->program),
        ];
    }

    /**
     * Il modello dell'ente: il file collegato al bando, o il suo link.
     *
     * @return array{file_url: string|null, file_name: string|null, url: string|null}|null
     */
    private function modelloUfficiale(?GrantProgram $bando): ?array
    {
        if ($bando === null || ($bando->supplier_release_file_path === null && blank($bando->supplier_release_url))) {
            return null;
        }

        return [
            'file_url' => $bando->supplier_release_file_path === null
                ? null
                : route('grant-programs.release-model.download', $bando),
            'file_name' => $bando->supplier_release_file_name,
            'url' => $bando->supplier_release_url,
        ];
    }

    /**
     * Un oggetto che non ha la pratica nell'URL deve appartenerle.
     *
     * 404 e non 403: dire «esiste ma non è tuo» conferma che esiste.
     */
    private function appartiene(bool $condizione): void
    {
        if (! $condizione) {
            abort(404);
        }
    }
}
