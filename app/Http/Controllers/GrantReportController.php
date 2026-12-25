<?php

namespace App\Http\Controllers;

use App\Enums\AuditAction;
use App\Models\GrantApplication;
use App\Models\GrantReport;
use App\Models\GrantReportTemplate;
use App\Rules\FourDigitYear;
use App\Services\Audit\AuditLogger;
use App\Services\Grants\ClosingCheck;
use App\Services\Grants\GrantReportService;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Rendicontazione: SAL e rendicontazione finale.
 *
 * La pagina mostra prima cosa NON va — fatture non pagate, regole violate — e
 * poi il pulsante per generare: scoprire un problema dopo l'invio significa
 * una comunicazione di rettifica all'ente.
 */
class GrantReportController extends Controller
{
    public function __construct(
        private readonly GrantReportService $reports,
        private readonly AuditLogger $audit,
        private readonly ClosingCheck $closing,
    ) {}

    public function index(GrantApplication $grantApplication): Response
    {
        Gate::authorize('view', $grantApplication);

        $grantApplication->load(['client:id,company_name', 'program']);

        $reports = GrantReport::query()
            ->where('grant_application_id', $grantApplication->id)
            ->with(['expenses', 'generator:id,name', 'template:id,name'])
            ->orderByDesc('reference_date')
            ->orderByDesc('id')
            ->get()
            ->map(fn (GrantReport $report): array => $this->payload($report))
            ->values()
            ->all();

        $reportable = $this->reports->reportableExpenses($grantApplication)
            ->map(fn (array $row): array => [
                'expense_id' => $row['expense']->id,
                'category_code' => $row['expense']->category?->code,
                'category_name' => $row['expense']->category?->name,
                'supplier_name' => $row['expense']->supplier?->name,
                'invoice_number' => $row['expense']->invoice_number,
                'invoice_date' => $row['expense']->invoice_date?->toDateString(),
                'reportable_amount' => $row['expense']->reportableAmount(),
                'already_reported' => $row['already'],
                'remaining' => $row['remaining'],
                'is_fully_paid' => $row['expense']->isFullyPaid(),
                'partly_paid' => ! $row['expense']->isFullyPaid() && $row['expense']->totalPaid() > 0,
            ])
            ->values()
            ->all();

        return Inertia::render('Grants/Reports/Index', [
            'application' => [
                'id' => $grantApplication->id,
                'code' => $grantApplication->code,
                'cup' => $grantApplication->cup,
                'client_id' => $grantApplication->client_id,
                'client_name' => $grantApplication->client?->company_name,
                'program_name' => $grantApplication->program?->name,
                'status_label' => $grantApplication->status->label(),
            ],
            'reports' => $reports,
            'reportable' => $reportable,
            // Il bando riconosce le spese pagate in parte?
            'partialPayments' => $grantApplication->program?->partial_payment_reporting === 'pro_quota',
            'missing' => $this->closing->missing($grantApplication),
            'templates' => $this->reports->templatesFor($grantApplication)
                ->map(fn (GrantReportTemplate $template): array => [
                    'id' => $template->id,
                    'name' => $template->name,
                    'format' => $template->format,
                    'is_generic' => $template->grant_program_id === null,
                    'filename_convention' => $template->filename_convention,
                ])->values()->all(),
            'kindOptions' => GrantReport::kindOptions(),
            'can' => ['manage' => Gate::allows('update', $grantApplication)],
        ]);
    }

    public function show(GrantApplication $grantApplication, GrantReport $grantReport): Response
    {
        Gate::authorize('view', $grantApplication);

        abort_unless((int) $grantReport->grant_application_id === (int) $grantApplication->id, 404);

        $grantApplication->load(['client:id,company_name', 'program']);

        return Inertia::render('Grants/Reports/Show', [
            'application' => [
                'id' => $grantApplication->id,
                'code' => $grantApplication->code,
                'client_name' => $grantApplication->client?->company_name,
                'program_name' => $grantApplication->program?->name,
                'status_label' => $grantApplication->status->label(),
            ],
            'report' => $this->payload($grantReport),
            'summary' => $this->reports->summary($grantReport),
            'can' => ['manage' => Gate::allows('update', $grantApplication)],
        ]);
    }

