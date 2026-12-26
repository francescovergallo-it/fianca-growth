<?php

namespace App\Http\Controllers;

use App\Enums\ClientNotice;
use App\Enums\NeedCategory;
use App\Enums\OpportunityStatus;
use App\Models\Client;
use App\Models\ClientNeed;
use App\Models\GrantOpportunity;
use App\Services\Grants\Fit\SizeDoubt;
use App\Services\Grants\GrantApplicationService;
use App\Services\Grants\OpportunityMatcher;
use App\Services\Grants\OpportunityService;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Bisogni e opportunità di un'azienda.
 *
 * Il flusso di approvazione è il punto: la pagina mostra separatamente le
 * proposte del sistema (da valutare), quelle approvate internamente e quelle
 * già inviate al cliente. Mescolarle farebbe perdere di vista quali sono
 * ancora da decidere.
 */
class OpportunityController extends Controller
{
    public function __construct(
        private readonly OpportunityService $opportunities,
        private readonly OpportunityMatcher $matcher,
    ) {}

    public function index(Request $request, Client $client): Response
    {
        Gate::authorize('view', $client);

        $client->load([
            'grantApplications:id,client_id,code',
        ]);

        $needs = ClientNeed::query()
            ->where('client_id', $client->id)
            ->orderByRaw("CASE priority WHEN 'alta' THEN 0 WHEN 'media' THEN 1 ELSE 2 END")
            ->orderBy('title')
            ->get()
            ->map(fn (ClientNeed $need): array => [
                'id' => $need->id,
                'category' => $need->category->value,
                'category_label' => $need->category->label(),
                'title' => $need->title,
                'description' => $need->description,
                'origin' => $need->origin,
                'origin_label' => $need->originLabel(),
                'priority' => $need->priority,
                'status' => $need->status,
                'status_label' => ClientNeed::statusOptions()[$need->status] ?? $need->status,
            ])->values()->all();

        $opportunities = GrantOpportunity::query()
            ->where('client_id', $client->id)
            ->with(['program:id,name,funding_entity,window_closes_at,window_closes_time,deadline_type', 'needs', 'approver:id,name', 'sender:id,name'])
            ->orderByDesc('score')
            ->get()
            ->map(fn (GrantOpportunity $opportunity): array => $this->payload($opportunity))
            ->values()
            ->all();

        return Inertia::render('Clients/Opportunities/Index', [
            'size_doubt' => app(SizeDoubt::class)->for($client),
            'client' => [
                'id' => $client->id,
                'company_name' => $client->company_name,
                'ateco_code' => $client->ateco_code,
                'company_size_computed' => $client->company_size_computed,
            ],
            'needs' => $needs,
            'opportunities' => $opportunities,
            'needCategories' => NeedCategory::options(),
            'needPriorities' => ClientNeed::priorityOptions(),
            'can' => ['manage' => Gate::allows('update', $client)],
        ]);
    }

    // ------------------------------------------------------------------
    // Bisogni
    // ------------------------------------------------------------------

