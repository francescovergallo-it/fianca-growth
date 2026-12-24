<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    | ssl_verify: non impostarla significa verifica TLS attiva. Un valore
    | false vale solo fuori produzione ed e' ignorato in produzione.
    | La via corretta su Windows e' FIANCA_CA_BUNDLE, non disattivare la
    | verifica: vedi App\Support\TlsVerification e docs/WINDOWS_TLS.md.
    */

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash'),
        'ssl_verify' => env('GEMINI_SSL_VERIFY'),
    ],

    /*
    | Claude (Anthropic). La chiave si imposta dall'Area Configurazioni
    | (salvata cifrata a database) oppure da ANTHROPIC_API_KEY.
    */
    'claude' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'model' => env('ANTHROPIC_MODEL', 'claude-opus-5'),
        'ssl_verify' => env('ANTHROPIC_SSL_VERIFY'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Vertex AI
    |--------------------------------------------------------------------------
    |
    | Lo stesso modello Gemini, servito da una REGIONE DICHIARATA: su Vertex la
    | regione sta nell'host dell'endpoint
    | (`europe-west8-aiplatform.googleapis.com`), ed e' l'unico modo per sapere
    | dove viene elaborata una richiesta.
    |
    | Si attiva con FIANCA_AI_PROVIDER=vertex_ai.
    |
    | Il service account e' DISTINTO da quello di Drive, e non c'e' nessuna
    | ricaduta automatica sull'altro: una chiave sola per leggere i documenti
    | dei clienti e per parlare col modello significa che chi la compromette
    | ottiene entrambe le cose. Gli serve il ruolo «Utente Vertex AI» sul
    | progetto.
    |
    */

    'vertex_ai' => [
        'project_id' => env('GOOGLE_VERTEX_PROJECT_ID'),

        // Vuoto = si usa `fianca.ai.region`, dove la scelta e' gia'
        // dichiarata: due valori per la stessa cosa finirebbero per
        // discostarsi, e quello sbagliato sarebbe quello che nessuno guarda.
        'location' => env('GOOGLE_VERTEX_LOCATION'),

        'credentials' => env('GOOGLE_VERTEX_CREDENTIALS'),
        'model' => env('GOOGLE_VERTEX_MODEL', 'gemini-2.5-flash'),
    ],

    'google_drive' => [
        'service_account_credentials' => env('GOOGLE_DRIVE_SERVICE_ACCOUNT_CREDENTIALS'),

        /*
         * Drive condiviso: dove vivono i documenti dei clienti.
         *
         * Quando e' impostato, il service account accede come se' stesso in
         * quanto membro del Drive, e l'impersonazione qui sotto viene
         * ignorata. L'id comincia per `0A`: e' l'id del Drive, non di una
         * cartella dentro.
         *
         * Con il Drive personale i file appartengono a una persona: il giorno
         * in cui quell'account cambia o viene disattivato, la piattaforma
         * perde l'accesso a tutti i documenti.
         */
        'shared_drive_id' => env('GOOGLE_DRIVE_SHARED_DRIVE_ID'),

        /*
         * Utente impersonato, solo in assenza di un Drive condiviso.
         *
         * Il default e' VUOTO di proposito. Prima valeva un indirizzo
         * concreto: togliere la variabile dal `.env` non toglieva
         * l'impersonazione, la riportava a quell'indirizzo — cioe' il
         * passaggio al Drive condiviso sembrava fatto e non lo era.
         */
        'impersonated_user' => env('GOOGLE_DRIVE_IMPERSONATED_USER'),

        'browser_root_folder_id' => env('GOOGLE_DRIVE_BROWSER_ROOT_FOLDER_ID'),

        /*
         * Dati dei clienti sul Drive: spento finché lo studio non lo accende
         * dalle Impostazioni. Non è nel `.env` di proposito: è una scelta di
         * ogni studio sui dati dei suoi clienti, non della piattaforma.
         */
        'client_documents' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Google Calendar
    |--------------------------------------------------------------------------
    |
    | L'appuntamento di onboarding sul calendario dello studio.
    |
    | `calendar_id` accetta l'id (`c_...@group.calendar.google.com`) oppure
    | direttamente l'URL del feed iCal copiato da Google: l'id si estrae da
    | solo. Pretendere l'id ritagliato a mano produrrebbe soltanto
    | configurazioni sbagliate.
    |
    | ATTENZIONE: il feed `.../public/basic.ics` e' in SOLA LETTURA. Per creare
    | eventi serve autorizzare il service account SUL CALENDARIO: in Google
    | Calendar, «Impostazioni e condivisione» → «Condividi con persone
    | specifiche» → il suo indirizzo con permesso «Apportare modifiche agli
    | eventi». Senza, l'API risponde «calendario non trovato» anche con l'id
    | giusto.
    |
    */

    'google_calendar' => [
        'calendar_id' => env('GOOGLE_CALENDAR_ID'),

        // Vuoto = si riusano le credenziali di Drive. Qui la condivisione e'
        // esplicita e per singolo calendario, quindi un service account solo
        // non amplia cio' che puo' leggere: il permesso lo da' chi condivide.
        'credentials' => env('GOOGLE_CALENDAR_CREDENTIALS'),

        'appointment_minutes' => (int) env('GOOGLE_CALENDAR_APPOINTMENT_MINUTES', 60),
    ],

    'google_workspace' => [
        'client_id' => env('GOOGLE_WORKSPACE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_WORKSPACE_CLIENT_SECRET'),
        'redirect_uri' => env('GOOGLE_WORKSPACE_REDIRECT_URI'),
        'ssl_verify' => env('GOOGLE_WORKSPACE_SSL_VERIFY'),
    ],

    'notifications' => [
        'team_reminder_emails' => env('TEAM_REMINDER_EMAILS', ''),
    ],

];
