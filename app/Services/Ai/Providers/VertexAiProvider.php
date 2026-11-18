<?php

namespace App\Services\Ai\Providers;

use App\Services\Ai\AiRequest;
use App\Services\Ai\AiResponse;
use App\Services\Ai\Contracts\AiProvider;
use App\Services\Ai\Exceptions\AiGatewayException;
use App\Support\SecretSanitizer;
use App\Support\TlsVerification;
use Google\Client as GoogleClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Gemini su Vertex AI, in una regione scelta.
 *
 * Perché esiste
 * -------------
 * Non per avere un secondo motore: il modello è lo stesso. Il punto è che su
 * Vertex **la regione sta nell'host dell'endpoint**
 * (`europe-west8-aiplatform.googleapis.com`), ed è l'unico modo per sapere
 * dove viene elaborata una richiesta. Con l'API Gemini pubblica quella
 * garanzia non c'è.
 *
 * È la differenza che conta quando nel prompt finiscono dati di aziende
 * clienti, anche mascherati: `AI_E_DATI_PERSONALI.md` dichiara la regione UE
 * come scelta, e finché il provider attivo è `gemini_api` quella dichiarazione
 * descrive un'intenzione, non il comportamento.
 *
 * Due credenziali distinte
 * ------------------------
 * Il service account di Vertex **non** è quello di Drive, e non c'è nessuna
 * ricaduta automatica sull'altro: una chiave sola per leggere i documenti dei
 * clienti e per parlare col modello significa che chi la compromette ottiene
 * entrambe le cose. Se manca, il provider lo dice invece di provarci con
 * quella sbagliata.
 *
 * Il token
 * --------
 * Vertex vuole un token OAuth2, non una chiave API. Vale un'ora e viene messo
 * in cache per cinquanta minuti: richiederlo a ogni chiamata aggiungerebbe un
 * giro di rete a **ogni** domanda dell'assistente, cioè a ogni messaggio su
 * Telegram.
 */
class VertexAiProvider implements AiProvider
{
    private const TOKEN_CACHE_KEY = 'vertex-ai:access-token';

    /**
     * Durata della cache del token.
     *
     * Dieci minuti meno della sua validità: scadere a metà di una richiesta
     * produrrebbe un 401 occasionale, cioè l'errore che costa più tempo a
     * capire perché non si riproduce.
     */
    private const TOKEN_TTL_SECONDS = 3000;

    private const SCOPE = 'https://www.googleapis.com/auth/cloud-platform';

    public function name(): string
    {
        return 'vertex_ai';
    }

    public function isConfigured(): bool
    {
        return $this->projectId() !== null
            && $this->credentialsPath() !== null
            && class_exists(GoogleClient::class);
    }

    public function defaultModel(): string
    {
        return (string) config('services.vertex_ai.model', 'gemini-2.5-flash');
    }

    /**
     * La regione in cui viene elaborata la richiesta.
     *
     * Ricade su `fianca.ai.region`, che è il posto dove la scelta è già
     * dichiarata e documentata: due valori diversi per la stessa cosa
     * finirebbero per discostarsi, e quello sbagliato sarebbe quello che
     * nessuno guarda.
     */
    public function location(): string
    {
        $location = config('services.vertex_ai.location');

        if (is_string($location) && trim($location) !== '') {
            return trim($location);
        }

        return (string) config('fianca.ai.region', 'europe-west8');
    }

    public function generate(AiRequest $request): AiResponse
    {
        $projectId = $this->projectId();

        if ($projectId === null) {
            throw AiGatewayException::notConfigured($this->name());
        }

        $model = $request->model ?? $this->defaultModel();
        $token = $this->accessToken();

        $startedAt = microtime(true);

        try {
            $response = Http::timeout($request->timeoutSeconds)
                ->withToken($token)
                ->withOptions(['verify' => TlsVerification::for('gemini')])
                ->retry(2, 500, throw: false)
                ->post($this->endpoint($projectId, $model), $this->payload($request));
        } catch (Throwable $exception) {
            throw AiGatewayException::providerUnreachable(
                $this->name(),
                SecretSanitizer::sanitize($exception->getMessage()),
            );
        }

        $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

        if (! $response->ok()) {
            /*
             * Un 401 invalida il token in cache.
             *
             * Senza, un token revocato resterebbe in cache fino alla scadenza
             * e ogni chiamata fallirebbe per cinquanta minuti: un guasto che
             * si risolve da sé è molto più difficile da diagnosticare di uno
             * che non si risolve.
             */
            if ($response->status() === 401) {
                Cache::forget(self::TOKEN_CACHE_KEY);
            }

            throw AiGatewayException::providerError($this->name(), $response->status());
        }

        $body = (array) $response->json();

        return new AiResponse(
            text: $this->textFrom($body),
            model: $model,
            provider: $this->name(),
            raw: $body,
            tokensInput: $this->intOrNull(data_get($body, 'usageMetadata.promptTokenCount')),
            tokensOutput: $this->intOrNull(data_get($body, 'usageMetadata.candidatesTokenCount')),
            durationMs: $durationMs,
        );
    }

