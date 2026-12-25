<?php

namespace App\Http\Controllers;

use App\Enums\ClientNotice;
use App\Enums\UserRole;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\MessageThread;
use App\Models\ThreadMessage;
use App\Models\User;
use App\Services\Grants\Opinions\ExpenseOpinionService;
use App\Services\Grants\Opinions\OpinionSources;
use App\Services\Messaging\MessageThreadService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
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
    public function __construct(private readonly MessageThreadService $threads, private readonly ExpenseOpinionService $opinions) {}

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

            'opinion' => $this->opinionPayload($messageThread, $user),

            'can' => [
                'reply' => $user->canWrite(),
            ],
        ]);
    }

    /**
     * La domanda su una spesa: dati, bozza e fonti. Solo per lo studio.
     *
     * @return array<string, mixed>|null
     */
    private function opinionPayload(MessageThread $thread, User $user): ?array
    {
        $opinion = $thread->opinion?->load(['expense.supplier', 'expense.category', 'expense.suggestedCategory', 'expense.lines', 'program', 'application.client']);

        if ($opinion === null) {
            return null;
        }

        $expense = $opinion->expense;
        $chapter = $expense === null ? null : OpinionSources::chapterOf($expense);

        return [
            'application_id' => $opinion->grant_application_id,
            'application_code' => $opinion->application?->code,
            'program_id' => $opinion->grant_program_id,
            'program_name' => $opinion->program?->name,
            'expense' => $expense === null ? null : [
                'id' => $expense->id,
                'invoice_number' => $expense->invoice_number,
                'invoice_date' => $expense->invoice_date?->toDateString(),
                'supplier_name' => $expense->supplier?->name,
                'taxable_amount' => $expense->taxable_amount,
                'filename' => $expense->original_filename,
                'has_file' => filled($expense->path),
                'chapter' => $chapter?->label(),
                'chapter_confirmed' => $expense->grant_expense_category_id !== null,
                'lines' => $expense->lines->pluck('description')->filter()->take(10)->values()->all(),
            ],
            'draft' => $opinion->draft,
            'sources' => $opinion->sources ?? [],
            'drafted_with' => $opinion->drafted_with,
            'drafted_at' => $opinion->drafted_at?->toDateTimeString(),
            'to_complete' => ExpenseOpinionService::TO_COMPLETE,
            'answered_at' => $opinion->answered_at?->toDateTimeString(),
            'ai_consent' => (bool) $opinion->application?->client?->ai_processing_consent,
            'note' => $opinion->answered_at === null || $opinion->program === null ? null : [
                'status' => $opinion->program_note_status,
                'text' => $opinion->program_note ?? $this->opinions->noteStartingText($opinion),
                'adds_directly' => $user->can('update', $opinion->program),
            ],
        ];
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
            'notice' => ['nullable', ClientNotice::rule()],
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
                $application,
                ClientNotice::wantsEmail($validated['notice'] ?? null),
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
            'notice' => ['nullable', ClientNotice::rule()],
        ], [], ['body' => 'messaggio']);

        // Un parere su una spesa parte solo se chi risponde dice di averlo
        // controllato: la bozza da sola non basta mai.
        $opinion = $messageThread->opinion;

        if ($opinion !== null && str_contains((string) $validated['body'], ExpenseOpinionService::TO_COMPLETE)) {
            throw ValidationException::withMessages(['body' => 'Nel testo c\'è ancora la parte da completare: scrivi se la spesa è ammissibile e perché.']);
        }

        if ($opinion !== null && $opinion->answered_at === null && ! $request->boolean('confirmed')) {
            throw ValidationException::withMessages(['confirmed' => 'Conferma di aver controllato la risposta e le fonti prima di inviarla.']);
        }

        try {
            $this->threads->reply(
                $messageThread,
                $user,
                (string) $validated['body'],
                (string) ($validated['source'] ?? ThreadMessage::SOURCE_PLATFORM),
                ClientNotice::wantsEmail($validated['notice'] ?? null),
            );

            if ($opinion !== null) {
                $this->opinions->answered($opinion, $user);
            }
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
