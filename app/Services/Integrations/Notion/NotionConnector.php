<?php

namespace App\Services\Integrations\Notion;

use App\Services\Integrations\Contracts\ExternalWorkspaceConnector;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Client dell'API Notion.
 *
 * Unico punto da cui si parla con Notion, e si occupa delle tre cose che
 * altrimenti andrebbero ripetute in ogni job:
 *
 * **Frequenza.** Notion accetta circa 3 richieste al secondo; superarlo
 * restituisce 429 e, insistendo, blocca l'integrazione. Il riallineamento
 * notturno su cento pratiche farebbe cento richieste di fila: qui c'è una
 * pausa calcolata sull'ultima chiamata, condivisa fra processi tramite cache
 * — due worker in parallelo non devono sommare le loro frequenze.
 *
 * **Tentativi.** 429 e 5xx si ritentano con attesa crescente (1s, 2s, 4s):
 * copre con margine il `Retry-After` che Notion manda sui 429, che e'
 * tipicamente intorno al secondo. I 4xx diversi da 429 NON si ritentano — un
 * token sbagliato o una proprieta' inesistente non migliorano riprovando, e
 * ritentarli maschera l'errore vero dietro tre tentativi.
 *
 * **Versione fissa.** `Notion-Version` è una costante di configurazione e non
 * «l'ultima»: Notion cambia il formato delle proprietà fra versioni, e
 * seguire l'ultima significa che una mattina la sincronizzazione smette di
 * funzionare per un cambio che nessuno ha chiesto.
 */
class NotionConnector implements ExternalWorkspaceConnector
{
    /** Chiave di cache dell'ultima chiamata, per la frequenza. */
    private const RATE_KEY = 'notion:last_request_at';

    public function name(): string
    {
        return 'Notion';
    }

    public function isConfigured(): bool
    {
        return filled($this->token());
    }

    public function upsertPage(string $databaseId, array $properties, ?string $pageId = null): string
    {
        if (blank($databaseId)) {
            throw new RuntimeException('Nessun database Notion configurato per questa destinazione.');
        }

        if ($pageId !== null) {
            /*
             * Aggiornamento: si manda `archived: false` insieme alle
             * proprietà.
             *
             * Serve a far "tornare" una pagina archiviata a mano in Notion:
             * senza, una pratica riaperta resterebbe archiviata là e
             * sembrerebbe chiusa.
             */
            $response = $this->request()->patch("/pages/{$pageId}", [
                'properties' => $properties,
                'archived' => false,
            ]);

            $this->assertOk($response, 'aggiornamento della pagina');

            return $pageId;
        }

        $response = $this->request()->post('/pages', [
            'parent' => ['database_id' => $databaseId],
            'properties' => $properties,
        ]);

        $this->assertOk($response, 'creazione della pagina');

        $id = $response->json('id');

        if (! is_string($id) || $id === '') {
            throw new RuntimeException('Notion non ha restituito l\'id della pagina creata.');
        }

        return $id;
    }

    public function archivePage(string $pageId): void
    {
        $response = $this->request()->patch("/pages/{$pageId}", ['archived' => true]);

        $this->assertOk($response, 'archiviazione della pagina');
    }

    public function queryDatabase(string $databaseId, array $filter = [], int $limit = 100): array
    {
        if (blank($databaseId)) {
            return [];
        }

        $payload = ['page_size' => min(100, max(1, $limit))];

        if ($filter !== []) {
            $payload['filter'] = $filter;
        }

        $rows = [];
        $cursor = null;

        /*
         * Impaginazione.
         *
         * Notion restituisce 100 righe per volta. Fermarsi alla prima pagina
         * sembrerebbe funzionare su un database piccolo e perderebbe le righe
         * dalla centounesima in poi su quello vero — e nessuno se ne
         * accorgerebbe.
         */
        do {
            if ($cursor !== null) {
                $payload['start_cursor'] = $cursor;
            }

            $response = $this->request()->post("/databases/{$databaseId}/query", $payload);

            $this->assertOk($response, 'lettura del database');

            foreach ((array) $response->json('results', []) as $row) {
                $rows[] = $row;

                if (count($rows) >= $limit) {
                    return $rows;
                }
            }

            $cursor = $response->json('next_cursor');
        } while ($response->json('has_more') === true && $cursor !== null);

        return $rows;
    }

    public function pagePlainText(string $pageId, int $maxBlocks = 100): string
    {
        $response = $this->request()->get("/blocks/{$pageId}/children", [
            'page_size' => min(100, max(1, $maxBlocks)),
        ]);

        $this->assertOk($response, 'lettura dei blocchi');

        $lines = [];

        foreach ((array) $response->json('results', []) as $block) {
            $type = $block['type'] ?? null;

            if (! is_string($type) || ! isset($block[$type]['rich_text'])) {
                continue;
            }

            $text = collect($block[$type]['rich_text'])
                ->map(fn ($piece): string => (string) ($piece['plain_text'] ?? ''))
                ->implode('');

            if (trim($text) !== '') {
                $lines[] = $text;
            }
        }

        return implode("\n", $lines);
    }

