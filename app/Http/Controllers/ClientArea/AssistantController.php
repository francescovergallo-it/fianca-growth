<?php

namespace App\Http\Controllers\ClientArea;

use App\Http\Controllers\Controller;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Services\Ai\Assistant\ClientAssistantService;
use App\Services\Ai\Assistant\ClientToolRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * L'assistente dell'Area Cliente.
 *
 * Le conversazioni sono **di chi le ha fatte**, come per lo staff: ogni query
 * filtra su `user_id`. Due persone della stessa azienda non si leggono le
 * domande a vicenda — e non è un dettaglio, perché «perché mi avete rifiutato
 * quel documento» è una domanda che si fa volentieri soltanto se nessun
 * collega la rilegge.
 *
 * La pagina si apre **anche quando l'assistente non è utilizzabile**, e dice
 * perché: con l'interruttore spento o il consenso mancante, una pagina che
 * non c'è fa pensare a un guasto, mentre un motivo scritto porta il cliente
 * dove deve andare.
 */
class AssistantController extends Controller
{
    public function __construct(
        private readonly ClientAssistantService $assistant,
        private readonly ClientToolRegistry $tools,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        $conversation = null;

        if (filled($request->query('conversazione'))) {
            $conversation = $this->findConversation($request, (int) $request->query('conversazione'));
        }

        $prontezza = $this->assistant->readiness($user);

        return Inertia::render('ClientArea/Assistant', [
            'ready' => $prontezza['allowed'],
            'reason' => $prontezza['reason'],
            'needsConsent' => $prontezza['needs_consent'],

            'conversations' => AssistantConversation::query()
                ->where('user_id', $user->id)
                ->where('client_id', $user->client_id)
                ->orderByDesc('last_message_at')
                ->limit(20)
                ->get(['id', 'title', 'last_message_at'])
                ->map(fn (AssistantConversation $row): array => [
                    'id' => $row->id,
                    'title' => $row->title,
                    'last_message_at' => $row->last_message_at?->toDateTimeString(),
                ])
                ->values()
                ->all(),

            'conversation' => $conversation === null ? null : $this->payload($conversation),

            'suggestions' => $this->assistant->suggestedQuestions(),

            /*
             * Cosa l'assistente sa fare, detto al cliente.
             *
             * È lo stesso elenco che il modello riceve, mostrato a chi scrive:
             * un assistente di cui non si conoscono i limiti si prova due
             * volte e poi si abbandona.
             */
            'canAnswer' => array_map(
                fn ($tool): array => [
                    'name' => $tool->name(),
                    'description' => $tool->description(),
                ],
                array_values($this->tools->all())
            ),
        ]);
    }

    public function ask(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'question' => ['required', 'string', 'min:3', 'max:1000'],
            'conversation_id' => ['nullable', 'integer'],
        ], [], ['question' => 'domanda']);

        $conversation = filled($validated['conversation_id'] ?? null)
            ? $this->findConversation($request, (int) $validated['conversation_id'])
            : null;

        try {
            $conversation = $this->assistant->ask(
                $user,
                (string) $validated['question'],
                $conversation
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('client-area.assistant.index', [
            'conversazione' => $conversation->id,
        ]);
    }

    /**
     * Una conversazione dell'utente, o 404.
     *
     * Il filtro è nella query: quella di un altro non esiste, invece di
     * esistere ed essere scartata.
     */
    private function findConversation(Request $request, int $id): ?AssistantConversation
    {
        return AssistantConversation::query()
            ->where('user_id', $request->user()->id)
            ->where('client_id', $request->user()->client_id)
            ->whereKey($id)
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(AssistantConversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'messages' => $conversation->messages()
                ->orderBy('id')
                ->get()
                ->map(fn (AssistantMessage $message): array => [
                    'id' => $message->id,
                    'role' => $message->role,
                    'content' => $message->content,

                    /*
                     * Gli strumenti usati NON si mostrano al cliente.
                     *
                     * Allo staff servono: dicono su quali dati è costruita la
                     * risposta. Al cliente direbbero i nomi interni degli
                     * strumenti e il numero di righe lette, cioè come è fatta
                     * la piattaforma — informazione che non gli serve e che
                     * invita a provare a chiamarli.
                     */
                    'created_at' => $message->created_at->toDateTimeString(),
                ])
                ->values()
                ->all(),
        ];
    }
}
