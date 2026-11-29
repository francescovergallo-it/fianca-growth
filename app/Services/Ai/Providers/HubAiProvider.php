<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\AiRequest;
use App\Services\Ai\AiResponse;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Services\Hub\HubAiDelegation;
use App\Services\Hub\HubClient;
use App\Services\Hub\HubSession;
use App\Services\Hub\HubUnavailable;
use App\Support\DocxText;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;

/**
 * L'AI di Growth passa dall'hub FIANCA, sempre (decisione del 29/11/2026).
 *
 * Niente chiavi del fornitore in Growth e nessuna chiamata diretta: l'hub
 * conta i token, scala il credito del cliente o usa la sua chiave, e applica
 * i tetti. Growth fa quello che faceva già prima di uscire: maschera i dati
 * personali, chiede il consenso per i documenti, registra l'interazione
 * (`AiGateway`). Qui si traduce soltanto la richiesta nella forma dell'hub
 * (AVVISO_MODULI_ai.md, «Aggiornamento 29/11/2026»).
 *
 * Chi paga è sempre una persona: il gettone di chi è collegato, o la delega
 * che un lavoro in coda ha ricevuto da chi l'ha avviato. Senza nessuno dei
 * due non si chiama l'hub.
 */
class HubAiProvider implements AiProvider
{
    /** Somma dei file per richiesta, prima del base64. */
    public const MAX_BYTES = 20 * 1024 * 1024;

    public const MAX_BLOCCHI = 40;

    public const MAX_TOKENS = 8192;

    /** Tipi che l'hub accetta così come sono. */
    private const TIPI = ['application/pdf' => 'document', 'image/png' => 'image', 'image/jpeg' => 'image', 'image/jpg' => 'image'];

    public function __construct(
        private HubClient $hub,
        private HubSession $sessione,
        private HubAiDelegation $deleghe,
    ) {}

    public function name(): string
    {
        return 'hub';
    }

    public function isConfigured(): bool
    {
        return HubClient::configurato();
    }

    public function defaultModel(): string
    {
        // Il modello lo sceglie l'hub: qui resta un'etichetta per il registro.
        return 'hub-fianca';
    }

    /**
     * L'AI è attiva per questa persona su Growth? (`GET /api/ai/stato`)
     *
     * Tenuto cinque minuti in cache per gettone: la risposta cambia quando lo
     * staff accende il modulo o il Banco concede il cliente, non a ogni
     * pagina.
     *
     * @return array{attiva: bool, motivo: ?string}
     */
    public function stato(): array
    {
        $token = $this->sessione->token();
        if ($token === null || ! $this->isConfigured()) {
            return ['attiva' => false, 'motivo' => 'nessuna_sessione'];
        }

        return Cache::remember('hub:ai:stato:'.hash('sha256', $token), 300, function () use ($token): array {
            try {
                $risposta = $this->hub->aiStato($token);
            } catch (HubUnavailable) {
                return ['attiva' => false, 'motivo' => 'hub_irraggiungibile'];
            }

            return [
                'attiva' => (bool) $risposta->json('attiva', false),
                'motivo' => $risposta->json('motivo'),
            ];
        });
    }

    public function generate(AiRequest $request): AiResponse
    {
        $delega = $this->deleghe->corrente();
        $token = $delega === null ? $this->sessione->token() : null;

        if ($delega === null && $token === null) {
            throw AiGatewayException::hubNoPerson();
        }

        $corpo = $this->corpo($request);
        $timeout = $request->hasDocuments() ? 200 : 70;
        $inizio = microtime(true);

        try {
            $risposta = $delega !== null
                ? $this->hub->aiDelegatoEsegui($delega, $corpo, $timeout)
                : $this->hub->aiEsegui((string) $token, $corpo, $timeout);
        } catch (HubUnavailable $e) {
            throw AiGatewayException::providerUnreachable($this->name(), $e->getMessage());
        }

        $this->rifiutaSeServe($risposta, $delega !== null);

        return new AiResponse(
            text: (string) $risposta->json('testo', ''),
            model: $this->defaultModel(),
            provider: $this->name(),
            // Niente contenuti nel grezzo: solo i numeri del consumo.
            raw: ['importo_scalato' => $risposta->json('importo_scalato')],
            tokensInput: is_numeric($risposta->json('token_input')) ? (int) $risposta->json('token_input') : null,
            tokensOutput: is_numeric($risposta->json('token_output')) ? (int) $risposta->json('token_output') : null,
            durationMs: (int) round((microtime(true) - $inizio) * 1000),
        );
    }

