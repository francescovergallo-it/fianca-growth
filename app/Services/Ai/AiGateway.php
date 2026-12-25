<?php

namespace App\Services\Ai;

use App\Enums\AuditAction;
use App\Models\AiInteraction;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Ai\Providers\GeminiProvider;
use App\Services\Ai\Providers\HubAiProvider;
use App\Services\Ai\Providers\VertexAiProvider;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Unico punto di uscita verso i provider AI.
 *
 * In ordine, per ogni richiesta:
 * 1. verifica che il provider sia configurato;
 * 2. nega l'accesso al ruolo `client` (i suoi caricamenti vanno in coda e
 *    li verifica un operatore);
 * 3. se la richiesta riguarda un'azienda, o allega un documento, pretende
 *    l'autorizzazione di quell'azienda;
 * 4. applica il limite di frequenza per utente;
 * 5. maschera i dati personali nel prompt (PiiRedactor);
 * 6. chiama il provider;
 * 7. registra in ai_interactions SOLO il prompt già mascherato;
 * 8. riporta i valori reali al posto dei segnaposto nella risposta.
 *
 * Nessun service deve chiamare Gemini direttamente: il test
 * AiGatewayTest::test_nessun_service_chiama_il_provider_direttamente
 * fallisce se qualcuno reintroduce una chiamata HTTP sparsa.
 */
class AiGateway
{
    public function __construct(
        private PiiRedactor $redactor,
        private AuditLogger $audit,
    ) {}

    public function generate(AiRequest $request): AiResponse
    {
        $provider = $this->resolveProvider();

        if (! $provider->isConfigured()) {
            throw AiGatewayException::notConfigured($provider->name());
        }

        $this->assertActorMayUseAi($request);
        $this->assertClientAuthorisedAi($request);
        $this->assertWithinRateLimit($request);

        // Prompt e istruzione di sistema condividono la stessa mappa: lo
        // stesso valore riceve lo stesso segnaposto in entrambi.
        [$masked, $redaction] = $this->redactor->redactMany([
            'prompt' => $request->prompt,
            'system' => (string) $request->systemPrompt,
        ], $request->redaction);

        $maskedRequest = $request->withPrompt(
            $masked['prompt'],
            $masked['system'] === '' ? null : $masked['system'],
        );

        try {
            $response = $provider->generate($maskedRequest);
        } catch (AiGatewayException $exception) {
            $this->record($maskedRequest, $provider, $redaction, null, $exception);

            throw $exception;
        }

        $this->record($maskedRequest, $provider, $redaction, $response, null);

        // Solo adesso i valori reali tornano al loro posto, lato server.
        $response->text = $redaction->restore($response->text);

        return $response;
    }

