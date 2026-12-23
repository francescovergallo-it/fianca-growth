<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\FeeSchedule;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Models\Mandate;
use App\Rules\FourDigitYear;
use App\Rules\InOwnCatalogue;
use App\Services\Mandates\BillingLedger;
use App\Services\Mandates\MandateExporter;
use App\Services\Mandates\MandateService;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Mandati professionali.
 *
 * Le condizioni si modificano **solo in bozza**: quelle di un mandato già
 * mandato al cliente non si cambiano sotto il naso di chi lo sta leggendo, e
 * quelle di uno firmato sono un contratto.
 */
class MandateController extends Controller
{
    public function __construct(
        private readonly MandateService $mandates,
        private readonly MandateExporter $exporter,
        private readonly BillingLedger $billing,
    ) {}

    public function index(Request $request, Client $client): Response
    {
        Gate::authorize('view', $client);

        $mandati = Mandate::query()
            ->where('client_id', $client->id)
            ->with(['program:id,name', 'applications:id,mandate_id,code'])
            ->orderByDesc('id')
            ->get();

        return Inertia::render('Mandates/Index', [
            'client' => [
                'id' => $client->id,
                'company_name' => $client->company_name,
            ],
            'mandates' => $mandati->map(fn (Mandate $mandate): array => [
                'id' => $mandate->id,
                'code' => $mandate->code,
                'scope' => $mandate->scope,
                'scope_label' => $mandate->scopeLabel(),
                'status' => $mandate->status,
                'status_label' => $mandate->statusLabel(),
                'program_name' => $mandate->program->name ?? null,
                'valid_from' => $mandate->valid_from?->toDateString(),
                'valid_until' => $mandate->valid_until?->toDateString(),
                'signed_at' => $mandate->signed_at?->toDateString(),
                'is_active' => $mandate->isActiveOn(),
                'applications' => $mandate->applications->pluck('code')->all(),
                'economics' => $this->mandates->economics($mandate),
            ])->values()->all(),
            'programs' => GrantProgram::query()
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->all(),
            'schedules' => FeeSchedule::query()
                ->where('is_active', true)
                ->with('brackets')
                ->get()
                ->map(fn (FeeSchedule $schedule): array => [
                    'id' => $schedule->id,
                    'name' => $schedule->name,
                    'program_id' => $schedule->grant_program_id,
                    'is_default' => $schedule->isDefault(),
                    'setup_fee' => $schedule->setup_fee,
                    'success_fee_minimum' => $schedule->success_fee_minimum,
                    'mode_label' => $schedule->modeLabel(),
                ])->values()->all(),
            /*
             * Cosa e' maturato e non e' ancora stato fatturato.
             *
             * Sulla stessa pagina dei mandati perche' nasce da li': un elenco
             * di importi in una pagina separata diventa una pagina che non si
             * apre.
             */
            'billing' => $this->billing->pendingFor((int) $client->id),

            'scopeOptions' => Mandate::SCOPE_LABELS,
            'can' => ['manage' => Gate::allows('update', $client)],
        ]);
    }

    public function store(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        // Gli importi del mandato si scrivono all'italiana, come gli altri.
        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), [
            'setup_fee',
            'success_fee_minimum',
            'reporting_fee',
        ]));

        $validated = $request->validate([
            'scope' => ['required', Rule::in(array_keys(Mandate::SCOPE_LABELS))],
            'grant_program_id' => ['nullable', 'integer', new InOwnCatalogue],
            'valid_from' => ['nullable', 'date', new FourDigitYear],
            'valid_until' => ['nullable', 'date', 'after_or_equal:valid_from', new FourDigitYear],
            'setup_fee' => ['nullable', 'numeric', 'min:0'],
            'success_fee_minimum' => ['nullable', 'numeric', 'min:0'],
            'reporting_included' => ['nullable', 'boolean'],
            'reporting_fee' => ['nullable', 'numeric', 'min:0'],
            'conditions_note' => ['nullable', 'string', 'max:2000'],
        ], [], [
            'valid_until' => 'valido fino al',
            'setup_fee' => 'istruttoria',
        ]);

        try {
            $mandate = $this->mandates->create($client, $validated, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', sprintf('Mandato %s creato in bozza.', $mandate->code));
    }

    public function send(Request $request, Client $client, Mandate $mandate): RedirectResponse
    {
        Gate::authorize('update', $client);

        try {
            $this->mandates->markSent($mandate, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Mandato segnato come inviato.');
    }

    public function sign(Request $request, Client $client, Mandate $mandate): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            // La data di firma non si inventa: è quella da cui il mandato
            // copre le pratiche e da cui decorre la fatturazione.
            'signed_at' => ['nullable', 'date', new FourDigitYear],
            'signed_by_name' => ['nullable', 'string', 'max:255'],
            'signature_method' => ['nullable', Rule::in([Mandate::SIGNATURE_DIGITAL, Mandate::SIGNATURE_PAPER])],
        ], [], ['signed_at' => 'data di firma']);

        try {
            $this->mandates->sign($mandate, $validated, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Mandato firmato.');
    }

    public function cancel(Request $request, Client $client, Mandate $mandate): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->mandates->cancel($mandate, $request->user(), $validated['reason'] ?? null);

        return back()->with('success', 'Mandato annullato.');
    }

    /**
     * Il mandato in PDF, sulla carta intestata dello studio.
     */
    public function pdf(Request $request, Client $client, Mandate $mandate)
    {
        Gate::authorize('view', $client);

        $binary = $this->exporter->pdf($mandate, $request->user());

        return response($binary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->exporter->filename($mandate).'"',
        ]);
    }

    /**
     * Collega una pratica al mandato che la copre.
     */
    public function attach(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $validated = $request->validate([
            'mandate_id' => [
                'required',
                'integer',
                Rule::exists('mandates', 'id')->where('client_id', $grantApplication->client_id),
            ],
        ], [], ['mandate_id' => 'mandato']);

        $mandate = Mandate::query()->findOrFail($validated['mandate_id']);

        try {
            $this->mandates->attach($grantApplication, $mandate);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', sprintf('Pratica collegata al mandato %s.', $mandate->code));
    }
}