    public function store(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $validated = $request->validate([
            'kind' => ['required', Rule::in(array_keys(GrantReport::kindOptions()))],
            'reference_date' => ['nullable', 'date', new FourDigitYear],
            'grant_report_template_id' => [
                'nullable',
                'integer',
                Rule::exists('grant_report_templates', 'id'),
            ],
            'expense_ids' => ['nullable', 'array'],
            'expense_ids.*' => ['integer'],
        ]);

        try {
            $report = $this->reports->createDraft(
                application: $grantApplication,
                kind: $validated['kind'],
                actor: $request->user(),
                expenseIds: $validated['expense_ids'] ?? null,
                referenceDate: isset($validated['reference_date'])
                    ? Carbon::parse($validated['reference_date'])
                    : null,
                templateId: $validated['grant_report_template_id'] ?? null,
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('grant-applications.reports.show', [$grantApplication, $report])
            ->with('success', 'Bozza creata. Controlla il quadro prima di generare i file.');
    }

    public function generate(
        Request $request,
        GrantApplication $grantApplication,
        GrantReport $grantReport
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        abort_unless((int) $grantReport->grant_application_id === (int) $grantApplication->id, 404);

        try {
            $files = $this->reports->generateFiles($grantReport, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $this->audit->logExport(
            'rendicontazione',
            'zip+xlsx',
            ['report_id' => $grantReport->id, 'files' => count($files)],
            $request->user()
        );

        return back()->with('success', sprintf('%d file generati.', count($files)));
    }

    public function submit(
        Request $request,
        GrantApplication $grantApplication,
        GrantReport $grantReport
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        abort_unless((int) $grantReport->grant_application_id === (int) $grantApplication->id, 404);

        // L'importo chiesto si scrive all'italiana, come gli altri.
        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['requested_amount']));

        $validated = $request->validate([
            'submitted_at' => ['nullable', 'date', new FourDigitYear],
            'requested_amount' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            $this->reports->markSubmitted(
                $grantReport,
                $request->user(),
                isset($validated['submitted_at'])
                    ? Carbon::parse($validated['submitted_at'])
                    : null
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $grantReport->update([
            'requested_amount' => $validated['requested_amount'] ?? $grantReport->requested_amount,
            'notes' => $validated['notes'] ?? $grantReport->notes,
        ]);

        return back()->with(
            'success',
            'SAL dichiarato inviato. Le spese coperte per intero sono ora «rendicontate».'
        );
    }

    public function destroy(
        GrantApplication $grantApplication,
        GrantReport $grantReport
    ): RedirectResponse {
        Gate::authorize('update', $grantApplication);

        abort_unless((int) $grantReport->grant_application_id === (int) $grantApplication->id, 404);

        try {
            $this->reports->discard($grantReport);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('grant-applications.reports.index', $grantApplication)
            ->with('success', 'Bozza eliminata.');
    }

    /**
     * Scarica un file generato.
     *
     * L'indice e non il nome: un nome file nell'URL si può manipolare, e i
     * file stanno sul disco privato del cliente.
     */
    public function download(
        Request $request,
        GrantApplication $grantApplication,
        GrantReport $grantReport,
        int $index
    ): StreamedResponse {
        Gate::authorize('view', $grantApplication);

        abort_unless((int) $grantReport->grant_application_id === (int) $grantApplication->id, 404);

        $files = $grantReport->generated_files ?? [];
        $file = $files[$index] ?? null;

        abort_if($file === null, 404, 'File non trovato.');

        $this->audit->logDocument(
            action: AuditAction::DocumentDownloaded,
            subject: $grantReport,
            filename: (string) ($file['filename'] ?? 'rendicontazione'),
            clientId: (int) $grantApplication->client_id,
            actor: $request->user(),
        );

        return Storage::disk((string) $file['disk'])
            ->download((string) $file['path'], (string) ($file['filename'] ?? 'rendicontazione'));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(GrantReport $report): array
    {
        return [
            'id' => $report->id,
            'kind' => $report->kind,
            'kind_label' => $report->kindLabel(),
            'sequence' => $report->sequence,
            'reference_date' => $report->reference_date->toDateString(),
            'reported_amount' => $report->reported_amount,
            'requested_amount' => $report->requested_amount,
            'status' => $report->status,
            'status_label' => $report->statusLabel(),
            'is_frozen' => $report->isFrozen(),
            'submitted_at' => $report->submitted_at?->toDateString(),
            'notes' => $report->notes,
            'template_name' => $report->template?->name,
            'generated_by_name' => $report->generator?->name,
            'generated_at' => $report->generated_at?->toDateTimeString(),
            'expense_count' => $report->expenses->count(),
            // Il percorso sul disco non esce: solo etichetta e indice.
            'files' => collect($report->generated_files ?? [])
                ->map(fn (array $file, int $index): array => [
                    'index' => $index,
                    'label' => $file['label'] ?? 'File',
                    'filename' => $file['filename'] ?? '',
                ])->values()->all(),
        ];
    }
}
