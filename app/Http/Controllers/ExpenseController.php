<?php

namespace App\Http\Controllers;

use App\Enums\ClientNotice;
use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\ExpensePayment;
use App\Models\GrantApplication;
use App\Models\Supplier;
use App\Rules\FourDigitYear;
use App\Services\Ai\AiGateway;
use App\Services\Drive\DriveCopyService;
use App\Services\Grants\AidEstimator;
use App\Services\Grants\CompassService;
use App\Services\Grants\ExpenseCategorySuggester;
use App\Services\Grants\ExpenseService;
use App\Services\Grants\InvoiceCodeCheck;
use App\Services\Grants\InvoiceImporter;
use App\Services\Grants\SpendingLimitCheck;
use App\Services\Grants\SpendingOverview;
use App\Services\Grants\SpendingSummary;
use App\Services\Notifications\ClientNotifier;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Spese della pratica e bussola.
 *
 * La pagina mostra insieme i numeri e le spese, perché separarli
 * costringerebbe l'operatore a tenere a mente il totale mentre classifica.
 */
class ExpenseController extends Controller
{
    public function __construct(
        private readonly ExpenseService $expenses,
        private readonly CompassService $compass,
        private readonly InvoiceImporter $importer,
        private readonly ExpenseCategorySuggester $suggester,
        private readonly DriveCopyService $driveCopies,
        private readonly InvoiceCodeCheck $codes,
        private readonly AiGateway $ai,
        private readonly SpendingLimitCheck $limits,
        private readonly SpendingSummary $spending,
        private readonly SpendingOverview $overview,
        private readonly AidEstimator $aid,
    ) {}

    public function index(Request $request, GrantApplication $grantApplication): Response
    {
        Gate::authorize('view', $grantApplication);

        $status = (string) $request->query('status', '');

        // Il bando si carica intero: la bussola ne legge regole, capitoli e
        // stato di validazione, non solo il nome.
        $grantApplication->load(['client:id,company_name', 'program']);

        $expenses = $grantApplication->expenses()
            ->with(['category', 'suggestedCategory', 'supplier', 'payments', 'lines', 'confirmer:id,name', 'planItem', 'driveCopy'])
            ->when(
                ExpenseStatus::tryFrom($status) !== null,
                fn ($query) => $query->where('status', $status)
            )
            ->get()
            ->map(fn (Expense $expense): array => $this->payload($expense, $grantApplication))
            ->values()
            ->all();

        $planVersion = $grantApplication->planVersions()
            ->where('is_current', true)
            ->where('is_draft', false)
            ->with(['items.category', 'items.supplier'])
            ->first();

        $compass = $this->compass->forApplication($grantApplication);
        $spending = $this->spending->forApplication($grantApplication);

        return Inertia::render('Grants/Expenses/Index', [
            'spending' => $spending,
            'overview' => $this->overview->build($grantApplication, $compass, $spending),
            // Sempre una stima: sulle spese confermate, e sul piano intero.
            'aidEstimate' => [
                'confirmed' => $this->aid->estimate($grantApplication, array_column($compass['categories'], 'confirmed', 'id')),
                'planned' => $this->aid->estimate(
                    $grantApplication,
                    array_column($compass['categories'], 'planned', 'id'),
                    'Nel piano manca la spesa prevista.',
                ),
            ],
            'application' => [
                'id' => $grantApplication->id,
                'code' => $grantApplication->code,
                'client_id' => $grantApplication->client_id,
                'client_name' => $grantApplication->client?->company_name,
                'program_name' => $grantApplication->program?->name,
                'status_label' => $grantApplication->status->label(),
                'cup' => $grantApplication->cup,
                'cig' => $grantApplication->cig,
            ],
            'expenses' => $expenses,
            'compass' => $compass,
            'filters' => ['status' => $status],
            'aiService' => $this->ai->serviceLabel(),
            'statusOptions' => ExpenseStatus::options(),
            'categories' => $grantApplication->program?->expenseCategories()
                ->where('is_active', true)
                ->orderBy('sort_order')
                ->get(['id', 'code', 'name'])
                ->all() ?? [],
            'suppliers' => Supplier::query()
                ->where('client_id', $grantApplication->client_id)
                ->orderBy('name')
                ->get(['id', 'name', 'vat_number'])
                ->all(),
            'planItems' => $planVersion?->items->map(fn ($item): array => [
                'id' => $item->id,
                'label' => sprintf(
                    '%s — %s (%s)',
                    $item->category?->label() ?? '?',
                    $item->description,
                    number_format((float) $item->planned_amount, 2, ',', '.')
                ),
                'grant_expense_category_id' => $item->grant_expense_category_id,
                'remaining' => round($item->remainingToInvoice(), 2),
            ])->values()->all() ?? [],
            'paymentMethods' => ExpensePayment::methodOptions(),
            'can' => [
                'manage' => Gate::allows('update', $grantApplication),
            ],
        ]);
    }

