<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Registrazione pubblica
    |--------------------------------------------------------------------------
    |
    | Quando è disattivata (default) le rotte `register` non vengono nemmeno
    | registrate e rispondono 404. Gli utenti si creano solo da pannello admin
    | (staff) o tramite invito firmato (clienti).
    |
    */

    'registration_enabled' => (bool) env('FIANCA_REGISTRATION_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Multi-tenant soft
    |--------------------------------------------------------------------------
    |
    | La colonna `tenant_id` esiste già sulle entità core. Finché il prodotto
    | serve un solo studio il filtro resta spento: accenderlo attiva il global
    | scope su clients, projects, project_phases, time_entries, ai_interactions.
    |
    */

    'tenancy_enforced' => (bool) env('FIANCA_TENANCY_ENFORCED', false),

    'default_tenant' => (string) env('FIANCA_DEFAULT_TENANT', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Account amministratore iniziale
    |--------------------------------------------------------------------------
    |
    | Usati solo dal seeder. Nessun valore di default nel codice: se l'email
    | manca il seeder si ferma, se la password manca viene generata casuale e
    | stampata una sola volta in console.
    |
    */

    'admin' => [
        'email' => env('FIANCA_ADMIN_EMAIL'),
        'name' => env('FIANCA_ADMIN_NAME', 'Amministratore'),
        // Compatibilità con la vecchia chiave PAN4A_ADMIN_PASSWORD.
        'password' => env('FIANCA_ADMIN_PASSWORD', env('PAN4A_ADMIN_PASSWORD')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Inviti utente
    |--------------------------------------------------------------------------
    */

    'invitations' => [
        'expires_hours' => (int) env('FIANCA_INVITATION_EXPIRES_HOURS', 72),
    ],

    /*
    |--------------------------------------------------------------------------
    | Intelligenza artificiale
    |--------------------------------------------------------------------------
    |
    | `provider` è predisposto per il passaggio a Vertex AI in regione UE:
    | oggi è implementato solo `gemini_api`.
    |
    */

    'ai' => [
        'provider' => (string) env('FIANCA_AI_PROVIDER', 'gemini_api'),
        'region' => (string) env('FIANCA_AI_REGION', 'europe-west8'),
        'retention_months' => (int) env('FIANCA_AI_RETENTION_MONTHS', 12),
        'intermediate_files_retention_days' => (int) env('FIANCA_AI_FILES_RETENTION_DAYS', 90),
        // Richieste AI al minuto per utente, applicate da AiGateway.
        'rate_limit_per_minute' => (int) env('FIANCA_AI_RATE_LIMIT_PER_MINUTE', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | TLS
    |--------------------------------------------------------------------------
    |
    | Percorso di un CA bundle (cacert.pem) da passare a Guzzle come `verify`.
    | Serve su Windows per non dover disattivare la verifica del certificato.
    | Vedi docs/WINDOWS_TLS.md.
    |
    */

    'ca_bundle' => env('FIANCA_CA_BUNDLE'),

];
