<?php

namespace App\Services\Ai\Assistant;

use App\Enums\AssistantChannel;
use App\Models\AssistantConversation;
use App\Models\AssistantMessage;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use App\Services\Ai\Assistant\Contracts\ToolCatalogue;
use App\Services\Ai\Exceptions\AiGatewayException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * «Chiedi a FIANCA Growth»: orchestrazione di una domanda.
 *
 * Due passaggi, e la separazione è il punto:
 *
 * 1. **scelta** — il modello riceve la domanda e il catalogo degli strumenti,
 *    e risponde in JSON dicendo quali chiamare e con quali parametri. Non
 *    riceve dati, perché non gli servono per scegliere;
 * 2. **spiegazione** — PHP esegue gli strumenti, e il modello riceve i
 *    risultati già calcolati con l'istruzione di spiegarli citando i record.
 *
 * Perché non function calling nativo
 * ----------------------------------
 * La proprietà di sicurezza è identica: in entrambi i casi il modello può
 * solo **nominare** uno strumento del catalogo, e a eseguire è PHP. Una
 * risposta JSON validata funziona però con qualunque provider, e il contratto
 * `AiProvider` esiste proprio per poter passare a Vertex AI in regione UE
 * senza toccare il codice applicativo. Il passaggio al function calling
 * nativo resta confinato al provider: questo servizio non cambierebbe.
 *
 * Il modello non fa i conti
 * -------------------------
 * Giornate, percentuali e scostamenti arrivano da `PlanVarianceService` e
 * dalla bussola, già calcolati. L'istruzione di sistema glielo dice in modo
 * esplicito, ma la vera difesa è che i numeri sono nel payload: non ha
 * bisogno di sommare niente.
 */
class AssistantService
{
    /** Quanti giri di strumenti al massimo per una domanda. */
    private const MAX_TOOL_CALLS = 4;

    /** Quanti messaggi precedenti si mandano come contesto. */
    private const HISTORY_DEPTH = 6;

    public function __construct(
        private readonly AiGateway $gateway,
        private readonly ToolCatalogues $catalogues,
        private readonly ChannelPolicy $policy,
    ) {}

    /**
     * Il catalogo del canale.
     *
     * Lo staff e il cliente condividono il meccanismo - scelta, esecuzione in
     * PHP, spiegazione - e non il contenuto: `cerca_clienti` non esiste nel
     * catalogo del cliente, quindi nominarlo non fa niente.
     */
    private function tools(AssistantChannel $channel): ToolCatalogue
    {
        return $this->catalogues->for($channel);
    }

    /**
     * Pone una domanda e salva la risposta.
     *
     * Non solleva per un errore del modello: il messaggio resta in
     * conversazione con il motivo, perché una conversazione che perde i
     * tentativi falliti fa sembrare che la domanda non sia mai stata posta.
     */
    public function ask(
        User $user,
        string $question,
        ?AssistantConversation $conversation = null,
        AssistantChannel $channel = AssistantChannel::Web,
    ): AssistantConversation {
        $question = trim($question);

        if ($question === '') {
            throw new RuntimeException('La domanda è vuota.');
        }

        $conversation ??= AssistantConversation::query()->create([
            'tenant_id' => 'default',
            'user_id' => $user->id,
            'client_id' => $user->isClientUser() ? $user->client_id : null,
            'title' => AssistantConversation::titleFrom($question),
        ]);

        // La domanda si salva PRIMA di chiamare il modello: se la chiamata
        // va male, resta registrato cosa era stato chiesto.
        $conversation->messages()->create([
            'tenant_id' => $conversation->tenant_id,
            'role' => AssistantMessage::ROLE_USER,
            'content' => $question,
        ]);

        $conversation->update(['last_message_at' => now()]);

        try {
            [$answer, $used, $interactionId] = $this->answer($user, $question, $conversation, $channel);

            $conversation->messages()->create([
                'tenant_id' => $conversation->tenant_id,
                'role' => AssistantMessage::ROLE_ASSISTANT,
                'content' => $answer,
                'tools_used' => $used,
                'ai_interaction_id' => $interactionId,
            ]);
        } catch (AiGatewayException $exception) {
            $conversation->messages()->create([
                'tenant_id' => $conversation->tenant_id,
                'role' => AssistantMessage::ROLE_ASSISTANT,
                // `userMessage()` è già il testo scritto per l'utente:
                // riformularlo qui avrebbe prodotto due messaggi da tenere
                // allineati, e nel secondo i nomi dei motivi erano sbagliati.
                'content' => $exception->userMessage(),
                'error' => $exception->getMessage(),
            ]);
        } catch (Throwable $throwable) {
            Log::warning('[Assistente] Risposta non prodotta.', [
                'user_id' => $user->id,
                'message' => $throwable->getMessage(),
            ]);

            $conversation->messages()->create([
                'tenant_id' => $conversation->tenant_id,
                'role' => AssistantMessage::ROLE_ASSISTANT,
                'content' => 'Non sono riuscito a rispondere a questa domanda. '
                    .'Prova a riformularla indicando l\'azienda o la pratica.',
                'error' => $throwable->getMessage(),
            ]);
        }

        $conversation->update(['last_message_at' => now()]);

        return $conversation->refresh();
    }

