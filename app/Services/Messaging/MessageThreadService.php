<?php

namespace App\Services\Messaging;

use App\Enums\ClientNotificationType;
use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\MessageThread;
use App\Models\ThreadMessage;
use App\Models\User;
use App\Services\Notifications\ClientNotifier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * I fili di conversazione con il cliente: aprirli, rispondere, chiuderli.
 *
 * Perché un filo e non l'avviso che c'era
 * ---------------------------------------
 * La richiesta del cliente diventava un avviso per lo studio, e lì finiva:
 * **non c'era una risposta dentro la piattaforma**. L'operatore richiamava, e
 * da quel momento la conversazione viveva in una casella personale o nella
 * memoria di una persona. Tre mesi dopo «ve l'avevo detto» non si poteva né
 * confermare né smentire.
 *
 * Lo stato dice di chi è la palla
 * -------------------------------
 * Non «aperto/chiuso»: `waiting_studio` e `waiting_client` sono la ragione per
 * cui questa tabella è utile. Con due soli stati, un filo in cui abbiamo già
 * risposto e uno in cui il cliente aspetta da una settimana si somigliano, e
 * il secondo si perde.
 *
 * **Chiude solo lo studio.** Non per gerarchia: un filo chiuso dal cliente
 * perché «mi hanno risposto al telefono» toglie allo studio la riga che gli
 * ricordava di verificare che la cosa fosse davvero risolta.
 */
class MessageThreadService
{
    /** Quanti fili aperti per azienda. */
    public const MAX_OPEN_PER_CLIENT = 10;

    public function __construct(private readonly ClientNotifier $notifier) {}

    /**
     * Apre un filo, dal lato del cliente.
     */
    public function openByClient(
        User $user,
        string $subject,
        string $body,
        ?GrantApplication $application = null,
        string $source = ThreadMessage::SOURCE_PLATFORM,
        ?string $externalId = null,
    ): MessageThread {
        $client = $user->client;

        if (! $user->isClientUser() || $client === null) {
            throw new RuntimeException('Solo un utente dell\'azienda apre un filo dal suo lato.');
        }

        /*
         * La pratica deve essere sua.
         *
         * Il controllo è qui e non solo nel controller: un secondo punto di
         * ingresso — un import di email, un comando — passerebbe da questo
         * metodo e non da quella validazione.
         */
        if ($application !== null && (int) $application->client_id !== (int) $client->id) {
            throw new RuntimeException('Quella pratica non è di questa azienda.');
        }

        $aperti = MessageThread::query()
            ->where('client_id', $client->id)
            ->open()
            ->count();

        if ($aperti >= self::MAX_OPEN_PER_CLIENT) {
            /*
             * Non è una difesa dall'abuso: è una difesa del cliente da sé.
             *
             * Dieci fili aperti sullo stesso tema diventano dieci righe che
             * nessuno riesce a lavorare, e il cliente conclude che non lo
             * ascoltiamo.
             */
            throw new RuntimeException(
                'Avete già diverse conversazioni aperte: le stiamo lavorando. '
                .'Se è urgente, chiamateci.'
            );
        }

        return DB::transaction(function () use ($client, $user, $subject, $body, $application, $source, $externalId): MessageThread {
            $thread = MessageThread::query()->create([
                'tenant_id' => $client->tenant_id ?? 'default',
                'client_id' => $client->id,
                'grant_application_id' => $application?->id,
                'subject' => $this->subjectFrom($subject, $body),
                'status' => MessageThread::STATUS_WAITING_STUDIO,
                'opened_by' => $user->id,
                'opened_side' => MessageThread::SIDE_CLIENT,
            ]);

            /*
             * Il primo messaggio porta la sua provenienza.
             *
             * Un filo aperto da un'email il cui primo messaggio risultasse
             * «scritto in piattaforma» farebbe credere che il cliente sia
             * entrato nell'area, e quel dettaglio conta quando tre mesi dopo
             * si discute di cosa era stato detto e dove.
             */
            $this->append($thread, $body, MessageThread::SIDE_CLIENT, $user, $source, $externalId);

            return $thread->refresh();
        });
    }

