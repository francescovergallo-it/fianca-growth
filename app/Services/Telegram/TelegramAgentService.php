<?php

namespace App\Services\Telegram;

use App\Enums\AssistantChannel;
use App\Enums\AuditAction;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Ai\Assistant\AssistantService;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Il bot: da un messaggio Telegram a una risposta dell'assistente.
 *
 * È un **adattatore sottile**. `AssistantService::ask()` non sa niente del
 * canale, e i dodici strumenti di lettura filtrano già su
 * `$user->visibleClientIds()`: qui non si ripete nessuna logica di dominio, si
 * risolve l'identità e si consegna il testo.
 *
 * Solo lettura
 * ------------
 * Nessun comando cambia uno stato, carica un documento o manda qualcosa a un
 * cliente. Un messaggio su Telegram non è un'autorizzazione sufficiente per
 * un'azione che lascia traccia fuori dalla piattaforma: la chat non è cifrata
 * end-to-end e l'identità vale un numero di telefono.
 *
 * Il profilo di risposta
 * ---------------------
 * `AssistantChannel::Telegram` rimuove gli importi in euro **dai dati** prima
 * che il modello li veda, e accorcia la risposta. Decisione del committente:
 * su questo canale escono percentuali, stati, scadenze e documenti mancanti —
 * mai valori in euro e mai documenti.
 */
