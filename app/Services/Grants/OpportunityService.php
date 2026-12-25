<?php

namespace App\Services\Grants;

use App\Enums\AuditAction;
use App\Enums\NeedCategory;
use App\Enums\OpportunityStatus;
use App\Models\Client;
use App\Models\ClientNeed;
use App\Models\GrantApplication;
use App\Models\GrantOpportunity;
use App\Models\Intervention;
use App\Models\SurveyResponse;
use App\Models\TechCensus;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Opportunità e bisogni: il flusso con approvazione umana.
 *
 *   proposta_sistema → approvata_staff → inviata_cliente → accettata
 *
 * **Nessun passaggio è automatico, e il cliente non vede nulla prima
 * dell'invio.** Fra il punteggio del matcher e il cliente ci va sempre una
 * persona che ha letto il bando e ha scritto un messaggio pensato per lui.
 *
 * L'import dei bisogni dall'Ascolto, dagli Interventi e dal Censimento è
 * un'azione ESPLICITA: un bisogno comparso da sé nessuno lo riconosce come
 * proprio, e in sede di incontro col cliente non si sa spiegare da dove venga.
 */
class OpportunityService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ClientNotifier $notifier,
    ) {}

    // ------------------------------------------------------------------
    // Bisogni
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     */
    public function createNeed(Client $client, array $data, User $actor): ClientNeed
    {
        return ClientNeed::query()->create([
            'tenant_id' => $client->tenant_id ?? 'default',
            'client_id' => $client->id,
            'category' => $data['category'],
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'origin' => ClientNeed::ORIGIN_MANUAL,
            'priority' => $data['priority'] ?? 'media',
            'status' => ClientNeed::STATUS_OPEN,
            'notes' => $data['notes'] ?? null,
            'created_by' => $actor->id,
        ]);
    }

    /**
     * Importa i gap emersi dall'Ascolto come bisogni.
     *
     * Idempotente: un gap già importato non genera un secondo bisogno,
     * grazie all'indice unico su (client, origin_type, origin_id).
     *
     * @return int numero di bisogni creati
     */
    public function importFromSurveyGaps(Client $client, User $actor): int
    {
        $responses = SurveyResponse::query()
            ->where('is_gap', true)
            ->whereHas('project', fn ($query) => $query->where('client_id', $client->id))
            ->with('question')
            ->get();

        return $this->importMany(
            $client,
            $actor,
            ClientNeed::ORIGIN_SURVEY_GAP,
            SurveyResponse::class,
            $responses->map(fn (SurveyResponse $response): array => [
                'id' => (int) $response->id,
                'title' => $this->truncate(
                    (string) ($response->question->question_text ?? 'Gap emerso dall\'Ascolto')
                ),
                'description' => $response->consultant_notes,
                // La categoria non si indovina dal testo della domanda:
                // resta «altro» e la corregge l'operatore. Assegnarla a caso
                // farebbe abbinare bandi sbagliati.
                'category' => NeedCategory::Altro->value,
            ])->all()
        );
    }

    /**
     * Importa gli Interventi generati come bisogni.
     *
     * @return int numero di bisogni creati
     */
    public function importFromInterventions(Client $client, User $actor): int
    {
        $interventions = Intervention::query()
            ->whereHas('project', fn ($query) => $query->where('client_id', $client->id))
            ->get();

        return $this->importMany(
            $client,
            $actor,
            ClientNeed::ORIGIN_INTERVENTION,
            Intervention::class,
            $interventions->map(fn (Intervention $intervention): array => [
                'id' => (int) $intervention->id,
                'title' => $this->truncate((string) $intervention->title),
                'description' => null,
                'category' => NeedCategory::Altro->value,
            ])->all()
        );
    }

    /**
     * Importa il censimento tecnologico come bisogni.
     *
     * @return int numero di bisogni creati
     */
    public function importFromTechCensus(Client $client, User $actor): int
    {
        $rows = TechCensus::query()
            ->whereHas('project', fn ($query) => $query->where('client_id', $client->id))
            ->get();

        return $this->importMany(
            $client,
            $actor,
            ClientNeed::ORIGIN_TECH_CENSUS,
            TechCensus::class,
            $rows->map(fn (TechCensus $row): array => [
                'id' => (int) $row->id,
                'title' => $this->truncate(sprintf(
                    '%s: %s',
                    (string) $row->tool_category,
                    (string) $row->tool_name
                )),
                'description' => null,
                // Il censimento tecnologico è digitalizzazione per
                // definizione: qui la categoria si può dedurre.
                'category' => NeedCategory::Digitalizzazione->value,
            ])->all()
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function importMany(
        Client $client,
        User $actor,
        string $origin,
        string $originType,
        array $rows,
    ): int {
        $created = 0;

        DB::transaction(function () use ($client, $actor, $origin, $originType, $rows, &$created): void {
            foreach ($rows as $row) {
                $exists = ClientNeed::query()
                    ->where('client_id', $client->id)
                    ->where('origin_type', $originType)
                    ->where('origin_id', $row['id'])
                    ->exists();

                if ($exists) {
                    continue;
                }

                ClientNeed::query()->create([
                    'tenant_id' => $client->tenant_id ?? 'default',
                    'client_id' => $client->id,
                    'category' => $row['category'],
                    'title' => $row['title'],
                    'description' => $row['description'] ?? null,
                    'origin' => $origin,
                    'origin_type' => $originType,
                    'origin_id' => $row['id'],
                    'priority' => 'media',
                    'status' => ClientNeed::STATUS_OPEN,
                    'created_by' => $actor->id,
                ]);

                $created++;
            }
        });

        return $created;
    }

    // ------------------------------------------------------------------
    // Opportunità: il flusso di approvazione
    // ------------------------------------------------------------------

    /**
     * Lo studio approva la proposta: resta interna finché non la invia.
     */
    public function approve(GrantOpportunity $opportunity, User $actor): GrantOpportunity
    {
        $this->assertTransition($opportunity, OpportunityStatus::ApprovataStaff);

        $opportunity->update([
            'status' => OpportunityStatus::ApprovataStaff,
            'approved_by' => $actor->id,
            'approved_at' => Carbon::now(),
            'discard_reason' => null,
        ]);

        return $opportunity->refresh();
    }

    /**
     * Scarta una proposta.
     *
     * Il motivo è obbligatorio: senza, il matcher la riproporrebbe e nessuno
     * saprebbe che era già stata valutata.
     */
    public function discard(GrantOpportunity $opportunity, User $actor, string $reason): GrantOpportunity
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new RuntimeException(
                'Indica perché il bando non va proposto: senza, nessuno saprà che era già stato valutato.'
            );
        }

        $this->assertTransition($opportunity, OpportunityStatus::Scartata);

        $opportunity->update([
            'status' => OpportunityStatus::Scartata,
            'discard_reason' => $reason,
            'approved_by' => $actor->id,
            'approved_at' => Carbon::now(),
        ]);

        return $opportunity->refresh();
    }

    /**
     * Invia l'opportunità al cliente.
     *
     * Il messaggio è OBBLIGATORIO e lo scrive l'operatore: il punteggio del
     * matcher non è un testo da mostrare a un imprenditore, e un bando
     * presentato senza spiegazione non si valuta.
     *
     * @param  array{id: int, text: string}|null  $news
     */
    public function sendToClient(
        GrantOpportunity $opportunity,
        User $actor,
        string $clientMessage,
        bool $email = true,
        ?array $news = null,
    ): GrantOpportunity {
        $this->assertTransition($opportunity, OpportunityStatus::InviataCliente);

        return $this->deliver($opportunity, $actor, $clientMessage, $email, $news);
    }

    /**
     * Lo stesso bando una seconda volta, a chi non ha ancora risposto: solo
     * per una riapertura o una proroga.
     *
     * @param  array{id: int, text: string}  $news
     */
    public function resend(GrantOpportunity $opportunity, User $actor, string $clientMessage, bool $email, array $news): GrantOpportunity
    {
        if ($opportunity->status !== OpportunityStatus::InviataCliente) {
            throw new RuntimeException('Si ripete solo un avviso già inviato e ancora senza risposta.');
        }

        return $this->deliver($opportunity, $actor, $clientMessage, $email, $news);
    }

    /** @param  array{id: int, text: string}|null  $news */
    private function deliver(GrantOpportunity $opportunity, User $actor, string $clientMessage, bool $email, ?array $news): GrantOpportunity
    {
        $clientMessage = trim($clientMessage);

        if ($clientMessage === '') {
            throw new RuntimeException(
                'Scrivi il messaggio per il cliente: un bando senza spiegazione non si valuta.'
            );
        }

        $opportunity->update([
            'status' => OpportunityStatus::InviataCliente,
            'client_message' => $clientMessage,
            'sent_by' => $actor->id,
            'sent_at' => Carbon::now(),
            // Una risposta di prima della novità non vale per quella di adesso.
            'client_decision_at' => null,
            'client_decision_note' => null,
        ]);

        $this->audit->log(
            action: AuditAction::OpportunitySentToClient,
            subject: $opportunity,
            meta: [
                'program' => $opportunity->program?->name,
                'score' => $opportunity->score,
                ...($news === null ? [] : ['news' => $news['text']]),
            ],
            actor: $actor,
            clientId: $opportunity->client_id,
        );

        if ($opportunity->client !== null) {
            $this->notifier->opportunitySent(
                client: $opportunity->client,
                opportunityId: $opportunity->id,
                programName: $opportunity->program->name ?? 'un bando',
                email: $email,
                news: $news,
            );
        }

        return $opportunity->refresh();
    }

    /**
     * Il cliente accetta.
     *
     * Chiamabile anche da un operatore che registra una risposta arrivata per
     * telefono: la decisione è del cliente, il canale no.
     */
    public function accept(
        GrantOpportunity $opportunity,
        ?User $actor = null,
        ?string $note = null,
    ): GrantOpportunity {
        $this->assertTransition($opportunity, OpportunityStatus::Accettata);

        $opportunity->update([
            'status' => OpportunityStatus::Accettata,
            'client_decision_at' => Carbon::now(),
            'client_decision_note' => $note,
        ]);

        return $opportunity->refresh();
    }

    public function reject(
        GrantOpportunity $opportunity,
        ?User $actor = null,
        ?string $note = null,
    ): GrantOpportunity {
        $this->assertTransition($opportunity, OpportunityStatus::Rifiutata);

        $opportunity->update([
            'status' => OpportunityStatus::Rifiutata,
            'client_decision_at' => Carbon::now(),
            'client_decision_note' => $note,
        ]);

        return $opportunity->refresh();
    }

    /**
     * Converte un'opportunità accettata in una pratica.
     *
     * Solo da `accettata`: creare una pratica su un bando che il cliente non
     * ha approvato significa cominciare a lavorare senza mandato.
     */
    public function convertToApplication(
        GrantOpportunity $opportunity,
        User $actor,
        GrantApplicationService $applications,
    ): GrantApplication {
        if ($opportunity->status !== OpportunityStatus::Accettata) {
            throw new RuntimeException(
                'Solo un\'opportunità accettata dal cliente si converte in pratica: '
                .'altrimenti si comincerebbe a lavorare senza mandato.'
            );
        }

        if ($opportunity->grant_application_id !== null) {
            throw new RuntimeException('Questa opportunità ha già generato una pratica.');
        }

        $program = $opportunity->program;

        if ($program === null) {
            throw new RuntimeException('Opportunità senza bando collegato.');
        }

        return DB::transaction(function () use ($opportunity, $actor, $applications, $program): GrantApplication {
            $application = $applications->createFromProgram(
                clientId: (int) $opportunity->client_id,
                program: $program,
                actor: $actor,
                extra: [
                    'code' => $program->name,
                    'internal_notes' => sprintf(
                        'Pratica nata dall\'opportunità #%d, accettata dal cliente il %s.',
                        $opportunity->id,
                        $opportunity->client_decision_at?->format('d/m/Y') ?? 'data non registrata'
                    ),
                ],
            );

            $opportunity->update(['grant_application_id' => $application->id]);

            // I bisogni che hanno motivato l'opportunità risultano coperti:
            // lasciarli aperti li farebbe riproporre su altri bandi.
            $opportunity->needs()->update(['status' => ClientNeed::STATUS_COVERED]);

            return $application;
        });
    }

    /**
     * Verifica che la transizione sia prevista.
     *
     * Le transizioni ammesse stanno nell'enum: duplicarle qui significherebbe
     * tenerle aggiornate in due posti.
     */
    private function assertTransition(GrantOpportunity $opportunity, OpportunityStatus $target): void
    {
        if (! $opportunity->status->canTransitionTo($target)) {
            throw new RuntimeException(sprintf(
                'Non si passa da «%s» a «%s».',
                $opportunity->status->label(),
                $target->label()
            ));
        }
    }

    private function truncate(string $value, int $length = 200): string
    {
        $value = trim($value);

        if ($value === '') {
            return 'Bisogno senza titolo';
        }

        return mb_strlen($value) > $length
            ? mb_substr($value, 0, $length - 1).'…'
            : $value;
    }
}