    /**
     * Apre un filo dal lato dello studio.
     *
     * Serve quando è lo studio a cominciare: «ci serve la visura aggiornata»
     * non è la risposta a una domanda del cliente.
     */
    public function openByStaff(
        User $actor,
        Client $client,
        string $subject,
        string $body,
        ?GrantApplication $application = null,
        bool $email = true,
    ): MessageThread {
        if (! $actor->canWrite()) {
            throw new RuntimeException('Solo chi può scrivere apre una conversazione con il cliente.');
        }

        if ($application !== null && (int) $application->client_id !== (int) $client->id) {
            throw new RuntimeException('Quella pratica non è di questa azienda.');
        }

        return DB::transaction(function () use ($actor, $client, $subject, $body, $application, $email): MessageThread {
            $thread = MessageThread::query()->create([
                'tenant_id' => $client->tenant_id ?? 'default',
                'client_id' => $client->id,
                'grant_application_id' => $application?->id,
                'subject' => $this->subjectFrom($subject, $body),

                // Aperto da noi: la palla passa al cliente appena il messaggio
                // è scritto.
                'status' => MessageThread::STATUS_WAITING_CLIENT,
                'opened_by' => $actor->id,
                'opened_side' => MessageThread::SIDE_STUDIO,
                'assigned_to' => $actor->id,
            ]);

            $this->append($thread, $body, MessageThread::SIDE_STUDIO, $actor, email: $email);

            return $thread->refresh();
        });
    }

    /**
     * Risponde in un filo.
     *
     * Il lato si ricava da **chi scrive**, non da un parametro: un parametro
     * si può sbagliare, e un messaggio dello studio registrato come del
     * cliente falserebbe lo stato e l'elenco di chi deve rispondere.
     */
    public function reply(
        MessageThread $thread,
        User $user,
        string $body,
        string $source = ThreadMessage::SOURCE_PLATFORM,
        bool $email = true,
    ): ThreadMessage {
        if ($thread->isClosed()) {
            throw new RuntimeException(
                'Questa conversazione è chiusa. Apritene una nuova: così resta '
                .'leggibile che si tratta di un\'altra cosa.'
            );
        }

        $lato = $user->isClientUser()
            ? MessageThread::SIDE_CLIENT
            : MessageThread::SIDE_STUDIO;

        if ($lato === MessageThread::SIDE_CLIENT && (int) $user->client_id !== (int) $thread->client_id) {
            throw new RuntimeException('Questa conversazione non è della vostra azienda.');
        }

        if ($lato === MessageThread::SIDE_STUDIO && ! $user->canWrite()) {
            throw new RuntimeException('Chi non può scrivere non risponde al cliente.');
        }

        return DB::transaction(function () use ($thread, $user, $body, $lato, $source, $email): ThreadMessage {
            $message = $this->append($thread, $body, $lato, $user, $source, email: $email);

            /*
             * Chi risponde se lo prende, se non è di nessuno.
             *
             * Un filo con dieci risposte e nessun assegnatario è un filo che
             * tutti credono stia seguendo qualcun altro.
             */
            if ($lato === MessageThread::SIDE_STUDIO && $thread->assigned_to === null) {
                $thread->update(['assigned_to' => $user->id]);
            }

            return $message;
        });
    }

    /**
     * Segna come letto, per un lato.
     */
    public function markRead(MessageThread $thread, User $user): void
    {
        $campo = $user->isClientUser() ? 'client_read_at' : 'staff_read_at';

        $thread->update([$campo => Carbon::now()]);
    }

    /**
     * Chiude un filo. Solo lo studio.
     */
    public function close(MessageThread $thread, User $actor): MessageThread
    {
        if ($actor->isClientUser()) {
            throw new RuntimeException(
                'Le conversazioni le chiude lo studio: se per voi è risolta, '
                .'scrivetelo e la chiudiamo noi.'
            );
        }

        if (! $actor->canWrite()) {
            throw new RuntimeException('Chi non può scrivere non chiude una conversazione.');
        }

        $thread->update([
            'status' => MessageThread::STATUS_CLOSED,
            'closed_at' => Carbon::now(),
            'closed_by' => $actor->id,
        ]);

        return $thread->refresh();
    }

    public function reopen(MessageThread $thread, User $actor): MessageThread
    {
        if (! $actor->canWrite() || $actor->isClientUser()) {
            throw new RuntimeException('Riaprire una conversazione è dello studio.');
        }

        $thread->update([
            'status' => MessageThread::STATUS_WAITING_STUDIO,
            'closed_at' => null,
            'closed_by' => null,
        ]);

        return $thread->refresh();
    }

    /**
     * Prende in carico il filo.
     */
    public function assign(MessageThread $thread, ?User $assignee, User $actor): MessageThread
    {
        if ($actor->isClientUser()) {
            throw new RuntimeException('L\'assegnazione è dello studio.');
        }

        if ($assignee !== null && ! $assignee->canWrite()) {
            throw new RuntimeException(
                'Si assegna a chi può scrivere: un visualizzatore non potrebbe rispondere.'
            );
        }

        $thread->update(['assigned_to' => $assignee?->id]);

        return $thread->refresh();
    }

