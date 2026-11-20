<?php

namespace App\Http\Controllers\ClientArea;

use App\Enums\AlertType;
use App\Enums\ClientNotificationType;
use App\Http\Controllers\Controller;
use App\Models\GrantApplication;
use App\Services\Alerts\AlertEngine;
use App\Services\Messaging\MessageThreadService;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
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
    /** Numero massimo di richieste aperte per azienda. */
    private const MAX_OPEN = 10;

    public function __construct(
        private readonly AlertEngine $alerts,
        private readonly ClientNotifier $notifier,
        private readonly MessageThreadService $threads,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $client = $user->client;

        abort_if($client === null, 403);

        $validated = $request->validate([
            'message' => ['required', 'string', 'min:10', 'max:2000'],
            'application_id' => ['nullable', 'integer'],
        ], [
            'message.required' => 'Scrivete la richiesta: senza testo non sappiamo cosa vi serve.',
            'message.min' => 'Due parole non bastano a farci capire: scrivete qualche riga in più.',
        ]);

        // La pratica, se indicata, deve essere di QUESTA azienda. Filtro nella
        // query: quella di un'altra non esiste.
        $applicationId = null;

        if (filled($validated['application_id'] ?? null)) {
            $applicationId = GrantApplication::query()
                ->where('client_id', $user->client_id)
                ->whereKey($validated['application_id'])
                ->value('id');
        }

        /*
         * Limite alle richieste aperte.
         *
         * Non per difendersi da un abuso: per difendere il cliente da se
         * stesso. Dieci richieste aperte sullo stesso tema diventano dieci
         * avvisi che nessuno riesce a lavorare, e il cliente conclude che non
         * lo ascoltiamo. Meglio dirgli che ne abbiamo già diverse in sospeso.
         */
        $open = $this->alerts->openClientRequestsFor((int) $user->client_id);

        if ($open >= self::MAX_OPEN) {
            return back()->with(
                'error',
                'Avete già diverse richieste in sospeso: le stiamo lavorando. '
                .'Se è urgente, chiamateci.'
            );
        }

        /*
         * Il filo prima dell'avviso.
         *
         * Se l'apertura del filo fallisce — il limite di conversazioni
         * aperte, per esempio — non si crea un avviso per una richiesta che
         * il cliente non ha potuto mandare: lo studio inseguirebbe qualcosa
         * che non esiste.
         */
        try {
            $thread = $this->threads->openByClient(
                $user,
                '',
                trim($validated['message']),
                $applicationId === null
                    ? null
                    : GrantApplication::query()->find($applicationId)
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $alert = $this->alerts->raise(
            type: AlertType::ClientRequest,
            // Chiave unica per richiesta: due richieste diverse sono due
            // avvisi, e una deduplica qui farebbe sparire la seconda.
            dedupeKey: 'client_request:'.Str::ulid(),
            clientId: (int) $user->client_id,
            staffMessage: sprintf(
                "Richiesta da %s (%s):\n\n%s",
                $user->name,
                $client->company_name,
                trim($validated['message'])
            ),
            attributes: [
                'tenant_id' => $client->tenant_id ?? 'default',
                'grant_application_id' => $applicationId,
                'client_message' => 'Abbiamo ricevuto la vostra richiesta: vi rispondiamo noi.',
                'context' => [
                    'client_request' => true,
                    'asked_by' => $user->id,

                    // Dove si risponde. Un avviso che dice «il cliente ha
                    // chiesto» senza dire dove rispondere fa cercare.
                    'thread_id' => $thread->id,
                ],
            ],
        );

        // La conferma arriva anche nella campanella, con il testo che il
        // cliente ha scritto: serve a sapere cosa aveva chiesto.
        $this->notifier->notify(
            client: $client,
            type: ClientNotificationType::Messaggio,
            title: 'Richiesta inviata',
            body: sprintf(
                "Abbiamo ricevuto questa vostra richiesta e vi rispondiamo noi:\n\n%s",
                trim($validated['message'])
            ),
            dedupeKey: 'client_request_sent:'.$alert->id,
            context: [
                'alert_id' => $alert->id,
                'application_id' => $applicationId,
                // Porta alla conversazione e non alla pratica: e' li' che
                // arrivera' la risposta, ed e' li' che il cliente deve
                // imparare a tornare.
                'route' => 'client-area.threads.show',
                'parameter' => $thread->id,
            ],
        );

        return redirect()
            ->route('client-area.threads.show', $thread->id)
            ->with(
                'success',
                'Richiesta inviata. Vi rispondiamo qui dentro: non serve richiamare.'
            );
    }
}