class TelegramAgentService
{
    public function __construct(
        private readonly TelegramLinkService $links,
        private readonly TelegramClient $client,
        private readonly AssistantService $assistant,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Elabora un aggiornamento di Telegram.
     *
     * **Non solleva mai.** Il webhook deve rispondere 200: a un errore
     * Telegram ritenta lo stesso aggiornamento, e un'eccezione diventerebbe la
     * stessa domanda rielaborata in loop, con una chiamata al modello ogni
     * volta.
     *
     * @param  array<string, mixed>  $update
     */
    public function handle(array $update): void
    {
        try {
            $this->process($update);
        } catch (Throwable $exception) {
            Log::error('[Telegram] Aggiornamento non elaborato.', [
                'motivo' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $update
     */
    private function process(array $update): void
    {
        $message = $update['message'] ?? null;

        if (! is_array($message)) {
            return;
        }

        $chatId = $message['chat']['id'] ?? null;
        $text = $message['text'] ?? null;

        if ($chatId === null || ! is_string($text) || trim($text) === '') {
            return;
        }

        $chatId = (string) $chatId;
        $text = trim($text);
        $username = $this->username($message);

        /*
         * Il collegamento è l'unico comando che una chat NON collegata può
         * eseguire.
         *
         * Si gestisce prima della risoluzione dell'identità, perché è il
         * comando che la crea.
         */
        if (str_starts_with($text, '/collega')) {
            $this->link($chatId, $text, $username);

            return;
        }

        $user = $this->links->resolve($chatId);

        if ($user === null) {
            $this->refuse($chatId, $username);

            return;
        }

        if ($this->rateLimited($chatId)) {
            $this->client->sendMessage(
                $chatId,
                'Troppe domande di seguito. Riprova fra un minuto.'
            );

            return;
        }

        match (true) {
            str_starts_with($text, '/start'), str_starts_with($text, '/aiuto'),
            str_starts_with($text, '/help') => $this->help($chatId, $user),

            str_starts_with($text, '/nuovo') => $this->newConversation($chatId, $user),

            str_starts_with($text, '/stato') => $this->status($chatId, $user),

            str_starts_with($text, '/scollega') => $this->unlink($chatId, $user),

            // Un comando che non esiste non diventa una domanda: «/fatture»
            // interrogherebbe il modello su una parola sola.
            str_starts_with($text, '/') => $this->unknownCommand($chatId),

            default => $this->answer($chatId, $user, $text),
        };
    }

    // ------------------------------------------------------------------
    // Identità
    // ------------------------------------------------------------------

    private function link(string $chatId, string $text, ?string $username): void
    {
        $codice = trim(mb_substr($text, mb_strlen('/collega')));

        if ($codice === '') {
            $this->client->sendMessage($chatId, implode("\n", [
                'Serve il codice: scrivi «/collega CODICE».',
                '',
                'Il codice si genera da FIANCA Growth, in Assistente → Telegram. '
                .'Vale dieci minuti e si usa una volta sola.',
            ]));

            return;
        }

        if ($this->links->tooManyAttempts($chatId)) {
            $this->client->sendMessage(
                $chatId,
                'Troppi tentativi. Riprova entro un\'ora con un codice nuovo.'
            );

            return;
        }

        $user = $this->links->confirm($codice, $chatId, $username);

        if ($user === null) {
            /*
             * Un solo messaggio per tutti i motivi di rifiuto.
             *
             * Distinguere «codice scaduto» da «codice inesistente» da «chat
             * già assegnata» direbbe a chi prova se un codice è mai esistito.
             */
            $this->client->sendMessage(
                $chatId,
                'Codice non valido o scaduto. Generane uno nuovo da FIANCA Growth, '
                .'in Assistente → Telegram.'
            );

            return;
        }

        $link = $this->links->linkOf($user);

        $this->client->sendMessage($chatId, implode("\n", [
            'Collegato come '.$user->name.'.',
            '',
            'Posso rispondere su pratiche, scadenze, documenti mancanti, avvisi, '
            .'azioni in ritardo e ore lavorate — solo sulle aziende che vedi in '
            .'FIANCA Growth.',
            '',
            'Su questo canale non escono importi in euro né documenti: per quelli '
            .'apri FIANCA Growth.',
            '',
            $link?->confirmed_until !== null
                ? 'Il collegamento va riconfermato entro il '
                    .$link->confirmed_until->format('d/m/Y').'.'
                : '',
            '',
            'Scrivi /aiuto per gli esempi.',
        ]));
    }

    /**
     * Una chat non collegata riceve una riga e nient'altro.
     *
     * Non si tratta come utente anonimo con permessi minimi, perché non
     * esiste un livello di permessi da dare a uno sconosciuto: ogni risposta
     * di questo bot riguarda aziende di qualcuno.
     */
    private function refuse(string $chatId, ?string $username): void
    {
        $link = $this->links->linkFor($chatId);

        if ($link !== null && $link->isExpired()) {
            $this->client->sendMessage($chatId, implode("\n", [
                'Il collegamento è scaduto e va riconfermato.',
                '',
                'Genera un codice nuovo da FIANCA Growth, in Assistente → Telegram, '
                .'e scrivi «/collega CODICE».',
            ]));

            return;
        }

        /*
         * Il tentativo finisce nel registro.
         *
         * Qualcuno che scrive al bot senza essere autorizzato è esattamente
         * il fatto che si vuole vedere: può essere una chat revocata che
         * riprova, o qualcuno che ha trovato il bot.
         */
        $this->audit->log(
            action: AuditAction::TelegramUnknownChat,
            meta: [
                'canale' => 'telegram',
                'chat' => $username ?? 'senza nome utente',
            ],
        );

        $this->client->sendMessage(
            $chatId,
            'Questa chat non è collegata. Se sei dello staff, genera un codice da '
            .'FIANCA Growth (Assistente → Telegram) e scrivi «/collega CODICE».'
        );
    }

    private function unlink(string $chatId, User $user): void
    {
        $this->links->revoke($user, $user, 'scollegato dalla chat');

        $this->client->sendMessage(
            $chatId,
            'Canale scollegato. Per riaprirlo serve un codice nuovo da FIANCA Growth.'
        );
    }

    private function status(string $chatId, User $user): void
    {
        $link = $this->links->linkOf($user);

        if ($link === null) {
            // Non accade passando dal webhook (l'identità è già risolta), ma
            // il ramo esiste perché il metodo non deve dipendere da chi lo
            // chiama per essere corretto.
            $this->client->sendMessage($chatId, 'Nessun canale collegato.');

            return;
        }

        $giorni = $link->daysLeft();

        $this->client->sendMessage($chatId, implode("\n", array_filter([
            'Collegato come '.$user->name.'.',
            $giorni !== null
                ? sprintf(
                    'Riconferma entro %d giorni (%s).',
                    $giorni,
                    (string) $link->confirmed_until?->format('d/m/Y')
                )
                : null,
            'Domande fatte da questa chat: '.$link->messages_count.'.',
        ])));
    }

    // ------------------------------------------------------------------
    // Domande
    // ------------------------------------------------------------------

    private function answer(string $chatId, User $user, string $question): void
    {
        $link = $this->links->linkOf($user);

        $conversation = $this->conversationFor($link, $user);

        $conversation = $this->assistant->ask(
            $user,
            $question,
            $conversation,
            AssistantChannel::Telegram
        );

        $link?->fill([
            'assistant_conversation_id' => $conversation->id,
            'last_message_at' => now(),
            'messages_count' => (int) $link->messages_count + 1,
        ])->save();

        $risposta = $conversation->messages()
            ->where('role', AssistantMessage::ROLE_ASSISTANT)
            ->latest('id')
            ->value('content');

        $this->client->sendMessage(
            $chatId,
            is_string($risposta) && trim($risposta) !== ''
                ? $risposta
                : 'Non sono riuscito a rispondere. Riprova indicando l\'azienda o la pratica.'
        );
    }

    /**
     * La conversazione della chat, se è ancora recente.
     *
     * Si continua la stessa conversazione perché «e su quella pratica?» non
     * significa niente da solo. Ma non per sempre: una domanda fatta una
     * settimana dopo non ha niente a che vedere con la precedente, e trascinare
     * quel contesto peggiora la scelta dello strumento invece di aiutarla.
     */
    private function conversationFor(?TelegramLink $link, User $user): ?AssistantConversation
    {
        if ($link?->assistant_conversation_id === null) {
            return null;
        }

        $conversation = AssistantConversation::query()
            ->where('id', $link->assistant_conversation_id)
            ->where('user_id', $user->id)
            ->first();

        if ($conversation === null) {
            return null;
        }

        $ultimo = $conversation->last_message_at;

        return $ultimo !== null && $ultimo->greaterThan(now()->subHours(6))
            ? $conversation
            : null;
    }

    private function newConversation(string $chatId, User $user): void
    {
        $this->links->linkOf($user)?->update(['assistant_conversation_id' => null]);

        $this->client->sendMessage($chatId, 'Ricominciamo da capo. Cosa ti serve?');
    }

    private function help(string $chatId, User $user): void
    {
        $this->client->sendMessage($chatId, implode("\n", [
            'Ciao '.$user->name.'. Rispondo su quello che vedi in FIANCA Growth.',
            '',
            'Esempi:',
            '- a che punto è la pratica di <azienda>?',
            '- quali documenti mancano a <azienda>?',
            '- cosa scade nei prossimi 30 giorni?',
            '- quali azioni sono in ritardo?',
            '- quali pratiche hanno la spesa sotto il 70%?',
            '',
            'Comandi: /stato (il collegamento), /nuovo (ricomincia), /scollega.',
            '',
            'Su questo canale non escono importi in euro né documenti: '
            .'percentuali sì, valori no. Per quelli apri FIANCA Growth.',
        ]));
    }

    private function unknownCommand(string $chatId): void
    {
        $this->client->sendMessage(
            $chatId,
            'Comando sconosciuto. Scrivi /aiuto, oppure fai la domanda in italiano.'
        );
    }

    // ------------------------------------------------------------------
    // Freni
    // ------------------------------------------------------------------

    /**
     * Limite di frequenza per chat.
     *
     * In aggiunta a quello per utente di `AiGateway`. Serve anche come freno
     * se un canale viene compromesso: una chat rubata non può scaricare il
     * portafoglio a forza di domande.
     */
    private function rateLimited(string $chatId): bool
    {
        $perMinuto = max(1, (int) config('telegram.rate_limit.per_minute', 6));
        $perGiorno = max(1, (int) config('telegram.rate_limit.per_day', 100));

        $hash = sha1($chatId);

        $alMinuto = (int) Cache::get('telegram:rate:min:'.$hash, 0);
        $alGiorno = (int) Cache::get('telegram:rate:day:'.$hash, 0);

        if ($alMinuto >= $perMinuto || $alGiorno >= $perGiorno) {
            return true;
        }

        Cache::put('telegram:rate:min:'.$hash, $alMinuto + 1, now()->addMinute());
        Cache::put('telegram:rate:day:'.$hash, $alGiorno + 1, now()->endOfDay());

        return false;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function username(array $message): ?string
    {
        $from = $message['from'] ?? [];

        if (! is_array($from)) {
            return null;
        }

        $username = $from['username'] ?? null;

        if (is_string($username) && $username !== '') {
            return '@'.$username;
        }

        $nome = trim(
            (string) ($from['first_name'] ?? '').' '.(string) ($from['last_name'] ?? '')
        );

        return $nome !== '' ? $nome : null;
    }
}