    /**
     * Import di una fattura elettronica.
     */
    public function importInvoice(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $maxKb = (int) config('finanza.documents.max_file_size_kb', 20480);

        $request->validate([
            'file' => ['required', 'file', 'max:'.$maxKb],
        ]);

        try {
            $result = $this->importer->import($grantApplication, $request->file('file'), $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        /*
         * Il messaggio dice COME e' stata letta.
         *
         * Da un tracciato XML i dati sono esatti e basta assegnare il
         * capitolo; da un PDF sono una bozza da confrontare col documento.
         * Un messaggio identico nei due casi farebbe confermare
         * un'estrazione automatica come se qualcuno l'avesse digitata
         * guardando la fattura.
         */
        $message = $result['method'] === 'ai'
            ? 'Fattura letta dal PDF con l\'AI. CONTROLLA GLI IMPORTI sul documento, '
                .'assegna il capitolo di spesa e poi confermala.'
            : 'Fattura importata dal tracciato elettronico. Assegna il capitolo di spesa e confermala.';

        $result['warnings'] = [
            ...$result['warnings'],
            ...array_column($this->limits->expense($grantApplication, $result['expense']), 'text'),
        ];

        if ($result['warnings'] !== []) {
            $message .= ' Da verificare: '.implode(' ', $result['warnings']);
        }

        if ($result['duplicates']->isNotEmpty()) {
            // Si segnala e non si blocca: una nota di credito può portare lo
            // stesso numero, e impedirlo renderebbe impossibile registrarla.
            $message .= sprintf(
                ' ATTENZIONE: ci sono già %d spese che sembrano la stessa fattura. Verifica prima di confermare.',
                $result['duplicates']->count()
            );
        }

        return back()->with(
            // Con avvisi di incoerenza il messaggio non e' un «successo»:
            // colorarlo di verde insegnerebbe a non leggerlo.
            $result['warnings'] !== [] ? 'warning' : 'success',
            $message
        );
    }

    /**
     * Registra una spesa a mano (fattura cartacea, PDF, scontrino).
     */
    public function store(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $validated = $this->validatePayload($request, $grantApplication);

        $duplicates = $this->expenses->findPossibleDuplicates($grantApplication, $validated);

        $preview = new Expense(Arr::except($validated, ['notes']));
        $notices = $this->limits->expense($grantApplication, $preview);

        if ($notices !== [] && ! $request->boolean('accept_warnings')) {
            return back()->with('spending_notices', $notices);
        }

        $this->expenses->create(
            application: $grantApplication,
            data: $validated,
            actor: $request->user(),
            source: Expense::SOURCE_MANUAL,
        );

        $message = 'Spesa registrata.';

        if ($duplicates->isNotEmpty()) {
            $message .= sprintf(
                ' ATTENZIONE: spese già registrate con lo stesso fornitore e numero: %d.',
                $duplicates->count()
            );
        }

        return back()->with($notices === [] ? 'success' : 'warning', trim($message.' '.implode(' ', array_column($notices, 'text'))));
    }

    public function update(
        Request $request,
        GrantApplication $grantApplication,
        Expense $expense
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $validated = $this->validatePayload($request, $grantApplication, required: false);

        $changed = $expense->replicate()->forceFill(['id' => $expense->id, ...$validated]);
        $notices = $this->limits->change($grantApplication, $expense, $changed);

        if ($notices !== [] && ! $request->boolean('accept_warnings')) {
            return back()->with('spending_notices', $notices);
        }

        try {
            $this->expenses->update($expense, $validated, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Spesa aggiornata.');
    }

    public function confirm(
        Request $request,
        GrantApplication $grantApplication,
        Expense $expense
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        try {
            $this->expenses->confirm($expense, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Spesa confermata: ora conta nella bussola.');
    }

    public function discard(
        Request $request,
        GrantApplication $grantApplication,
        Expense $expense
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'reason.required' => 'Indica il motivo dello scarto: serve in sede di controllo.',
        ]);

        try {
            $this->expenses->discard($expense, $validated['reason'], $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Spesa scartata.');
    }

    /**
     * Accetta il suggerimento del sistema sul capitolo.
     */
    public function acceptSuggestion(
        Request $request,
        GrantApplication $grantApplication,
        Expense $expense
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        try {
            $this->expenses->acceptSuggestion($expense, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Capitolo assegnato. La conferma della spesa è un passaggio separato.');
    }

    /**
     * Ricalcola i suggerimenti sulle spese non classificate.
     *
     * Serve dopo aver compilato il piano: i suggerimenti migliori nascono dal
     * confronto con le voci di piano, che all'import potevano non esistere.
     */
    public function refreshSuggestions(GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $updated = 0;

        foreach ($grantApplication->expenses()->whereNull('grant_expense_category_id')->get() as $expense) {
            $this->suggester->suggestFor($expense);
            $updated++;
        }

        return back()->with(
            'success',
            $updated > 0
                ? "Suggerimenti ricalcolati su {$updated} spese senza capitolo."
                : 'Tutte le spese hanno già un capitolo assegnato.'
        );
    }

    public function addPayment(
        Request $request,
        GrantApplication $grantApplication,
        Expense $expense
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['amount']));

        $validated = $request->validate([
            'paid_at' => ['required', 'date', new FourDigitYear],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['nullable', Rule::in(array_keys(ExpensePayment::methodOptions()))],
            'bank_reference' => ['nullable', 'string', 'max:255'],
            'has_grant_reference' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $notices = $this->limits->payment($grantApplication, new ExpensePayment($validated));

        if ($notices !== [] && ! $request->boolean('accept_warnings')) {
            return back()->with('spending_notices', $notices);
        }

        try {
            $this->expenses->addPayment($expense, $validated, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Pagamento registrato.');
    }

    /**
     * Scarica l'originale della fattura.
     *
     * In sede di controllo l'ente chiede il file firmato, non i dati estratti.
     */
    public function download(
        Request $request,
        GrantApplication $grantApplication,
        Expense $expense
    ): StreamedResponse {
        Gate::authorize('view', $grantApplication);

        abort_unless(
            (int) $expense->grant_application_id === (int) $grantApplication->id,
            404
        );

        abort_if($expense->path === null, 404, 'Questa spesa non ha un file allegato.');

        return Storage::disk((string) $expense->disk)
            ->download($expense->path, (string) $expense->original_filename);
    }

    /**
     * Dice al cliente che in fattura manca il CUP o il CIG.
     *
     * Parte solo da qui, quando lo decide chi segue la pratica: il controllo da
     * solo non scrive a nessuno.
     */
    public function notifyCodes(
        Request $request,
        GrantApplication $grantApplication,
        Expense $expense,
        ClientNotifier $notifier,
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);
        abort_unless((int) $expense->grant_application_id === (int) $grantApplication->id, 404);

        $data = $request->validate([
            'notice' => ['required', ClientNotice::rule()],
            'text' => ['nullable', 'string', 'max:1000'],
        ]);
        $problems = $this->codes->forClient($expense, $grantApplication);

        if ($problems === [] || $grantApplication->client === null || ! $grantApplication->status->isOpen()) {
            return back()->with('error', 'Su questa fattura non c\'è niente da dire al cliente.');
        }

        $email = ClientNotice::wantsEmail($data['notice']);

        if ($notifier->invoiceCodes($expense, $grantApplication->client, $problems, $email, $data['text'] ?? null) === 0) {
            return back()->with('error', 'Nessun messaggio inviato: il cliente l\'ha già ricevuto, oppure non ha ancora un accesso all\'Area Cliente.');
        }

        $expense->update(['codes_notified_at' => now()]);

        return back()->with('success', $email
            ? 'Cliente avvisato: lo vede in piattaforma e nel prossimo riepilogo email.'
            : 'Cliente avvisato in piattaforma.');
    }

    /**
     * Rimette in coda la copia della fattura sul Drive.
     */
    public function copyToDrive(GrantApplication $grantApplication, Expense $expense): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);
        abort_unless((int) $expense->grant_application_id === (int) $grantApplication->id, 404);

        return $this->driveCopies->request($expense) === null
            ? back()->with('error', 'Questa fattura non si può copiare sul Drive.')
            : back()->with('success', 'Copia sul Drive richiesta: parte entro qualche minuto.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(
        Request $request,
        GrantApplication $application,
        bool $required = true
    ): array {
        $categoryIds = $application->program?->expenseCategories()->pluck('id')->all() ?? [];

        $supplierIds = Supplier::query()
            ->where('client_id', $application->client_id)
            ->pluck('id')
            ->all();

        $planItemIds = $application->planVersions()
            ->where('is_current', true)
            ->where('is_draft', false)
            ->first()?->items()->pluck('id')->all() ?? [];

        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), [
            'taxable_amount',
            'vat_amount',
            'total_amount',
            'eligible_amount',
        ]));

        return $request->validate([
            // Il capitolo resta nullable anche qui: diventa obbligatorio alla
            // CONFERMA, non alla registrazione. Pretenderlo subito
            // costringerebbe a indovinare su una fattura appena arrivata.
            'grant_expense_category_id' => ['nullable', 'integer', Rule::in($categoryIds)],
            'investment_plan_item_id' => ['nullable', 'integer', Rule::in($planItemIds)],
            'supplier_id' => ['nullable', 'integer', Rule::in($supplierIds)],

            'invoice_number' => ['nullable', 'string', 'max:255'],
            'invoice_date' => [$required ? 'required' : 'nullable', 'date', new FourDigitYear],

            'due_date' => ['nullable', 'date', new FourDigitYear],
            'cup' => ['nullable', 'string', 'max:255'],
            'cig' => ['nullable', 'string', 'max:255'],
            'taxable_amount' => [$required ? 'required' : 'nullable', 'numeric', 'min:0'],
            'vat_amount' => ['nullable', 'numeric', 'min:0'],
            'total_amount' => ['nullable', 'numeric', 'min:0'],

            'eligible_amount' => ['nullable', 'numeric', 'min:0'],
            'eligible_amount_note' => ['nullable', 'string', 'max:1000'],

            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'grant_expense_category_id.in' => 'Il capitolo non appartiene al bando di questa pratica.',
            'supplier_id.in' => "Il fornitore non è in anagrafica per quest'azienda.",
            'investment_plan_item_id.in' => 'La voce di piano non appartiene al piano vigente di questa pratica.',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Expense $expense, GrantApplication $application): array
    {
        return [
            'id' => $expense->id,
            'invoice_number' => $expense->invoice_number,
            'invoice_date' => $expense->invoice_date?->toDateString(),

            'due_date' => $expense->due_date?->toDateString(),
            'cup' => $expense->cup,
            'cig' => $expense->cig,
            'code_problems' => array_column($this->codes->problems($expense, $application), 'text'),
            // Il testo che il cliente leggerebbe, da correggere prima di inviarlo. Null: niente da dire.
            'codes_client_text' => $application->status->isOpen() && ($forClient = $this->codes->forClient($expense, $application)) !== []
                ? app(ClientNotifier::class)->invoiceCodesText($expense, $forClient)
                : null,
            'codes_notified_at' => $expense->codes_notified_at?->toDateTimeString(),
            'supplier_id' => $expense->supplier_id,
            'supplier_name' => $expense->supplier?->name,

            'grant_expense_category_id' => $expense->grant_expense_category_id,
            'category_code' => $expense->category?->code,
            'category_name' => $expense->category?->name,

            'investment_plan_item_id' => $expense->investment_plan_item_id,
            'plan_item_description' => $expense->planItem?->description,

            'taxable_amount' => $expense->taxable_amount,
            'vat_amount' => $expense->vat_amount,
            'total_amount' => $expense->total_amount,
            'eligible_amount' => $expense->eligible_amount,
            'eligible_amount_note' => $expense->eligible_amount_note,
            'reportable_amount' => $expense->reportableAmount(),

            'status' => $expense->status->value,
            'status_label' => $expense->status->label(),
            'status_classes' => $expense->status->badgeClasses(),
            'discard_reason' => $expense->discard_reason,
            'blockers' => $expense->blockersForConfirmation(),

            // Il suggerimento si mostra solo se abbastanza solido: uno debole
            // porta l'operatore a confermare senza guardare.
            'suggestion' => $expense->hasUsableSuggestion() ? [
                'from_client' => $expense->suggestion_source === ExpenseCategorySuggester::FROM_CLIENT,
                'category_id' => $expense->suggested_category_id,
                'category_code' => $expense->suggestedCategory?->code,
                'category_name' => $expense->suggestedCategory?->name,
                'confidence' => $expense->suggestion_confidence,
                'reason' => $expense->suggestion_reason,
            ] : null,

            'confirmed_by_name' => $expense->confirmer?->name,
            'confirmed_at' => $expense->confirmed_at?->toDateTimeString(),

            'source' => $expense->source,
            'original_filename' => $expense->original_filename,
            'has_file' => $expense->path !== null,
            'drive_copy' => $expense->path !== null ? $this->driveCopies->describe($expense) : null,

            'total_paid' => round($expense->totalPaid(), 2),
            'awaiting_verification' => round($expense->awaitingVerificationPaid(), 2),
            'is_fully_paid' => $expense->isFullyPaid(),
            'payments' => $expense->payments->map(fn ($payment): array => [
                'id' => $payment->id,
                'paid_at' => $payment->paid_at->toDateString(),
                'amount' => $payment->amount,
                'method' => $payment->method,
                'bank_reference' => $payment->bank_reference,
                'has_grant_reference' => $payment->has_grant_reference,
            ])->values()->all(),

            'lines' => $expense->lines->map(fn ($line): array => [
                'id' => $line->id,
                'description' => $line->description,
                'total' => $line->total,
            ])->values()->all(),

            'notes' => $expense->notes,
        ];
    }
}