    /**
     * I due passaggi: scelta degli strumenti, poi spiegazione.
     *
     * @return array{0: string, 1: array<int, array<string, mixed>>, 2: int|null}
     */
    private function answer(
        User $user,
        string $question,
        AssistantConversation $conversation,
        AssistantChannel $channel,
    ): array {
        $plan = $this->plan($user, $question, $conversation, $channel);

        $used = [];
        $payload = [];

        foreach (array_slice($plan, 0, self::MAX_TOOL_CALLS) as $call) {
            $name = (string) ($call['strumento'] ?? $call['tool'] ?? '');
            $arguments = $call['parametri'] ?? $call['arguments'] ?? [];

            if (! is_array($arguments)) {
                $arguments = [];
            }

            try {
                $result = $this->tools($channel)->execute($name, $user, $arguments);

                /*
                 * Il canale decide cosa il modello puo' VEDERE.
                 *
                 * La rimozione avviene qui, sui dati, e non sul testo finale:
                 * un filtro in uscita si aggira con una formattazione
                 * diversa, un valore mai ricevuto no.
                 */
                $result = $this->policy->scrub($result, $channel);

                $payload[] = ['strumento' => $name, 'risultato' => $result];

                $used[] = [
                    'tool' => $name,
                    'arguments' => $arguments,
                    'rows' => $this->countRows($result),
                    'truncated' => (bool) ($result['truncated'] ?? false),
                ];
            } catch (RuntimeException $exception) {
                /*
                 * Un errore di uno strumento non interrompe la risposta: si
                 * passa al modello come esito, così può dirlo all'utente
                 * («quell'azienda non è fra le tue») invece di rispondere nel
                 * vuoto o di non rispondere affatto.
                 */
                $payload[] = ['strumento' => $name, 'errore' => $exception->getMessage()];

                $used[] = [
                    'tool' => $name,
                    'arguments' => $arguments,
                    'error' => $exception->getMessage(),
                ];
            }
        }

        if ($payload === []) {
            return [
                $channel->isClientFacing()
                    // Si elenca cosa SA fare, non cosa non sa: «non ho
                    // capito» lascia il cliente a indovinare la riformulazione.
                    ? 'Su questa domanda non riesco ad aiutarti. Posso dirti a che punto '
                        .'sono le tue pratiche, cosa ci serve da te, quanto hai speso e '
                        .'cosa scade. Per il resto scrivi allo studio: ti risponde chi '
                        .'segue la tua pratica.'
                    : 'Non ho trovato uno strumento adatto a questa domanda. '
                        .'Posso rispondere su pratiche, scadenze, avvisi, documenti, '
                        .'opportunità, azioni in ritardo e ore lavorate.',
                $used,
                null,
            ];
        }

        $response = $this->gateway->generate(new AiRequest(
            purpose: 'Assistente: risposta'.$channel->auditSuffix(),
            clientFacing: $channel->isClientFacing(),
            prompt: $this->explainPrompt($question, $payload, $channel),
            actor: $user,
            systemPrompt: $this->explainSystemPrompt($channel),
            timeoutSeconds: 45,
            temperature: 0.2,
        ));

        // `enforce()` e' la seconda rete: un modello puo' inventare un importo
        // anche senza averne visto uno.
        $answer = $this->policy->enforce(trim($response->text), $channel);

        return [$answer, $used, $response->interactionId];
    }

