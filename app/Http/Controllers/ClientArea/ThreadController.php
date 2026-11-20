<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use App\Models\GrantApplication;
use App\Models\MessageThread;
use App\Models\ThreadMessage;
use App\Services\Messaging\MessageThreadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Le conversazioni, lato cliente.
 *
 * Il filo si cerca SEMPRE filtrando su `client_id` dell'utente: quello di
 * un'altra azienda non esiste, invece di esistere ed essere negato.
 *
 * I fili sono dell'**azienda**, non della singola persona: se due persone
 * della stessa azienda hanno accesso, vedono la stessa conversazione. È il
 * contrario delle conversazioni con l'assistente, che sono di chi le ha fatte
 * — e la differenza è che qui dall'altra parte c'è lo studio, e una risposta
 * data all'azienda è data all'azienda.
 */
class ThreadController extends Controller
{
    public function __construct(private readonly MessageThreadService $threads) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        $fili = MessageThread::query()
            ->where('client_id', $user->client_id)
            ->with('application:id,code')
            ->orderByDesc('last_message_at')
            ->limit(50)
            ->get();

        return Inertia::render('ClientArea/Threads', [
            'threads' => $fili->map(fn (MessageThread $thread): array => [
                'id' => $thread->id,
                'subject' => $thread->subject,
                'application_code' => $thread->application->code ?? null,
                'status_label' => $thread->clientStatusLabel(),
                'is_closed' => $thread->isClosed(),
                'last_message_at' => $thread->last_message_at?->toDateString(),
                'unread' => $thread->hasUnreadFor(MessageThread::SIDE_CLIENT),
            ])->values()->all(),

            'applications' => GrantApplication::query()
                ->where('client_id', $user->client_id)
                ->open()
                ->orderByDesc('id')
                ->get(['id', 'code'])
                ->map(fn (GrantApplication $a): array => ['value' => $a->id, 'label' => $a->code])
                ->all(),
        ]);
    }

    public function show(Request $request, int $thread): Response
    {
        $user = $request->user();

        $model = MessageThread::query()
            ->where('client_id', $user->client_id)
            ->whereKey($thread)
            ->with('application:id,code')
            ->firstOrFail();

        $this->threads->markRead($model, $user);

        return Inertia::render('ClientArea/Thread', [
            'thread' => [
                'id' => $model->id,
                'subject' => $model->subject,
                'application_code' => $model->application->code ?? null,
                'application_id' => $model->grant_application_id,
                'status_label' => $model->clientStatusLabel(),
                'is_closed' => $model->isClosed(),
            ],

            'messages' => $model->messages()
                ->with('author:id,name')
                ->orderBy('id')
                ->get()
                ->map(fn (ThreadMessage $message): array => [
                    'id' => $message->id,
                    'side' => $message->side,
                    'body' => $message->body,

                    /*
                     * Verso il cliente la firma è «Lo studio», non il nome
                     * dell'operatore: un cliente che si abitua a cercare una
                     * persona chiama quella persona, e quando è in ferie
                     * conclude che non gli risponde nessuno.
                     */
                    'author' => $message->clientAuthorLabel(),
                    'created_at' => $message->created_at?->toDateTimeString(),
                ])
                ->values()
                ->all(),
        ]);
    }

    /**
     * Apre una conversazione.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'subject' => ['nullable', 'string', 'max:120'],
            'body' => ['required', 'string', 'min:10', 'max:2000'],
            'application_id' => ['nullable', 'integer'],
        ], [
            'body.required' => 'Scrivete la richiesta: senza testo non sappiamo cosa vi serve.',
            'body.min' => 'Due parole non bastano a farci capire: scrivete qualche riga in più.',
        ]);

        $application = filled($validated['application_id'] ?? null)
            ? GrantApplication::query()
                ->where('client_id', $user->client_id)
                ->whereKey($validated['application_id'])
                ->first()
            : null;

        try {
            $thread = $this->threads->openByClient(
                $user,
                (string) ($validated['subject'] ?? ''),
                (string) $validated['body'],
                $application
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('client-area.threads.show', $thread->id)
            ->with('success', 'Richiesta inviata. Vi rispondiamo qui: non serve richiamare.');
    }

    public function reply(Request $request, int $thread): RedirectResponse
    {
        $user = $request->user();

        $model = MessageThread::query()
            ->where('client_id', $user->client_id)
            ->whereKey($thread)
            ->firstOrFail();

        $validated = $request->validate([
            'body' => ['required', 'string', 'min:2', 'max:2000'],
        ], [], ['body' => 'messaggio']);

        try {
            $this->threads->reply($model, $user, (string) $validated['body']);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Messaggio inviato.');
    }
}
