<?php

namespace App\Services\Telegram;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Unico punto da cui si parla con l'API di Telegram.
 *
 * Mandare un messaggio **non solleva**: il webhook deve rispondere 200 a
 * Telegram comunque. Se risponde un errore, Telegram ritenta lo stesso
 * aggiornamento, e un invio fallito diventerebbe una domanda rielaborata più
 * volte — con una chiamata al modello ogni volta.
 */
class TelegramClient
{
    public function isConfigured(): bool
    {
        return filled(config('telegram.bot_token'));
    }

    /**
     * Manda un messaggio. Vero se Telegram l'ha accettato.
     */
    public function sendMessage(string $chatId, string $text): bool
    {
        if (! $this->isConfigured() || trim($text) === '') {
            return false;
        }

        try {
            $response = $this->request()->post('/sendMessage', [
                'chat_id' => $chatId,
                'text' => $this->trim($text),

                /*
                 * Nessun parse_mode.
                 *
                 * Con Markdown, Telegram rifiuta l'intero messaggio se una
                 * parentesi o un underscore non sono bilanciati — e i nomi
                 * delle aziende e dei file contengono di tutto. Una risposta
                 * non consegnata per un carattere è peggio di una senza
                 * grassetto.
                 */
                'disable_web_page_preview' => true,
            ]);

            if ($response->successful()) {
                return true;
            }

            Log::warning('[Telegram] Invio non riuscito.', [
                'stato' => $response->status(),
                'descrizione' => $response->json('description'),
            ]);

            return false;
        } catch (\Throwable $exception) {
            Log::warning('[Telegram] Invio non riuscito.', [
                'motivo' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Registra il webhook con il segreto.
     *
     * Il segreto è la parte che conta: Telegram lo rimanda nell'header a ogni
     * chiamata, e senza verifica l'endpoint sarebbe pubblico — chiunque
     * conosca l'URL potrebbe simulare un messaggio da un `chat_id`
     * autorizzato.
     *
     * @return array{ok: bool, message: string}
     */
    public function setWebhook(string $url, string $secret): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'message' => 'Token del bot non configurato.'];
        }

        if (! str_starts_with($url, 'https://')) {
            return [
                'ok' => false,
                'message' => 'Telegram accetta solo webhook in https. In locale serve un tunnel.',
            ];
        }

        if (trim($secret) === '') {
            return [
                'ok' => false,
                'message' => 'TELEGRAM_WEBHOOK_SECRET non impostato: senza, l\'endpoint '
                    .'sarebbe pubblico e un messaggio si potrebbe falsificare.',
            ];
        }

        try {
            $response = $this->request()->post('/setWebhook', [
                'url' => $url,
                'secret_token' => $secret,
                // Solo i messaggi: non servono modifiche, inline query o
                // altro, e non riceverli è una superficie in meno.
                'allowed_updates' => ['message'],
                'drop_pending_updates' => true,
            ]);

            return $response->successful()
                ? ['ok' => true, 'message' => 'Webhook registrato su '.$url]
                : [
                    'ok' => false,
                    'message' => (string) ($response->json('description') ?? 'Errore sconosciuto.'),
                ];
        } catch (\Throwable $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function testConnection(): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'message' => 'Token del bot non configurato.'];
        }

        try {
            $response = $this->request()->get('/getMe');
        } catch (\Throwable $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        if (! $response->successful()) {
            return [
                'ok' => false,
                'message' => (string) ($response->json('description') ?? 'Token rifiutato.'),
            ];
        }

        return [
            'ok' => true,
            'message' => sprintf(
                'Collegato come @%s.',
                (string) ($response->json('result.username') ?? 'senza nome')
            ),
        ];
    }

    private function request(): PendingRequest
    {
        $token = (string) config('telegram.bot_token');

        if ($token === '') {
            throw new RuntimeException('Token del bot Telegram non configurato.');
        }

        return Http::baseUrl(rtrim((string) config('telegram.api_base_url'), '/').'/bot'.$token)
            ->timeout(max(5, (int) config('telegram.timeout_seconds', 15)))
            ->acceptJson();
    }

    /**
     * Telegram rifiuta i messaggi oltre 4096 caratteri.
     *
     * Il taglio qui è l'ultima difesa: la risposta è già accorciata dal
     * profilo di canale. Se arriva comunque troppo lunga, meglio un messaggio
     * tagliato di uno non consegnato.
     */
    private function trim(string $text): string
    {
        return mb_strlen($text) > 4000 ? mb_substr($text, 0, 3990).'…' : $text;
    }
}
