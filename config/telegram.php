<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Canale Telegram dell'assistente
    |--------------------------------------------------------------------------
    |
    | Un bot che risponde alle domande di lettura già coperte dall'assistente
    | interno: a che punto è una pratica, quale documento manca, cosa scade.
    |
    | **Solo lettura.** Nessun comando cambia uno stato, carica un documento o
    | manda qualcosa a un cliente: un messaggio su Telegram non è
    | un'autorizzazione sufficiente per un'azione che lascia traccia fuori.
    |
    */

    'enabled' => (bool) env('TELEGRAM_ENABLED', false),

    /*
     * Token del bot, da @BotFather.
     *
     * Chi lo ha può leggere e scrivere come il bot: vale quanto una password.
     */
    'bot_token' => env('TELEGRAM_BOT_TOKEN'),

    /*
     * Segreto del webhook.
     *
     * Telegram lo rimanda nell'header `X-Telegram-Bot-Api-Secret-Token` a ogni
     * chiamata. **Senza verifica, l'endpoint è pubblico**: chiunque conosca
     * l'URL potrebbe simulare un messaggio proveniente da un `chat_id`
     * autorizzato, e l'autorizzazione del canale si basa proprio su quello.
     */
    'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),

    'api_base_url' => env('TELEGRAM_API_BASE_URL', 'https://api.telegram.org'),

    'timeout_seconds' => (int) env('TELEGRAM_TIMEOUT_SECONDS', 15),

    /*
    |--------------------------------------------------------------------------
    | Abbinamento
    |--------------------------------------------------------------------------
    |
    | Il collegamento fra una chat e un utente nasce SEMPRE da dentro FIANCA:
    | si genera un codice monouso da una sessione già autenticata (password +
    | secondo fattore) e si manda al bot. Mai «chi scrive al bot è chi dice di
    | essere»: un chat_id è un numero legato a una SIM, non un'autenticazione.
    |
    */

    'enrolment' => [
        // Durata del codice monouso, in minuti.
        'code_ttl_minutes' => (int) env('TELEGRAM_CODE_TTL_MINUTES', 10),

        /*
         * Ogni quanti giorni il collegamento va riconfermato.
         *
         * Chiude i canali dimenticati: un telefono cambiato e non revocato
         * resterebbe un accesso aperto a tempo indeterminato.
         */
        'reconfirm_days' => (int) env('TELEGRAM_RECONFIRM_DAYS', 90),

        // Tentativi di codice sbagliato per chat prima del blocco temporaneo.
        'max_code_attempts' => (int) env('TELEGRAM_MAX_CODE_ATTEMPTS', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Limite di frequenza per chat
    |--------------------------------------------------------------------------
    |
    | In aggiunta a quello per utente già applicato da AiGateway. Serve anche
    | come freno in caso di canale compromesso: una chat rubata non può
    | scaricare il portafoglio a forza di domande.
    |
    */

    'rate_limit' => [
        'per_minute' => (int) env('TELEGRAM_RATE_PER_MINUTE', 6),
        'per_day' => (int) env('TELEGRAM_RATE_PER_DAY', 100),
    ],

    /*
    |--------------------------------------------------------------------------
    | Cosa può uscire sul canale
    |--------------------------------------------------------------------------
    |
    | Telegram è un servizio di terze parti su cui non abbiamo controllo di
    | accesso, e le chat dei bot non sono cifrate end-to-end: il profilo di
    | risposta è più stretto di quello web.
    |
    | Decisione del committente (17/11/2026): **solo percentuali, mai euro**.
    | «Rendicontato il 60%» è l'informazione utile in mobilità; il valore in
    | euro è il dato sensibile che non serve davvero.
    |
    */

    'answer' => [
        'hide_amounts' => (bool) env('TELEGRAM_HIDE_AMOUNTS', true),

        // Telegram taglia i messaggi oltre 4096 caratteri: si accorcia prima,
        // altrimenti la risposta arriva mozzata a metà frase.
        'max_chars' => (int) env('TELEGRAM_MAX_CHARS', 3500),
    ],

];
