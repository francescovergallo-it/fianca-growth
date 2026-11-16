<?php

namespace App\Http\Controllers;

use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Services\Ai\AiGateway;
use App\Services\Ai\Assistant\AssistantService;
use App\Services\Ai\Assistant\ToolRegistry;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * «Chiedi a FIANCA Growth».
 *
 * Le conversazioni sono **di chi le ha fatte**: ogni query filtra su
 * `user_id`, e non esiste una rotta per leggere quelle di un altro utente
 * nemmeno per l'admin. Le domande che un operatore fa all'assistente sono il
 * suo modo di lavorare; renderle visibili ai colleghi trasformerebbe uno
 * strumento in un registro di cosa chiede chi.
 *
 * Il ruolo `client` è escluso a tre livelli: dalla rotta, dal gateway AI
 * (`assertActorMayUseAi`) e dagli strumenti, che filtrano su `visibleTo`. È
 * ridondante di proposito — questa è la pagina da cui si legge tutto.
 */
class AssistantController extends Controller
{
    public function __construct(
        private readonly AssistantService $assistant,
        private readonly ToolRegistry $tools,
        private readonly AiGateway $gateway,
    ) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        $conversation = null;

        if (filled($request->query('conversazione'))) {
            $conversation = $this->findConversation($request, (int) $request->query('conversazione'));
        }

        return Inertia::render('Assistant/Index', [
            'conversations' => AssistantConversation::query()
                ->forUser($user)
                ->orderByDesc('last_message_at')
                ->limit(40)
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
             * Il catalogo si mostra all'utente.
             *
             * Non è documentazione interna: è l'elenco di cosa si può
             * chiedere. Un campo di testo davanti a uno strumento nuovo non
             * viene usato, perché nessuno sa cosa può chiedergli.
             */
            'tools' => array_map(
                fn (array $tool): array => [
                    'name' => $tool['name'],
                    'description' => $tool['description'],
                ],
                $this->tools->catalogue()
            ),

            /*
             * Se il provider e' configurato lo sa il gateway.
             *
             * `AiProvider` non e' legato nel container: il gateway lo risolve
             * dalla configurazione (`resolveProvider()`), perche' il
             * passaggio a Vertex AI dev'essere un cambio di config e non di
             * codice. Chiedere `app(AiProvider::class)` qui produceva un 500.
             */
            'aiConfigured' => $this->gateway->resolveProvider()->isConfigured(),
        ]);
    }

    public function ask(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'question' => ['required', 'string', 'min:3', 'max:2000'],
            'conversation_id' => ['nullable', 'integer'],
        ], [
            'question.min' => 'Scrivi una domanda un po\' più completa.',
        ]);

        $conversation = filled($validated['conversation_id'] ?? null)
            ? $this->findConversation($request, (int) $validated['conversation_id'])
            : null;

        try {
            $conversation = $this->assistant->ask(
                $request->user(),
                $validated['question'],
                $conversation
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()->route('assistant.index', ['conversazione' => $conversation->id]);
    }

    /**
     * Feedback su una risposta.
     *
     * Finisce in `ai_interactions.user_feedback`, dov'era già previsto.
     */
    public function feedback(Request $request, int $message): RedirectResponse
    {
        $validated = $request->validate([
            'feedback' => ['required', Rule::in(['useful', 'not_useful'])],
        ]);

        $this->assistant->recordFeedback($request->user(), $message, $validated['feedback']);

        return back();
    }

    /**
     * Esporta una conversazione in testo.
     *
     * Serve a incollarla in una mail o in un verbale: una risposta
     * dell'assistente che si usa per decidere va conservata insieme a quando
     * è stata data e a quali dati ha letto, non riassunta a memoria.
     */
    public function export(Request $request, int $conversation): StreamedResponse
    {
        $model = $this->findConversation($request, $conversation);

        $model->load('messages');

        $lines = [
            $model->title,
            str_repeat('=', mb_strlen($model->title)),
            '',
            'Esportato il '.now()->format('d/m/Y H:i').' da '.$request->user()->name,
            '',
        ];

        foreach ($model->messages as $message) {
            $lines[] = ($message->isFromAssistant() ? 'ASSISTENTE' : 'DOMANDA')
                .' — '.$message->created_at->format('d/m/Y H:i');
            $lines[] = '';
            $lines[] = $message->content;
            $lines[] = '';

            foreach ($message->tools_used ?? [] as $tool) {
                $lines[] = sprintf(
                    '  [dati usati] %s%s%s',
                    $tool['tool'] ?? '?',
                    isset($tool['rows']) ? sprintf(' — %d righe', $tool['rows']) : '',
                    isset($tool['error']) ? ' — errore: '.$tool['error'] : ''
                );
            }

            $lines[] = str_repeat('-', 60);
            $lines[] = '';
        }

        $testo = implode("\n", $lines);

        return response()->streamDownload(
            fn () => print ($testo),
            sprintf('assistente-%d-%s.txt', $model->id, now()->format('Ymd-Hi')),
            ['Content-Type' => 'text/plain; charset=UTF-8']
        );
    }

    public function destroy(Request $request, int $conversation): RedirectResponse
    {
        $this->findConversation($request, $conversation)->delete();

        return redirect()->route('assistant.index')
            ->with('success', 'Conversazione eliminata.');
    }

    /**
     * Una conversazione dell'utente, o 404.
     *
     * Filtro nella query, non controllo successivo: la conversazione di un
     * altro utente non esiste.
     */
    private function findConversation(Request $request, int $id): AssistantConversation
    {
        return AssistantConversation::query()
            ->forUser($request->user())
            ->whereKey($id)
            ->firstOrFail();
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
                ->with('interaction:id,user_feedback')
                ->orderBy('id')
                ->get()
                ->map(fn (AssistantMessage $message): array => [
                    'id' => $message->id,
                    'role' => $message->role,
                    'content' => $message->content,
                    'tools_used' => $message->tools_used ?? [],
                    'error' => $message->error,
                    'feedback' => $message->feedback(),
                    'can_rate' => $message->ai_interaction_id !== null,
                    'created_at' => $message->created_at->toDateTimeString(),
                ])
                ->values()
                ->all(),
        ];
    }
}
