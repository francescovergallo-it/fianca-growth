<?php

namespace App\Http\Controllers;

use App\Models\BillableItem;
use App\Models\BillablePayment;
use App\Rules\FourDigitYear;
use App\Services\Mandates\CollectionService;
use App\Services\Work\WorkloadService;
use App\Support\ItalianNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Incassi, contabilità e performance.
 *
 * Tutto dietro lo stesso permesso — chi vede l'intero portafoglio — per una
 * ragione sola: **chi lavora una pratica non conferma i propri incassi**.
 * Sbloccherebbe il proprio lavoro e chiuderebbe le righe che gli danno
 * fastidio, ed è una posizione in cui non va messo nessuno.
 *
 * Il controllo sta nel servizio oltre che qui: una regola che vive solo nel
 * controller si aggira dal primo punto che chiama il servizio da un'altra
 * strada.
 */
class CollectionController extends Controller
{
    public function __construct(
        private readonly CollectionService $collections,
        private readonly WorkloadService $workload,
    ) {}

    /**
     * Il quadro contabile e quello delle performance, insieme.
     *
     * Nella stessa pagina perché rispondono alla stessa domanda di chi guida
     * lo studio — «come stiamo andando» — e separarle costringerebbe a tenere
     * aperte due schede per rispondere a una.
     */
    public function index(Request $request): Response
    {
        $this->authorizeSupervision($request);

        return Inertia::render('Work/Accounting', [
            'accounting' => $this->collections->accounting(),
            'performance' => $this->workload->performance(),
            'methods' => BillablePayment::METHODS,
        ]);
    }

    /**
     * Conferma un incasso: importo e scadenza di incasso.
     */
    public function store(Request $request, BillableItem $billableItem): RedirectResponse
    {
        $this->authorizeSupervision($request);

        // L'importo dell'incasso si scrive all'italiana, come gli altri.
        $request->merge(ItalianNumber::normalizeMoneyIn($request->all(), ['amount']));

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],

            /*
             * La scadenza di incasso è il dato che rende utile la riga.
             *
             * Senza, «da incassare» è un elenco senza ordine: non si sa cosa
             * sollecitare oggi e cosa fra un mese, e si finisce per non
             * sollecitare niente.
             */
            'due_at' => ['nullable', 'date', new FourDigitYear],

            'received_at' => ['nullable', 'date', new FourDigitYear],
            'method' => ['nullable', Rule::in(array_keys(BillablePayment::METHODS))],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [], [
            'amount' => 'importo',
            'due_at' => 'scadenza di incasso',
            'received_at' => 'data di incasso',
        ]);

        try {
            $this->collections->confirm($billableItem, $validated, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Incasso registrato.');
    }

    /**
     * Il denaro è arrivato.
     */
    public function markReceived(Request $request, BillablePayment $billablePayment): RedirectResponse
    {
        $this->authorizeSupervision($request);

        $validated = $request->validate([
            'received_at' => ['nullable', 'date', new FourDigitYear],
        ], [], ['received_at' => 'data di incasso']);

        try {
            $this->collections->markReceived(
                $billablePayment,
                $request->user(),
                filled($validated['received_at'] ?? null)
                    ? Carbon::parse($validated['received_at'])
                    : null
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Incasso confermato.');
    }

    public function destroy(Request $request, BillablePayment $billablePayment): RedirectResponse
    {
        $this->authorizeSupervision($request);

        try {
            $this->collections->delete($billablePayment, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Riga di incasso rimossa.');
    }

    private function authorizeSupervision(Request $request): void
    {
        abort_unless($this->collections->mayConfirm($request->user()), 403);
    }
}