    /**
     * Primo passaggio: quali strumenti chiamare.
     *
     * @return array<int, array<string, mixed>>
     */
    private function plan(
        User $user,
        string $question,
        AssistantConversation $conversation,
        AssistantChannel $channel = AssistantChannel::Web,
    ): array {
        $response = $this->gateway->generate(new AiRequest(
            purpose: 'Assistente: scelta strumenti'.$channel->auditSuffix(),
            clientFacing: $channel->isClientFacing(),
            prompt: $this->planPrompt($question, $conversation, $channel),
            actor: $user,
            expectsJson: true,
            timeoutSeconds: 30,
            systemPrompt: $this->planSystemPrompt($channel),
            // Temperatura bassa: qui non serve creatività, serve che scelga
            // sempre lo stesso strumento per la stessa domanda.
            temperature: 0.0,
        ));

        $json = $response->json();

        if (! is_array($json)) {
            return [];
        }

        $calls = $json['chiamate'] ?? $json['calls'] ?? $json;

        if (! is_array($calls)) {
            return [];
        }

        // Scarta tutto ciò che non è una chiamata con un nome di strumento
        // esistente: il modello può inventare, il registro no.
        return array_values(array_filter(
            $calls,
            fn ($call): bool => is_array($call)
                && $this->tools($channel)->has((string) ($call['strumento'] ?? $call['tool'] ?? ''))
        ));
    }

    private function planSystemPrompt(AssistantChannel $channel = AssistantChannel::Web): string
    {
        if ($channel->isClientFacing()) {
            /*
             * Nel catalogo del cliente non esiste `cerca_clienti`.
             *
             * L'istruzione dello staff dice di chiamarlo quando la domanda
             * nomina un'azienda: ripetuta qui farebbe sprecare un giro al
             * modello su uno strumento che non c'e', e - peggio - gli
             * suggerirebbe che cercare un'azienda sia una cosa che qui si fa.
             */
            return <<<'TESTO'
Sei il pianificatore di un assistente che risponde all'azienda cliente di uno
studio di consulenza, dentro la sua area riservata.

Il tuo unico compito è scegliere quali strumenti di lettura chiamare per
rispondere alla domanda. NON devi rispondere alla domanda.

Rispondi SOLO con un oggetto JSON in questa forma, senza testo intorno:

{"chiamate": [{"strumento": "nome_strumento", "parametri": {...}}]}

Regole:
- usa al massimo 4 chiamate;
- gli strumenti leggono sempre e solo i dati dell'azienda che sta chiedendo:
  non esiste un parametro per indicare un'altra azienda, e non va inventato;
- se la domanda nomina una pratica, passala nel parametro «pratica»;
- se non serve nessuno strumento, rispondi {"chiamate": []};
- non inventare nomi di strumenti o parametri che non sono nell'elenco.
TESTO;
        }

        return <<<'TESTO'
Sei il pianificatore di un assistente che risponde su una piattaforma di
consulenza aziendale e finanza agevolata.

Il tuo unico compito è scegliere quali strumenti di lettura chiamare per
rispondere alla domanda. NON devi rispondere alla domanda.

Rispondi SOLO con un oggetto JSON in questa forma, senza testo intorno:

{"chiamate": [{"strumento": "nome_strumento", "parametri": {...}}]}

Regole:
- usa al massimo 4 chiamate;
- se la domanda nomina un'azienda senza darne l'id, la prima chiamata deve
  essere cerca_clienti;
- se non serve nessuno strumento, rispondi {"chiamate": []};
- non inventare nomi di strumenti o parametri che non sono nell'elenco.
TESTO;
    }

    private function planPrompt(
        string $question,
        AssistantConversation $conversation,
        AssistantChannel $channel,
    ): string {
        $catalogo = $this->tools($channel)->catalogueAsText();
        $storico = $this->historyAsText($conversation);

        $contesto = $storico === ''
            ? ''
            : "\n\nScambi precedenti in questa conversazione, per capire i riferimenti:\n".$storico;

        return <<<TESTO
Strumenti disponibili:
{$catalogo}

Data di oggi: {$this->today()}.{$contesto}

Domanda:
{$question}
TESTO;
    }