    public function testConnection(): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'message' => 'Token Notion non configurato.',
            ];
        }

        try {
            $response = $this->request()->get('/users/me');
        } catch (RuntimeException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        if ($response->successful()) {
            return [
                'ok' => true,
                'message' => sprintf(
                    'Collegato come «%s».',
                    $response->json('name') ?? $response->json('bot.owner.user.name') ?? 'integrazione'
                ),
            ];
        }

        return [
            'ok' => false,
            'message' => $this->readableError($response),
        ];
    }

    /**
     * Verifica che un database esista e sia condiviso con l'integrazione.
     *
     * È l'errore più comune in assoluto: in Notion un'integrazione vede solo
     * le pagine che le sono state **condivise esplicitamente**, e un database
     * creato dopo non lo è. Il messaggio dice cosa fare invece di riportare
     * «object_not_found».
     *
     * @return array{ok: bool, message: string}
     */
    public function testDatabase(string $databaseId): array
    {
        if (blank($databaseId)) {
            return ['ok' => false, 'message' => 'Nessun ID indicato.'];
        }

        try {
            $response = $this->request()->get('/databases/'.$databaseId);
        } catch (RuntimeException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        if ($response->successful()) {
            $title = collect((array) $response->json('title', []))
                ->map(fn ($piece): string => (string) ($piece['plain_text'] ?? ''))
                ->implode('');

            return [
                'ok' => true,
                'message' => sprintf('Trovato: «%s».', $title !== '' ? $title : 'senza titolo'),
            ];
        }

        if ($response->status() === 404) {
            return [
                'ok' => false,
                'message' => 'Database non trovato. In Notion apri il database, '
                    .'menu «…» → «Connections» → aggiungi questa integrazione: '
                    .'senza la condivisione esplicita l\'integrazione non lo vede.',
            ];
        }

        return ['ok' => false, 'message' => $this->readableError($response)];
    }

    /**
     * La richiesta, con tentativi e rispetto della frequenza.
     */
    private function request(): PendingRequest
    {
        $this->throttle();

        return Http::baseUrl((string) config('notion.base_url'))
            ->withToken((string) $this->token())
            ->withHeaders([
                'Notion-Version' => (string) config('notion.version'),
            ])
            ->timeout((int) config('notion.timeout_seconds', 20))
            ->retry(
                times: (int) config('notion.max_retries', 3),
                // Attesa crescente: 1s, 2s, 4s.
                sleepMilliseconds: fn (int $attempt): int => (int) (1000 * 2 ** ($attempt - 1)),
                /*
                 * Il secondo argomento che Laravel passa qui è la
                 * `PendingRequest`, non la risposta: la risposta si prende
                 * dall'eccezione. Scritto male, il primo 4xx non diventava
                 * un errore leggibile ma un TypeError.
                 */
                when: fn (\Throwable $exception): bool => $this->shouldRetry(
                    $exception instanceof RequestException ? $exception->response : null
                ),
                // `throw: false`: l'esito si valuta in `assertOk()`, che
                // traduce il codice di Notion in un messaggio utile. Con
                // `throw: true` arriverebbe un'eccezione di Guzzle e il
                // motivo vero resterebbe nel corpo della risposta.
                throw: false,
            );
    }

    /**
     * Si ritenta?
     *
     * Solo 429 e 5xx. Un 401 (token sbagliato), un 404 (database non
     * condiviso) o un 400 (proprietà inesistente) non migliorano
     * riprovando, e ritentarli maschera l'errore vero dietro tre tentativi.
     */
    private function shouldRetry(?Response $response): bool
    {
        if ($response === null) {
            // Errore di rete: vale la pena riprovare.
            return true;
        }

        return $response->status() === 429 || $response->serverError();
    }

    /**
     * Pausa per rispettare le richieste al secondo.
     *
     * La cache e non una proprietà dell'oggetto: due worker in parallelo
     * hanno due istanze, e un contatore in memoria li farebbe sommare fino al
     * doppio del limite.
     */
    private function throttle(): void
    {
        $perSecond = max(1, (int) config('notion.requests_per_second', 3));
        $minIntervalMs = (int) (1000 / $perSecond);

        $last = (int) Cache::get(self::RATE_KEY, 0);
        $now = (int) (microtime(true) * 1000);
        $elapsed = $now - $last;

        if ($last > 0 && $elapsed < $minIntervalMs) {
            usleep(($minIntervalMs - $elapsed) * 1000);
        }

        Cache::put(self::RATE_KEY, (int) (microtime(true) * 1000), 60);
    }

    private function token(): ?string
    {
        $token = config('notion.token');

        return is_string($token) && trim($token) !== '' ? trim($token) : null;
    }

    private function assertOk(Response $response, string $operation): void
    {
        if ($response->successful()) {
            return;
        }

        $message = sprintf('Notion: %s non riuscita. %s', $operation, $this->readableError($response));

        Log::warning('[Notion] Chiamata non riuscita.', [
            'operazione' => $operation,
            'status' => $response->status(),
            'code' => $response->json('code'),
        ]);

        throw new RuntimeException($message);
    }

    /**
     * L'errore di Notion, in italiano e con l'indicazione di cosa fare.
     *
     * I codici di Notion sono precisi ma inglesi e criptici:
     * «object_not_found» non dice che manca la condivisione, che è la causa
     * nel novanta per cento dei casi.
     */
    private function readableError(Response $response): string
    {
        $code = (string) $response->json('code', '');

        return match ($code) {
            'unauthorized' => 'Token non valido o revocato: ricontrollalo in Configurazioni.',
            'restricted_resource' => 'L\'integrazione non ha i permessi su questa risorsa.',
            'object_not_found' => 'Risorsa non trovata: molto probabilmente il database '
                .'non è stato condiviso con l\'integrazione (menu «…» → «Connections»).',
            'validation_error' => 'Dati rifiutati da Notion: '
                .($response->json('message') ?? 'controlla i nomi delle proprietà nella mappatura.'),
            'rate_limited' => 'Limite di frequenza raggiunto: la sincronizzazione riprenderà.',
            'conflict_error' => 'Conflitto su una pagina modificata contemporaneamente: si ritenta.',
            default => sprintf(
                'HTTP %d%s',
                $response->status(),
                filled($response->json('message')) ? ' — '.$response->json('message') : ''
            ),
        };
    }
}
