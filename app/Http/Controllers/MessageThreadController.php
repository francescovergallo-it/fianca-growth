<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\MessageThread;
use App\Models\ThreadMessage;
use App\Models\User;
use App\Services\Messaging\MessageThreadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Le conversazioni con i clienti, lato studio.
 *
 * L'elenco mette in testa i fili che aspettano **noi**, ordinati dal più
 * fermo: è l'unico ordine che risponde alla domanda per cui si apre questa
 * pagina. Un ordine per data decrescente metterebbe in cima quello appena
 * arrivato e in fondo quello che aspetta da una settimana.
 */
class MessageThreadController extends Controller
{
    public function __construct(private readonly MessageThreadService $threads) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        abort_unless($user !== null && $user->isStaff(), 403);

        return Inertia::render('Messaging/Index', [
            'board' => $this->threads->board($user),
        ]);
    }

    public function show(Request $request, MessageThread $messageThread): Response
    {
        $user = $request->user();

        $this->authorizeThread($request, $messageThread);

        $messageThread->load(['client:id,company_name', 'application:id,code', 'assignee:id,name']);

        // Aperto il filo, è letto: lasciare il pallino acceso dopo averlo
        // letto insegna a ignorarlo.
        $this->threads->markRead($messageThread, $user);

        return Inertia::render('Messaging/Show', [
            'thread' => [
                'id' => $messageThread->id,
                'subject' => $messageThread->subject,
                'client_id' => $messageThread->client_id,
                'client_name' => $messageThread->client->company_name ?? '—',
                'application_id' => $messageThread->grant_application_id,
                'application_code' => $messageThread->application->code ?? null,
                'status' => $messageThread->status,
                'status_label' => $messageThread->statusLabel(),
                'assignee_id' => $messageThread->assigned_to,
                'assignee_name' => $messageThread->assignee->name ?? null,
                'is_closed' => $messageThread->isClosed(),
            ],

            'messages' => $messageThread->messages()
                ->with('author:id,name')
                ->orderBy('id')
                ->get()
                ->map(fn (ThreadMessage $message): array => [
                    'id' => $message->id,
                    'side' => $message->side,
                    'body' => $message->body,
                    'author' => $message->staffAuthorLabel(),
                    'source_label' => $message->sourceLabel(),
                    'created_at' => $message->created_at?->toDateTimeString(),
                ])
                ->values()
                ->all(),

            /*
             * Chi si può mettere sul filo: solo chi può scrivere.
             *
             * Assegnarlo a un visualizzatore produrrebbe un filo che il
             * destinatario non può nemmeno rispondere.
             */
            'assignable' => User::query()
                ->whereIn('role', UserRole::group('write'))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (User $u): array => ['value' => $u->id, 'label' => $u->name])
                ->all(),

            'can' => [
                'reply' => $user->canWrite(),
            ],
        ]);
    }

    /**
     * Apre un filo dal lato dello studio.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user !== null && $user->canWrite(), 403);

        $validated = $request->validate([
            'client_id' => ['required', 'integer', 'exists:clients,id'],
            'application_id' => ['nullable', 'integer'],
            'subject' => ['nullable', 'string', 'max:120'],
            'body' => ['required', 'string', 'min:5', 'max:5000'],
        ], [], ['body' => 'messaggio']);

        $client = Client::query()->findOrFail($validated['client_id']);

        // L'operatore apre conversazioni solo sui clienti che gli sono
        // assegnati: `exists` da solo lascerebbe scrivere, a nome dello
        // studio, nell'area di un cliente non assegnato.
        Gate::authorize('update', $client);

        // La pratica, se indicata, deve essere di quell'azienda: filtro nella
        // query, non controllo successivo.
        $application = filled($validated['application_id'] ?? null)
            ? GrantApplication::query()
                ->where('client_id', $client->id)
                ->whereKey($validated['application_id'])
                ->first()
            : null;

        try {
            $thread = $this->threads->openByStaff(
                $user,
                $client,
                (string) ($validated['subject'] ?? ''),
                (string) $validated['body'],
                $application
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('threads.show', $thread)
            ->with('success', 'Conversazione aperta: il cliente la vede nella sua area.');
    }

    public function reply(Request $request, MessageThread $messageThread): RedirectResponse
    {
        $user = $request->user();

        $this->authorizeThread($request, $messageThread);

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:5000'],

            /*
             * Da dove viene il messaggio.
             *
             * «L'ho scritto io» e «me l'ha detto al telefono» hanno un valore
             * diverso quando tre mesi dopo si discute di cosa era stato detto,
             * e l'operatore che trascrive una telefonata deve poterlo dire.
             */
            'source' => ['nullable', Rule::in([
                ThreadMessage::SOURCE_PLATFORM,
                ThreadMessage::SOURCE_PHONE,
            ])],
        ], [], ['body' => 'messaggio']);

        try {
            $this->threads->reply(
                $messageThread,
                $user,
                (string) $validated['body'],
                (string) ($validated['source'] ?? ThreadMessage::SOURCE_PLATFORM)
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Risposta inviata: il cliente la vede nella sua area.');
    }

    public function assign(Request $request, MessageThread $messageThread): RedirectResponse
    {
        $user = $request->user();

        $this->authorizeThread($request, $messageThread);

        $validated = $request->validate([
            'assigned_to' => ['nullable', 'integer', 'exists:users,id'],
        ], [], ['assigned_to' => 'incaricato']);

        $assignee = filled($validated['assigned_to'] ?? null)
            ? User::query()->find($validated['assigned_to'])
            : null;

        try {
            $this->threads->assign($messageThread, $assignee, $user);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', $assignee === null
            ? 'Conversazione tolta dalle mani di chi la seguiva.'
            : sprintf('Conversazione affidata a %s.', $assignee->name));
    }

    public function close(Request $request, MessageThread $messageThread): RedirectResponse
    {
        $user = $request->user();

        $this->authorizeThread($request, $messageThread);

        try {
            $this->threads->close($messageThread, $user);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Conversazione chiusa.');
    }

    public function reopen(Request $request, MessageThread $messageThread): RedirectResponse
    {
        $user = $request->user();

        $this->authorizeThread($request, $messageThread);

        try {
            $this->threads->reopen($messageThread, $user);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Conversazione riaperta.');
    }

    /**
     * Il filo è di un cliente che questo utente vede?
     *
     * Si usa lo scope e non un confronto: un filo di un'azienda non assegnata
     * **non esiste**, invece di esistere ed essere negato.
     */
    private function authorizeThread(Request $request, MessageThread $thread): void
    {
        $user = $request->user();

        abort_unless($user !== null && $user->isStaff(), 403);

        $visibile = MessageThread::query()
            ->visibleTo($user)
            ->whereKey($thread->id)
            ->exists();

        abort_unless($visibile, 404);
    }
}
