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

    'google_drive' => [
        'service_account_credentials' => env('GOOGLE_DRIVE_SERVICE_ACCOUNT_CREDENTIALS'),
        'impersonated_user' => env('GOOGLE_DRIVE_IMPERSONATED_USER', 'francescovergallo@pan4a.it'),
        'browser_root_folder_id' => env('GOOGLE_DRIVE_BROWSER_ROOT_FOLDER_ID'),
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
