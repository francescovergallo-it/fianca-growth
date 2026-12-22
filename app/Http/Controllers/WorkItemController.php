<?php

namespace App\Http\Controllers;

use App\Models\GrantApplication;
use App\Models\User;
use App\Models\WorkItem;
use App\Rules\FourDigitYear;
use App\Services\Work\WorkItemService;
use App\Services\Work\WorkloadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Le attività dell'istruttoria.
 *
 * Controller sottile: convalida, autorizza, delega. Le due regole che contano
 * — una scadenza forzata non si ricalcola, e chi esegue non verifica il
 * proprio lavoro — stanno nel servizio, perché un controllo che vive solo
 * nell'interfaccia si aggira con una richiesta scritta a mano.
 */
class WorkItemController extends Controller
{
    public function __construct(
        private readonly WorkItemService $items,
        private readonly WorkloadService $workload,
    ) {}

    /**
     * La giornata di chi sta guardando.
     *
     * In ritardo, per oggi, e il resto: tre gruppi e non un elenco unico
     * ordinato per data, perché richiedono reazioni diverse e mescolarli fa
     * sembrare tutto ugualmente urgente — che è lo stesso che non avere
     * priorità.
     */
    public function mine(Request $request): Response
    {
        $user = $request->user();

        abort_unless($user !== null && $user->canWrite(), 403);

        return Inertia::render('Work/Mine', [
            'day' => $this->workload->dayFor($user),
        ]);
    }

    /**
     * Il quadro del supervisore: dove il lavoro si è fermato.
     */
    public function supervision(Request $request): Response
    {
        $user = $request->user();

        /*
         * Lo vede chi vede tutto il portafoglio.
         *
         * Il carico delle persone è un dato sulle persone: a un operatore non
         * serve sapere quante attività ha in mano un collega, e al supervisore
         * sì — è il ruolo che distribuisce e verifica il lavoro.
         */
        abort_unless($user !== null && ($user->role?->seesFullPortfolio() ?? false), 403);

        return Inertia::render('Work/Supervision', [
            'board' => $this->workload->supervision(),
        ]);
    }

    /**
     * Genera le attività di una pratica dai modelli.
     */
    public function generate(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        try {
            $create = $this->items->generate($grantApplication, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if ($create->isEmpty()) {
            return back()->with('success', 'Le attività c\'erano già: non ne è stata aggiunta nessuna.');
        }

        $senzaScadenza = $create->whereNull('due_at')->count();

        return back()->with('success', sprintf(
            '%d attività create. Le scadenze sono calcolate a ritroso dalla data di riferimento.%s',
            $create->count(),
            $senzaScadenza > 0
                ? sprintf(' Senza scadenza: %d, perché il giorno è già passato o manca la data di riferimento.', $senzaScadenza)
                : ''
        ));
    }

    public function store(Request $request, GrantApplication $grantApplication): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'category' => ['nullable', 'string', 'max:32'],
            'weight' => ['nullable', 'integer', 'min:1', 'max:999'],
            'due_at' => ['nullable', 'date', new FourDigitYear],
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [], ['title' => 'attività', 'weight' => 'peso']);

        try {
            $this->items->createManual($grantApplication, $validated, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Attività aggiunta.');
    }

    public function assign(Request $request, GrantApplication $grantApplication, WorkItem $workItem): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $validated = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
            'reason' => ['nullable', 'string', 'max:500'],
        ], [], ['assigned_to' => 'incaricato']);

        $vuoleAssegnare = filled($validated['assigned_to'] ?? null);

        // `exists:users,id` non filtra per studio (gira sul DB, salta lo scope):
        // User::query() sì. Se l'id non si risolve a una persona del proprio
        // studio, è un'assegnazione da rifiutare, non un «togli assegnazione».
        $assignee = $vuoleAssegnare
            ? User::query()->find($validated['assigned_to'])
            : null;

        if ($vuoleAssegnare && $assignee === null) {
            return back()->with('error', 'La persona indicata non è valida.');
        }

        try {
            $result = $this->items->assign($workItem, $assignee, $request->user(), $validated['reason'] ?? null);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        if ($assignee === null) {
            return back()->with('success', 'Attività tolta dalle mani di chi la aveva.');
        }

        $message = sprintf('Attività assegnata a %s.', $assignee->name);

        // «Ora vede» solo se l'accesso è stato creato adesso: se l'aveva già,
        // dirlo sarebbe falso.
        if ($result->accessGranted) {
            $message .= ' Ora vede questo cliente e la pratica.';
        }

        return back()->with('success', $message);
    }

    /**
     * Dà, sposta o toglie la scadenza a mano.
     */
    public function reschedule(Request $request, GrantApplication $grantApplication, WorkItem $workItem): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);
        abort_unless((int) $workItem->grant_application_id === (int) $grantApplication->id, 404);

        $validated = $request->validate([
            'due_at' => ['nullable', 'date', new FourDigitYear, 'after_or_equal:today'],
        ], ['due_at.after_or_equal' => 'La scadenza non può essere già passata.'], ['due_at' => 'scadenza']);

        $scadenza = filled($validated['due_at'] ?? null) ? Carbon::parse((string) $validated['due_at']) : null;

        $this->items->reschedule($workItem, $scadenza);

        return back()->with('success', $scadenza === null ? 'Scadenza tolta.' : 'Scadenza aggiornata.');
    }

    /**
     * Avvia, blocca o completa.
     */
    public function transition(Request $request, GrantApplication $grantApplication, WorkItem $workItem): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        $validated = $request->validate([
            'action' => ['required', Rule::in(['start', 'block', 'complete'])],

            /*
             * Il motivo serve solo per bloccare, ma la regola sta nel
             * servizio: un'attività ferma senza motivo e una lenta si
             * somigliano, e il supervisore se ne accorge alla scadenza.
             */
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            match ((string) $validated['action']) {
                'start' => $this->items->start($workItem, $request->user()),
                'block' => $this->items->block($workItem, $request->user(), (string) ($validated['reason'] ?? '')),
                'complete' => $this->items->complete($workItem, $request->user()),

                // Irraggiungibile: la validazione sopra ammette solo i tre.
                // Resta scritto perché aggiungere un'azione alla validazione e
                // dimenticarla qui darebbe un errore 500 invece di un
                // messaggio, e il primo a vederlo sarebbe l'utente.
                default => throw new RuntimeException('Azione non riconosciuta.'),
            };
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Attività aggiornata.');
    }

    /**
     * La verifica del supervisore.
     */
    public function verify(Request $request, GrantApplication $grantApplication, WorkItem $workItem): RedirectResponse
    {
        Gate::authorize('update', $grantApplication);

        // La verifica è del supervisore (chi vede l'intero portafoglio):
        // l'interfaccia mostra il bottone solo a lui, ma la rotta va chiusa
        // lo stesso, altrimenti un operatore verifica il lavoro di un collega.
        abort_unless((bool) $request->user()?->role?->seesFullPortfolio(), 403);

        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->items->verify($workItem, $request->user(), $validated['note'] ?? null);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Attività verificata.');
    }
}