    /**
     * L'endpoint regionale.
     *
     * La regione compare **due volte**, nell'host e nel percorso, e Vertex
     * pretende che coincidano: è la ragione per cui questo metodo esiste
     * invece di una stringa concatenata al volo.
     */
    public function endpoint(string $projectId, string $model): string
    {
        $location = $this->location();

        return sprintf(
            'https://%s-aiplatform.googleapis.com/v1/projects/%s/locations/%s/publishers/google/models/%s:generateContent',
            $location,
            $projectId,
            $location,
            $model
        );
    }

    /**
     * Il corpo della richiesta.
     *
     * Stessa forma dell'API Gemini pubblica — `contents`,
     * `systemInstruction`, `generationConfig` — perché è lo stesso modello:
     * cambia chi lo serve e da dove.
     *
     * @return array<string, mixed>
     */
    private function payload(AiRequest $request): array
    {
        $parts = [['text' => $request->prompt]];

        foreach ($request->documents as $document) {
            $parts[] = [
                'inlineData' => [
                    'mimeType' => $document['mime_type'],
                    'data' => base64_encode($document['content']),
                ],
            ];
        }

        $payload = ['contents' => [['role' => 'user', 'parts' => $parts]]];

        if (filled($request->systemPrompt)) {
            $payload['systemInstruction'] = ['parts' => [['text' => $request->systemPrompt]]];
        }

        $generationConfig = [];

        if ($request->temperature !== null) {
            $generationConfig['temperature'] = $request->temperature;
        }

        if ($request->maxOutputTokens !== null) {
            $generationConfig['maxOutputTokens'] = $request->maxOutputTokens;
        }

        if ($request->expectsJson) {
            $generationConfig['responseMimeType'] = 'application/json';
        }

        if ($generationConfig !== []) {
            $payload['generationConfig'] = $generationConfig;
        }

        return $payload;
    }

    /**
     * Il testo della risposta.
     *
     * Vertex può spezzare la risposta in più `parts`: prendere solo la prima
     * taglierebbe le risposte lunghe a metà, e il troncamento non si
     * distinguerebbe da un modello che ha risposto corto.
     */
    private function textFrom(array $body): string
    {
        $parts = data_get($body, 'candidates.0.content.parts');

        if (! is_array($parts)) {
            return '';
        }

        $testo = '';

        foreach ($parts as $part) {
            if (is_array($part) && is_string($part['text'] ?? null)) {
                $testo .= $part['text'];
            }
        }

        return $testo;
    }

    /**
     * Il token OAuth2 del service account, dalla cache quando c'è.
     */
    private function accessToken(): string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $path = $this->credentialsPath();

        if ($path === null) {
            throw AiGatewayException::notConfigured($this->name());
        }

        try {
            $client = new GoogleClient;
            $client->setAuthConfig($path);
            $client->setScopes([self::SCOPE]);

            $token = $client->fetchAccessTokenWithAssertion();
        } catch (Throwable $exception) {
            throw AiGatewayException::providerUnreachable(
                $this->name(),
                SecretSanitizer::sanitize($exception->getMessage()),
            );
        }

        $accessToken = is_array($token) ? ($token['access_token'] ?? null) : null;

        if (! is_string($accessToken) || $accessToken === '') {
            throw AiGatewayException::providerUnreachable(
                $this->name(),
                'Il service account non ha restituito un token di accesso. '
                .'Controlla che abbia il ruolo «Utente Vertex AI» sul progetto.'
            );
        }

        Cache::put(self::TOKEN_CACHE_KEY, $accessToken, self::TOKEN_TTL_SECONDS);

        return $accessToken;
    }

    private function projectId(): ?string
    {
        $id = config('services.vertex_ai.project_id');

        return is_string($id) && trim($id) !== '' ? trim($id) : null;
    }

    /**
     * Il percorso del file delle credenziali, se esiste.
     *
     * Si verifica che il **file** ci sia e non solo che la variabile sia
     * piena: un percorso sbagliato produrrebbe altrimenti un
     * `isConfigured()` vero e un errore solo alla prima chiamata reale.
     */
    private function credentialsPath(): ?string
    {
        $credentials = config('services.vertex_ai.credentials');

        if (! is_string($credentials) || trim($credentials) === '') {
            return null;
        }

        $credentials = trim($credentials);

        $path = str_starts_with($credentials, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:\\\\/', $credentials) === 1
            ? $credentials
            : base_path($credentials);

        return file_exists($path) ? $path : null;
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