    private function explainSystemPrompt(AssistantChannel $channel = AssistantChannel::Web): string
    {
        if ($channel->isClientFacing()) {
            /*
             * Qui si parla all'imprenditore, non all'operatore.
             *
             * Le due regole in piu' rispetto allo staff non sono di tono: la
             * prima tiene fuori il gergo interno (gli stati arrivano gia'
             * tradotti dalle Resource, e il modello non deve reintrodurre
             * «in istruttoria»); la seconda vieta di dare pareri su
             * ammissibilita' e tempi dell'ente, che sono il genere di frase
             * che un cliente ripete al telefono come se fosse una conferma
             * dello studio.
             */
            return <<<'TESTO'
Sei l'assistente dell'area riservata di uno studio di consulenza. Parli
direttamente all'imprenditore della sua azienda, in italiano, con parole
semplici e tono cortese.

Regole, in ordine di importanza:

1. USA SOLO I DATI CHE TI SONO STATI PASSATI. Non aggiungere niente che non
   sia nei risultati, nemmeno se plausibile. Se un dato non c'è, dillo.
2. NON FARE CALCOLI. Importi, percentuali e residui sono già calcolati nei
   dati: riportali come sono.
3. NIENTE GERGO INTERNO. Gli stati ti arrivano già scritti per il cliente:
   usa quelle parole. Non parlare di istruttoria, SAL, bussola, capitoli di
   spesa, regole del bando o processi dello studio.
4. NON DARE PARERI. Non dire se una spesa sarà ammessa, se il contributo sarà
   concesso, quanto tempo ci metterà l'ente, né cosa conviene fare: su queste
   cose risponde lo studio. Se la domanda è di questo tipo, di' che la
   giriamo a chi segue la pratica.
5. CITA LE PAGINE. Quando parli di una pratica riporta il suo link fra quelli
   presenti nei dati, in formato markdown, così si può aprire.
6. Niente preamboli. Comincia dal contenuto.
7. Se non c'è niente da segnalare, dillo in una riga: «non risulta nulla da
   mandare» è una risposta utile, un elenco vuoto no.
TESTO;
        }

        $base = <<<'TESTO'
Sei l'assistente di uno studio di consulenza che segue aziende su commesse
(Metodo 4A) e pratiche di finanza agevolata. Parli a un operatore dello
studio, in italiano, in modo diretto e asciutto.

Regole, in ordine di importanza:

1. USA SOLO I DATI CHE TI SONO STATI PASSATI. Non aggiungere informazioni che
   non sono nei risultati degli strumenti, nemmeno se plausibili. Se un dato
   non c'è, dillo.
2. NON FARE CALCOLI. Giornate, percentuali, scostamenti e totali sono già
   calcolati nei dati: riportali come sono. Se un numero che serve non c'è,
   dì che non è disponibile invece di ricavarlo.
3. CITA I RECORD. Quando parli di una pratica, di una commessa o di
   un'azienda, riporta il suo link fra quelli presenti nei dati, in formato
   markdown. Una risposta senza riferimenti non si può verificare.
4. Se un campo "truncated" è vero, di' che l'elenco è parziale e quante righe
   ci sono in tutto.
5. Se uno strumento ha restituito un errore, dillo con parole semplici.
6. Niente preamboli. Non dire «certamente» o «ecco la risposta»: comincia dal
   contenuto.
7. Se i dati sono vuoti, dì che non c'è niente — non riempire la risposta con
   spiegazioni generiche su come funziona la piattaforma.
TESTO;

        if ($channel !== AssistantChannel::Telegram) {
            return $base;
        }

        /*
         * Su Telegram si aggiungono due vincoli.
         *
         * Gli importi sono gia' stati rimossi dai dati: questa istruzione non
         * e' la difesa, e' il modo di far dire al modello «apri FIANCA»
         * invece di dire «non disponibile» su un dato che esiste.
         */
        return $base.<<<'TESTO'

VINCOLI DI QUESTO CANALE (chat su telefono):

8. NIENTE IMPORTI IN EURO. Non sono nei dati di proposito. Se servisse un
   valore, di' di aprire FIANCA Growth. Le percentuali invece ci sono: usale.
9. RISPOSTE BREVI. Poche righe, elenchi con «-», niente tabelle: si legge su
   un telefono. Al massimo cinque voci, poi di' quante altre ce ne sono.
TESTO;
    }