    /**
     * Variante che non solleva eccezioni: utile nei job, dove un errore AI
     * non deve fare fallire l'intera elaborazione. Ritorna null e registra.
     */
    public function tryGenerate(AiRequest $request): ?AiResponse
    {
        try {
            return $this->generate($request);
        } catch (AiGatewayException $exception) {
            Log::warning('[AI] Richiesta non eseguita.', [
                'purpose' => $request->purpose,
                'reason' => $exception->reason(),
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Il nome del servizio che legge i documenti, da dire a chi li manda.
     */
    public function serviceLabel(?string $provider = null): string
    {
        return match ($provider ?? $this->resolveProvider()->name()) {
            'gemini_api' => 'Google Gemini',
            'vertex_ai' => 'Google Vertex AI',
            'hub' => 'AI di FIANCA HUB',
            default => 'servizio AI esterno',
        };
    }

    public function resolveProvider(): AiProvider
    {
        /*
         * Con l'identità dall'hub l'AI passa SEMPRE dall'hub (decisione del
         * 29/11/2026, come in Sales): nessuna chiave del fornitore in Growth,
         * qualunque cosa dica la configurazione. L'hub vuole il gettone di
         * una persona, che c'è solo con l'accesso dall'hub acceso.
         */
        if (config('fianca.hub.accesso')) {
            return app(HubAiProvider::class);
        }

        $configured = (string) config('fianca.ai.provider', 'gemini_api');

        return match ($configured) {
            'gemini_api' => app(GeminiProvider::class),

            /*
             * Vertex AI: stesso modello, regione dichiarata.
             *
             * Su Vertex la regione sta nell'host dell'endpoint, quindi e'
             * l'unico modo per sapere dove viene elaborata una richiesta.
             * Finche' il provider attivo e' `gemini_api`, la regione UE
             * dichiarata in AI_E_DATI_PERSONALI.md descrive un'intenzione e
             * non il comportamento.
             */
            'vertex_ai' => app(VertexAiProvider::class),

            default => throw AiGatewayException::unknownProvider($configured),
        };
    }

    /**
     * Il ruolo `client` passa da due porte sole.
     *
     * Il blocco resta quello di prima — un utente cliente non lancia
     * elaborazioni AI — con **una** eccezione dichiarata: le domande che fa
     * lui stesso all'assistente della sua area, dove i dati che il modello
     * riceve sono i suoi e passano dalle Resource delle sue pagine.
     *
     * Due condizioni, entrambe necessarie:
     *
     * - `clientFacing`, che solo l'assistente dell'Area Cliente mette. Un
     *   qualunque altro chiamante — un job, un comando, un controller interno
     *   — non lo mette, e quindi resta bloccato come prima;
     * - l'interruttore di configurazione, spento per default. L'Area Cliente
     *   e' un perimetro chiuso di proposito: aprirlo e' una decisione del
     *   committente, non un effetto collaterale di un rilascio.
     *
     * La seconda porta (`clientOwnDocument`, dal 20/12/2026) è la lettura
     * della propria visura in «La mia azienda»: vale solo per l'azienda su
     * cui la persona sta lavorando, e ha il suo interruttore.
     */
    private function assertActorMayUseAi(AiRequest $request): void
    {
        $actor = $request->actor ?? auth()->user();

        if ($actor === null || ! $actor->isClientUser()) {
            return;
        }

        if ($request->clientOwnDocument
            && (bool) config('fianca.client_visura.enabled', false)
            && $request->client !== null
            && (int) $request->client->id === (int) $actor->client_id) {
            return;
        }

        if (! $request->clientFacing) {
            throw AiGatewayException::clientRoleForbidden();
        }

        if (! (bool) config('fianca.client_assistant.enabled', false)) {
            throw AiGatewayException::clientAssistantDisabled();
        }
    }

    /**
     * Senza l'autorizzazione dell'azienda, niente AI sui suoi dati.
     *
     * Fino al 20/12/2026 il controllo valeva solo per i documenti interi, che
     * non si possono mascherare. Ora vale anche per i testi mascherati: il
     * fornitore elabora anche fuori dall'UE, e chi non lo accetta non usa
     * l'AI (decisione del committente).
     *
     * Le richieste che non riguardano un'azienda — la scheda di un bando, le
     * domande dello staff all'assistente — non hanno un consenso da
     * controllare. Un documento invece lo richiede sempre, anche quando non
     * si sa di chi è. Unica eccezione, dichiarata da chi chiama: i documenti
     * pubblicati da un ente (`publicDocument`), se la richiesta non riguarda
     * nessuna azienda.
     */
    private function assertClientAuthorisedAi(AiRequest $request): void
    {
        $client = $request->resolveClient();

        if ($client === null && ! $request->hasDocuments()) {
            return;
        }

        if ($request->publicDocument && $client === null && $request->project === null) {
            return;
        }

        if ($client === null || ! $client->ai_processing_consent) {
            throw AiGatewayException::consentMissing(
                $client->company_name ?? 'cliente non identificato'
            );
        }
    }

    private function assertWithinRateLimit(AiRequest $request): void
    {
        $actor = $request->actor ?? auth()->user();
        $key = 'ai:'.($actor->id ?? 'sistema');
        $maxPerMinute = (int) config('fianca.ai.rate_limit_per_minute', 20);

        if (RateLimiter::tooManyAttempts($key, $maxPerMinute)) {
            throw AiGatewayException::rateLimited(RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, 60);
    }

    /**
     * Registrazione in ai_interactions.
     *
     * `prompt_sent` contiene il prompt GIÀ MASCHERATO: è quanto è davvero
     * uscito dal server. I documenti allegati non vengono salvati, solo
     * contati.
     */
    private function record(
        AiRequest $request,
        AiProvider $provider,
        RedactionResult $redaction,
        ?AiResponse $response,
        ?AiGatewayException $exception,
    ): void {
        try {
            $client = $request->resolveClient();

            $summary = $redaction->summary();

            if ($request->hasDocuments()) {
                $summary['documenti_allegati'] = count($request->documents);
            }

            $interaction = AiInteraction::create([
                'tenant_id' => $request->project->tenant_id ?? config('fianca.default_tenant', 'default'),
                'project_id' => $request->project?->id,
                'client_id' => $client?->id,
                'user_id' => ($request->actor ?? auth()->user())?->id,
                'interaction_type' => 'custom',
                'purpose' => $request->purpose,
                'prompt_sent' => $request->prompt,
                'response_received' => $response?->text,
                'model_used' => $response->model ?? ($request->model ?? $provider->defaultModel()),
                'provider' => $provider->name(),
                'was_redacted' => $redaction->hasRedactions(),
                'redaction_summary' => $summary === [] ? null : $summary,
                'tokens_input' => $response?->tokensInput,
                'tokens_output' => $response?->tokensOutput,
                'duration_ms' => $response?->durationMs,
                'status' => $exception === null ? 'ok' : 'errore',
                'error_message' => $exception?->getMessage(),
            ]);

            // La risposta si porta dietro il riferimento alla riga appena
            // scritta: e' l'unico modo di collegare il feedback dell'utente
            // alla richiesta che lo ha prodotto senza cercare «l'ultima
            // interazione», che con due richieste in parallelo sbaglia.
            if ($response !== null) {
                $response->interactionId = $interaction->id;
            }

            $this->audit->log(
                action: AuditAction::AiRequestSent,
                subject: $request->project,
                meta: [
                    'purpose' => $request->purpose,
                    'provider' => $provider->name(),
                    'mascherati' => $redaction->placeholderCount(),
                    'documenti' => count($request->documents),
                    'esito' => $exception === null ? 'ok' : $exception->reason(),
                ],
                actor: $request->actor,
                clientId: $client?->id,
            );
        } catch (Throwable $throwable) {
            // La registrazione non deve far fallire l'elaborazione.
            Log::warning('[AI] Registrazione interazione non riuscita.', [
                'purpose' => $request->purpose,
                'message' => $throwable->getMessage(),
            ]);
        }
    }
}