    /**
     * La richiesta nella forma di `esegui`.
     *
     * @return array<string, mixed>
     */
    private function corpo(AiRequest $request): array
    {
        $blocchi = [['type' => 'text', 'text' => $request->prompt]];
        $byte = 0;

        foreach ($request->documents as $documento) {
            $tipo = strtolower((string) ($documento['mime_type'] ?? ''));
            $contenuto = (string) ($documento['content'] ?? '');

            if (isset(self::TIPI[$tipo])) {
                $byte += strlen($contenuto);
                $blocchi[] = [
                    'type' => self::TIPI[$tipo],
                    'media_type' => $tipo === 'image/jpg' ? 'image/jpeg' : $tipo,
                    'data' => base64_encode($contenuto),
                ];

                continue;
            }

            // DOC/DOCX e testo si convertono qui: l'hub accetta solo PDF e
            // immagini, e ai modelli serve comunque il testo.
            $testo = match (true) {
                str_starts_with($tipo, 'text/') => $contenuto,
                str_contains($tipo, 'wordprocessingml') => DocxText::from($contenuto),
                default => throw AiGatewayException::hubRejected(
                    'il formato '.($tipo ?: 'sconosciuto').' non si legge: caricalo in PDF o DOCX.'
                ),
            };

            $blocchi[] = ['type' => 'text', 'text' => $testo];
        }

        if ($byte > self::MAX_BYTES) {
            throw AiGatewayException::hubRejected(
                'i file insieme superano i 20 MB. Carica solo le pagine che servono, o dividi il documento.'
            );
        }

        if (count($blocchi) > self::MAX_BLOCCHI) {
            throw AiGatewayException::hubRejected('troppi file in una richiesta (al massimo '.(self::MAX_BLOCCHI - 1).').');
        }

        $sistema = (string) $request->systemPrompt;
        // L'hub non ha un'opzione «solo JSON»: lo si chiede nelle istruzioni.
        if ($request->expectsJson) {
            $sistema = trim($sistema."\n\nRispondi solo con JSON valido, senza testo prima o dopo e senza blocchi di codice.");
        }

        $corpo = [
            'messaggi' => [[
                'role' => 'user',
                // Solo testo: una stringa, come prima dei documenti.
                'content' => count($blocchi) === 1 ? $request->prompt : $blocchi,
            ]],
        ];

        if ($sistema !== '') {
            $corpo['sistema'] = mb_substr($sistema, 0, 50000);
        }

        if ($request->temperature !== null) {
            $corpo['temperatura'] = max(0.0, min(1.0, $request->temperature));
        }

        if ($request->maxOutputTokens !== null) {
            $corpo['max_tokens'] = min(self::MAX_TOKENS, $request->maxOutputTokens);
        }

        return $corpo;
    }

    private function rifiutaSeServe(Response $risposta, bool $delega): void
    {
        if ($risposta->successful()) {
            return;
        }

        $esito = (string) $risposta->json('esito', '');

        throw match (true) {
            $risposta->status() === 403 || $esito === 'non_abilitata' => AiGatewayException::hubNotEnabled(),
            $risposta->status() === 402 || $esito === 'saldo_insufficiente' => AiGatewayException::hubCreditExhausted(),
            $esito === 'tetto_delega_superato' => AiGatewayException::hubCapReached(true),
            $risposta->status() === 429 => AiGatewayException::hubCapReached(false),
            $esito === 'delega_non_valida' => AiGatewayException::hubDelegationInvalid((string) $risposta->json('motivo', '')),
            $risposta->status() === 422 => AiGatewayException::hubRejected(
                (string) ($risposta->json('errore') ?: 'il documento non si legge (protetto, troppe pagine o illeggibile).')
            ),
            $risposta->status() === 401 => AiGatewayException::hubNoPerson(),
            default => AiGatewayException::providerError($this->name(), $risposta->status()),
        };
    }
}