    /**
     * @param  array<int, array<string, mixed>>  $payload
     */
    private function explainPrompt(
        string $question,
        array $payload,
        AssistantChannel $channel = AssistantChannel::Web,
    ): string {
        $dati = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);

        $chiede = $channel->isClientFacing() ? 'del cliente' : 'dell\'operatore';
        $filtro = $channel->isClientFacing()
            ? 'già filtrati sulla sua azienda'
            : 'già filtrati su ciò che questo operatore può vedere';

        return <<<TESTO
Domanda {$chiede}:
{$question}

Data di oggi: {$this->today()}.

Dati letti dalla piattaforma ({$filtro}, e con i numeri già calcolati):
{$dati}

Rispondi alla domanda usando solo questi dati.
TESTO;
    }

    /**
     * Lo storico recente, come testo.
     *
     * Serve a capire i riferimenti: «e su quella pratica?» non significa
     * niente senza il messaggio precedente. Limitato in profondità perché
     * una conversazione lunga mandata intera costa token e peggiora la
     * scelta dello strumento invece di migliorarla.
     */
    private function historyAsText(AssistantConversation $conversation): string
    {
        $messages = $conversation->messages()
            ->orderByDesc('id')
            ->limit(self::HISTORY_DEPTH + 1)
            ->get()
            ->reverse()
            // L'ultimo è la domanda corrente, già nel prompt.
            ->slice(0, self::HISTORY_DEPTH);

        $lines = [];

        foreach ($messages as $message) {
            $lines[] = sprintf(
                '%s: %s',
                $message->isFromAssistant() ? 'Assistente' : 'Domanda',
                Str::limit($message->content, 400)
            );
        }

        return implode("\n", $lines);
    }

    private function today(): string
    {
        return now()->locale('it')->isoFormat('dddd D MMMM YYYY');
    }

    /**
     * Quante righe ha restituito uno strumento.
     *
     * Serve al pannello «dati usati»: «stato_pratiche, 3 righe» dice a chi
     * legge su quanto è costruita la risposta.
     *
     * @param  array<string, mixed>  $result
     */
    private function countRows(array $result): ?int
    {
        foreach (['clients', 'applications', 'actions', 'alerts', 'documents', 'opportunities', 'deadlines', 'projects', 'rows'] as $key) {
            if (isset($result[$key]) && is_array($result[$key])) {
                return count($result[$key]);
            }
        }

        return null;
    }

    /**
     * Domande di esempio, per chi apre la pagina la prima volta.
     *
     * Non sono un abbellimento: un campo di testo vuoto davanti a uno
     * strumento nuovo non viene usato, perché nessuno sa cosa può chiedere.
     * Queste sono le domande che il committente ha portato come esempio.
     *
     * @return array<int, string>
     */
    public function suggestedQuestions(): array
    {
        return [
            'Cosa è in ritardo?',
            'Quali pratiche hanno la rendicontazione entro 60 giorni e la spesa sotto il 70%?',
            'Quali avvisi bloccanti sono aperti?',
            'Quante giornate abbiamo pianificato e quante ne abbiamo consumate?',
            'Quali documenti obbligatori mancano sulle pratiche aperte?',
            'Ci sono bandi da valutare?',
            'Come sta andando il portafoglio?',
        ];
    }

    /**
     * Registra il feedback su una risposta.
     *
     * Scrive su `ai_interactions.user_feedback`, dov'era già previsto: una
     * colonna nuova su `assistant_messages` avrebbe prodotto due valori da
     * tenere allineati.
     */
    public function recordFeedback(User $user, int $messageId, string $feedback): void
    {
        $message = AssistantMessage::query()
            ->whereKey($messageId)
            ->whereHas('conversation', fn ($query) => $query->where('user_id', $user->id))
            ->first();

        if ($message === null || $message->ai_interaction_id === null) {
            return;
        }

        DB::table('ai_interactions')
            ->where('id', $message->ai_interaction_id)
            ->update(['user_feedback' => $feedback]);
    }
}
