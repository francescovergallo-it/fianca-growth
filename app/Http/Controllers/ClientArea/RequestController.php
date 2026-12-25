<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use App\Models\GrantApplication;
use App\Services\ClientArea\ClientRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Richiesta di approfondimento scritta dal cliente.
 *
 * Diventa un **avviso per lo studio**, non una email che finisce nella
 * casella di qualcuno. La differenza è che un avviso si assegna, si prende in
 * carico e si chiude: una richiesta arrivata per email la legge chi c'è, e se
 * quel giorno non c'è nessuno non la legge nessuno.
 *
 * Dal 20/11/2026 apre anche un **filo di conversazione**, ed è la parte che
 * mancava: l'avviso dice allo studio che c'è qualcosa da fare, il filo è il
 * posto dove si risponde. Prima la risposta usciva dalla piattaforma —
 * telefono o email — e tre mesi dopo «ve l'avevo detto» non si poteva né
 * confermare né smentire.
 *
 * Le due cose restano **entrambe** e non una sola: togliendo l'avviso, una
 * richiesta sarebbe visibile solo a chi apre la pagina delle conversazioni, e
 * il lavoro dello studio si organizza sugli avvisi. L'avviso punta al filo.
 *
 * Il testo del cliente va in `staff_message`, cioè nel campo che gli
 * operatori leggono. In `client_message` va la conferma che la richiesta è
 * arrivata, così il cliente la vede nella sua campanella finché qualcuno non
 * la chiude: è la risposta alla domanda «l'avete letta?» senza che debba
 * telefonare per farla.
 *
 * Il tipo `ClientRequest` è a evento e non deve mai diventare schedulato: il
 * comando giornaliero chiude gli avvisi schedulati che non ricalcola, e una
 * richiesta verrebbe chiusa la mattina dopo senza che nessuno l'abbia letta.
 */
class RequestController extends Controller
{
    public function __construct(private readonly ClientRequests $requests) {}

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_if($user->client === null, 403);

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            'application_id' => ['nullable', 'integer'],
        ], [
            'message.required' => 'Scrivete la richiesta: senza testo non sappiamo cosa vi serve.',
            'message.min' => 'Due parole non bastano a farci capire: scrivete qualche riga in più.',
        ]);

        // Filtro nella query: la pratica di un'altra azienda non esiste.
        $application = filled($validated['application_id'] ?? null)
            ? GrantApplication::query()->where('client_id', $user->client_id)->find($validated['application_id'])
            : null;

        try {
            $thread = $this->requests->open($user, trim($validated['message']), $application);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('client-area.threads.show', $thread->id)
            ->with('success', 'Richiesta inviata. Vi rispondiamo qui dentro: non serve richiamare.');
    }
}