    /**
     * Aggiunge un messaggio e aggiorna lo stato del filo.
     *
     * Metodo unico di scrittura: lo stato, la data dell'ultimo messaggio e la
     * notifica stanno **qui**, così un secondo punto d'ingresso — l'import
     * delle email, quando arriverà — non può dimenticarne uno.
     */
    public function append(
        MessageThread $thread,
        string $body,
        string $side,
        ?User $author = null,
        string $source = ThreadMessage::SOURCE_PLATFORM,
        ?string $externalId = null,
        bool $email = true,
    ): ThreadMessage {
        $testo = trim($body);

        if ($testo === '') {
            throw new RuntimeException('Il messaggio è vuoto.');
        }

        $message = ThreadMessage::query()->create([
            'tenant_id' => $thread->tenant_id,
            'message_thread_id' => $thread->id,
            'author_id' => $author?->id,
            'side' => $side,
            'body' => $testo,
            'source' => $source,
            'external_id' => $externalId,
        ]);

        $adesso = Carbon::now();

        $thread->update([
            'last_message_at' => $adesso,

            /*
             * La palla passa all'altro lato.
             *
             * Un filo chiuso che riceve un messaggio torna aperto: una
             * risposta su una conversazione chiusa è una conversazione che non
             * era chiusa.
             */
            'status' => $side === MessageThread::SIDE_CLIENT
                ? MessageThread::STATUS_WAITING_STUDIO
                : MessageThread::STATUS_WAITING_CLIENT,

            // Chi scrive ha letto, per definizione.
            ...($side === MessageThread::SIDE_CLIENT
                ? ['client_read_at' => $adesso]
                : ['staff_read_at' => $adesso]),
        ]);

        if ($side === MessageThread::SIDE_STUDIO) {
            $this->notifyClient($thread, $testo, $email);
        }

        return $message;
    }

    /**
     * Avvisa il cliente che lo studio ha risposto.
     *
     * Nella campanella e non solo nella pagina: un cliente che deve ricordarsi
     * di tornare a controllare non torna, e la risposta resta non letta
     * mentre lui pensa di essere stato ignorato.
     */
    private function notifyClient(MessageThread $thread, string $body, bool $email): void
    {
        $client = $thread->client;

        if ($client === null) {
            return;
        }

        $this->notifier->notify(
            client: $client,
            type: ClientNotificationType::Messaggio,
            title: 'Risposta dallo studio: '.Str::limit($thread->subject, 60),
            body: Str::limit($body, 400),
            dedupeKey: 'thread_reply:'.$thread->id.':'.($thread->messages()->max('id') ?? 0),
            context: [
                'thread_id' => $thread->id,
                'route' => 'client-area.threads.show',
                'parameter' => $thread->id,
                'digested' => ! $email,
            ],
        );
    }

    /**
     * L'oggetto del filo.
     *
     * Se chi scrive non lo mette, si ricava dalle prime parole del messaggio:
     * un elenco di fili tutti intitolati «Richiesta» non si usa.
     */
    private function subjectFrom(string $subject, string $body): string
    {
        $pulito = trim($subject);

        if ($pulito !== '') {
            return Str::limit($pulito, 120, '');
        }

        return Str::limit(trim(preg_replace('/\s+/', ' ', $body) ?? ''), 80, '…');
    }

    /**
     * Il quadro dei fili per lo studio.
     *
     * @return array<string, mixed>
     */
    public function board(User $user): array
    {
        $fili = MessageThread::query()
            ->visibleTo($user)
            ->open()
            ->with(['client:id,company_name', 'application:id,code', 'assignee:id,name'])
            ->orderByRaw(
                "CASE WHEN status = '".MessageThread::STATUS_WAITING_STUDIO."' THEN 0 ELSE 1 END"
            )
            ->orderBy('last_message_at')
            ->limit(100)
            ->get();

        return [
            'threads' => $fili->map(fn (MessageThread $thread): array => [
                'id' => $thread->id,
                'subject' => $thread->subject,
                'client_id' => $thread->client_id,
                'client_name' => $thread->client->company_name ?? '—',
                'application_code' => $thread->application->code ?? null,
                'status' => $thread->status,
                'status_label' => $thread->statusLabel(),
                'assignee_name' => $thread->assignee->name ?? null,
                'last_message_at' => $thread->last_message_at?->toDateTimeString(),

                /*
                 * I giorni di attesa, non la data.
                 *
                 * «17/11» richiede un calcolo a chi legge; «ferma da 3 giorni»
                 * è l'informazione che fa decidere cosa prendere per primo.
                 */
                'waiting_days' => $thread->last_message_at === null
                    ? null
                    : (int) $thread->last_message_at->diffInDays(Carbon::now()),

                'unread' => $thread->hasUnreadFor(MessageThread::SIDE_STUDIO),
            ])->values()->all(),

            'waiting_studio' => $fili->where('status', MessageThread::STATUS_WAITING_STUDIO)->count(),
            'waiting_client' => $fili->where('status', MessageThread::STATUS_WAITING_CLIENT)->count(),
        ];
    }
}
