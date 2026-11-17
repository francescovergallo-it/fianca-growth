<?php

namespace App\Http\Controllers;

use App\Services\Telegram\TelegramAgentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * L'endpoint che Telegram chiama.
 *
 * È l'unica rotta della piattaforma senza sessione, quindi l'unica dove
 * l'autenticazione dev'essere costruita a mano. Due controlli, entrambi
 * necessari:
 *
 * 1. **il segreto del webhook.** Telegram lo rimanda nell'header
 *    `X-Telegram-Bot-Api-Secret-Token` a ogni chiamata. Senza verifica,
 *    l'endpoint è pubblico e chiunque conosca l'URL può simulare un messaggio
 *    proveniente da un `chat_id` autorizzato — e l'autorizzazione del canale
 *    si basa proprio su quello. Il confronto è a tempo costante;
 * 2. **il collegamento della chat**, che fa `TelegramAgentService`.
 *
 * Risponde **sempre 200**, anche quando non fa niente. Su una risposta di
 * errore Telegram ritenta lo stesso aggiornamento con backoff, e una domanda
 * rielaborata è una chiamata al modello in più ogni volta. L'unica eccezione è
 * il segreto sbagliato: là il 403 è l'informazione giusta, e non c'è niente da
 * ritentare.
 */
class TelegramWebhookController extends Controller
{
    public function __invoke(Request $request, TelegramAgentService $agent): JsonResponse
    {
        if (! (bool) config('telegram.enabled', false)) {
            return response()->json(['ok' => true]);
        }

        $atteso = (string) config('telegram.webhook_secret');

        /*
         * Un segreto non configurato NON vale «qualunque segreto».
         *
         * Senza questo ramo, dimenticare la variabile d'ambiente in produzione
         * aprirebbe l'endpoint a tutti — e sembrerebbe funzionare.
         */
        if ($atteso === '') {
            Log::warning('[Telegram] Webhook chiamato senza segreto configurato.');

            return response()->json(['ok' => false], 403);
        }

        $ricevuto = (string) $request->header('X-Telegram-Bot-Api-Secret-Token', '');

        if (! hash_equals($atteso, $ricevuto)) {
            Log::warning('[Telegram] Webhook con segreto errato.', [
                'ip' => $request->ip(),
            ]);

            return response()->json(['ok' => false], 403);
        }

        $agent->handle($request->all());

        return response()->json(['ok' => true]);
    }
}
