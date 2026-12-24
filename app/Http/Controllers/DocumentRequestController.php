<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\DocumentRequest;
use App\Models\GrantApplication;
use App\Rules\AvailableDocumentType;
use App\Rules\FourDigitYear;
use App\Services\Documents\DocumentRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Le richieste di documenti al cliente.
 *
 * Controller sottile: convalida, autorizza, delega. La chiusura di una
 * richiesta **non** passa da qui — avviene da sola quando il documento entra
 * in archivio, perché i documenti arrivano da quattro strade diverse e una
 * chiusura manuale resterebbe da fare per sempre.
 */
class DocumentRequestController extends Controller
{
    public function __construct(private readonly DocumentRequestService $requests) {}

    public function store(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            'title' => ['nullable', 'string', 'max:255'],
            'document_type_id' => ['nullable', 'integer', new AvailableDocumentType],
            'grant_application_id' => [
                'nullable',
                'integer',
                // La pratica deve essere DI QUESTO cliente: una richiesta
                // agganciata alla pratica di un'altra azienda comparirebbe
                // nel registro sbagliato.
                Rule::exists('grant_applications', 'id')->where('client_id', $client->id),
            ],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'due_at' => ['nullable', 'date', new FourDigitYear],
        ], [], [
            'title' => 'documento richiesto',
            'due_at' => 'scadenza',
        ]);

        /*
         * Serve almeno uno fra tipo e titolo.
         *
         * Senza nessuno dei due la richiesta sarebbe una riga vuota nel
         * registro: visibile al cliente e incomprensibile.
         */
        if (blank($validated['document_type_id'] ?? null) && blank($validated['title'] ?? null)) {
            return back()->withErrors([
                'title' => 'Indica il documento: scegli un tipo oppure scrivi che cosa serve.',
            ]);
        }

        $this->requests->request($client, $validated, $request->user());

        return back()->with('success', 'Richiesta registrata.');
    }

    /**
     * Chiede in un colpo solo i documenti obbligatori che mancano.
     *
     * Legge i requisiti del bando e l'archivio, e chiede **solo quello che non
     * c'è**: richiedere un documento che il cliente ha già mandato è il modo
     * più diretto per fargli smettere di rispondere.
     */
    public function requestMissing(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $validated = $request->validate([
            'due_at' => ['nullable', 'date', new FourDigitYear],
        ], [], ['due_at' => 'scadenza']);

        $create = $this->requests->requestMissingFor(
            $grantApplication,
            $request->user(),
            filled($validated['due_at'] ?? null) ? Carbon::parse($validated['due_at']) : null
        );

        if ($create->isEmpty()) {
            return back()->with('success', 'Nessun documento obbligatorio da chiedere: ci sono già tutti.');
        }

        return back()->with('success', sprintf(
            '%d document%s richiest%s al cliente.',
            $create->count(),
            $create->count() === 1 ? 'o' : 'i',
            $create->count() === 1 ? 'o' : 'i'
        ));
    }

    /**
     * Non serve più, con il motivo.
     */
    public function waive(Request $request, Client $client, DocumentRequest $documentRequest): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'reason.required' => 'Scrivi perché non serve più: fra sei mesi è l\'unica cosa utile di questa riga.',
        ]);

        $this->requests->waive($documentRequest, $request->user(), $validated['reason']);

        return back()->with('success', 'Richiesta chiusa.');
    }

    /**
     * Chiesta per errore.
     */
    public function cancel(Request $request, Client $client, DocumentRequest $documentRequest): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->requests->cancel($documentRequest, $request->user(), $validated['reason'] ?? null);

        return back()->with('success', 'Richiesta annullata.');
    }
}