    public function storeNeed(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            'category' => ['required', Rule::enum(NeedCategory::class)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'priority' => ['required', Rule::in(array_keys(ClientNeed::priorityOptions()))],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->opportunities->createNeed($client, $validated, $request->user());

        return back()->with('success', 'Bisogno registrato.');
    }

    public function updateNeed(Request $request, Client $client, ClientNeed $need): RedirectResponse
    {
        Gate::authorize('update', $client);

        abort_unless((int) $need->client_id === (int) $client->id, 404);

        $validated = $request->validate([
            'category' => ['required', Rule::enum(NeedCategory::class)],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'priority' => ['required', Rule::in(array_keys(ClientNeed::priorityOptions()))],
            'status' => ['required', Rule::in(array_keys(ClientNeed::statusOptions()))],
        ]);

        $need->update($validated);

        return back()->with('success', 'Bisogno aggiornato.');
    }

    public function destroyNeed(Client $client, ClientNeed $need): RedirectResponse
    {
        Gate::authorize('update', $client);

        abort_unless((int) $need->client_id === (int) $client->id, 404);

        $need->delete();

        return back()->with('success', 'Bisogno rimosso.');
    }

    /**
     * Import dei bisogni dalle fonti interne.
     *
     * Azione ESPLICITA e non automatica: un bisogno comparso da sé nessuno lo
     * riconosce come proprio, e in sede di incontro col cliente non si sa
     * spiegare da dove venga.
     */
    public function importNeeds(Request $request, Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $validated = $request->validate([
            'source' => ['required', Rule::in(['survey_gap', 'intervention', 'tech_census'])],
        ]);

        $actor = $request->user();

        $created = match ($validated['source']) {
            'survey_gap' => $this->opportunities->importFromSurveyGaps($client, $actor),
            'intervention' => $this->opportunities->importFromInterventions($client, $actor),
            'tech_census' => $this->opportunities->importFromTechCensus($client, $actor),
            // La validazione ammette solo i tre valori sopra. Il ramo esiste
            // perché il giorno in cui si aggiunge una fonte e si dimentica
            // questo `match`, è meglio un errore che un import silenziosamente
            // vuoto: «nessun bisogno importato» somiglia troppo a un esito
            // legittimo.
            default => throw new RuntimeException(
                sprintf('Fonte di import non gestita: %s.', (string) $validated['source'])
            ),
        };

        return back()->with(
            'success',
            $created > 0
                ? sprintf(
                    '%d bisogni importati. Controlla la categoria: dal testo originale non si può dedurre, '
                    .'e serve per l\'abbinamento con i bandi.',
                    $created
                )
                : 'Nessun bisogno nuovo da importare.'
        );
    }

    // ------------------------------------------------------------------
    // Opportunità
    // ------------------------------------------------------------------

    /**
     * Ricalcolo del matcher per questa azienda.
     */
    public function match(Client $client): RedirectResponse
    {
        Gate::authorize('update', $client);

        $result = $this->matcher->matchForClient($client);

        return back()->with('success', sprintf(
            'Abbinamento aggiornato: %d proposte nuove, %d aggiornate. '
            .'Nessuna è visibile al cliente finché non la invii.',
            $result['created'],
            $result['updated']
        ));
    }

    public function approve(Request $request, Client $client, GrantOpportunity $opportunity): RedirectResponse
    {
        Gate::authorize('update', $client);

        abort_unless((int) $opportunity->client_id === (int) $client->id, 404);

        try {
            $this->opportunities->approve($opportunity, $request->user());
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with(
            'success',
            'Opportunità approvata. Resta interna: il cliente la vede solo dopo l\'invio.'
        );
    }

    public function discard(Request $request, Client $client, GrantOpportunity $opportunity): RedirectResponse
    {
        Gate::authorize('update', $client);

        abort_unless((int) $opportunity->client_id === (int) $client->id, 404);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ], [
            'reason.required' => 'Indica perché il bando non va proposto: '
                .'senza, nessuno saprà che era già stato valutato.',
        ]);

        try {
            $this->opportunities->discard($opportunity, $request->user(), $validated['reason']);
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Opportunità scartata, con la motivazione registrata.');
    }

    public function send(Request $request, Client $client, GrantOpportunity $opportunity): RedirectResponse
    {
        Gate::authorize('update', $client);

        abort_unless((int) $opportunity->client_id === (int) $client->id, 404);

        $validated = $request->validate([
            'client_message' => ['required', 'string', 'max:5000'],
            'notice' => ['nullable', ClientNotice::rule()],
        ], [
            'client_message.required' => 'Scrivi il messaggio per il cliente: '
                .'un bando senza spiegazione non si valuta.',
        ]);

        try {
            $this->opportunities->sendToClient(
                $opportunity,
                $request->user(),
                $validated['client_message'],
                ClientNotice::wantsEmail($validated['notice'] ?? null),
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        [$people, $listening] = app(ClientNotifier::class)->grantAudience([$client->id])[$client->id] ?? [0, 0];

        // Chi ha disattivato gli avvisi non la riceve: chi invia deve saperlo.
        return back()->with('success', $people > 0 && $listening === 0
            ? 'Opportunità messa nell\'area cliente, ma senza avviso: l\'azienda ha disattivato gli avvisi sui bandi.'
            : 'Opportunità inviata al cliente.');
    }

    /**
     * Registra la decisione del cliente.
     *
     * Chiamabile dall'operatore: la decisione è del cliente, il canale no —
     * spesso arriva per telefono.
     */
    public function decide(Request $request, Client $client, GrantOpportunity $opportunity): RedirectResponse
    {
        Gate::authorize('update', $client);

        abort_unless((int) $opportunity->client_id === (int) $client->id, 404);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['accettata', 'rifiutata'])],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        try {
            if ($validated['decision'] === 'accettata') {
                $this->opportunities->accept($opportunity, $request->user(), $validated['note'] ?? null);
            } else {
                $this->opportunities->reject($opportunity, $request->user(), $validated['note'] ?? null);
            }
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Decisione del cliente registrata.');
    }

    public function convert(
        Request $request,
        Client $client,
        GrantOpportunity $opportunity,
        GrantApplicationService $applications
    ): RedirectResponse {
        Gate::authorize('update', $client);

        abort_unless((int) $opportunity->client_id === (int) $client->id, 404);

        try {
            $application = $this->opportunities->convertToApplication(
                $opportunity,
                $request->user(),
                $applications
            );
        } catch (RuntimeException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('grant-applications.show', $application)
            ->with('success', 'Pratica aperta dall\'opportunità accettata.');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(GrantOpportunity $opportunity): array
    {
        return [
            'id' => $opportunity->id,
            'grant_program_id' => $opportunity->grant_program_id,
            'program_name' => $opportunity->program?->name,
            'funding_entity' => $opportunity->program?->funding_entity,
            'window_closes_at' => $opportunity->program?->window_closes_at?->toDateString(),
            'deadline_text' => $opportunity->program?->deadlineText(),

            'score' => $opportunity->score,
            // Il punteggio da solo non convince nessuno: all'operatore serve
            // sapere perché, per poterlo spiegare al cliente.
            'reasons' => $opportunity->reasonLines(),

            'status' => $opportunity->status->value,
            'status_label' => $opportunity->status->label(),
            'status_classes' => $opportunity->status->badgeClasses(),
            'visible_to_client' => $opportunity->status->isVisibleToClient(),
            'allowed_next' => array_map(
                fn (OpportunityStatus $status): array => [
                    'value' => $status->value,
                    'label' => $status->label(),
                ],
                $opportunity->status->allowedNext()
            ),

            'client_message' => $opportunity->client_message,
            'discard_reason' => $opportunity->discard_reason,
            'client_decision_note' => $opportunity->client_decision_note,
            'client_decision_at' => $opportunity->client_decision_at?->toDateTimeString(),

            'approved_by_name' => $opportunity->approver?->name,
            'sent_by_name' => $opportunity->sender?->name,
            'sent_at' => $opportunity->sent_at?->toDateTimeString(),

            'needs' => $opportunity->needs->map(fn (ClientNeed $need): array => [
                'id' => $need->id,
                'title' => $need->title,
                'category_label' => $need->category->label(),
            ])->values()->all(),

            'grant_application_id' => $opportunity->grant_application_id,
        ];
    }
}
