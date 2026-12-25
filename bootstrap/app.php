<?php

use App\Http\Middleware\EnsureActiveCompany;
use App\Http\Middleware\EnsureHubSession;
use App\Http\Middleware\EnsurePrivacyAcknowledged;
use App\Http\Middleware\EnsureProjectAccess;
use App\Http\Middleware\EnsureTenantIsActive;
use App\Http\Middleware\EnsureTwoFactor;
use App\Http\Middleware\EnsureUserIsActivated;
use App\Http\Middleware\EnsureUserRole;
use App\Http\Middleware\ForcePasswordChange;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PreviewClientArea;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            /*
             * Con l'accesso dall'hub, prima di tutto: chi è stato spento
             * sull'hub esce qui, prima che gli altri controlli lo
             * mandino a configurare qualcosa.
             */
            EnsureHubSession::class,
            EnsureUserIsActivated::class,
            /*
             * Studio sospeso: prima di tutto il resto.
             *
             * Dopo l'attivazione dell'utente e prima del cambio password e del
             * secondo fattore: chiedere a qualcuno di configurare il 2FA per
             * poi dirgli che il suo studio e' sospeso sarebbe una perdita di
             * tempo con un messaggio finale che non spiega niente.
             */
            EnsureTenantIsActive::class,
            ForcePasswordChange::class,
            /*
             * Secondo fattore, DOPO il cambio password obbligatorio.
             *
             * L'ordine conta: se intervenisse prima, chi deve cambiare la
             * password e configurare il 2FA rimbalzerebbe fra due pagine.
             */
            EnsureTwoFactor::class,
            // Header di sicurezza. Ultimo: deve vedere la risposta finale,
            // comprese quelle prodotte dagli altri middleware.
            SecurityHeaders::class,
        ]);

        /*
         * I proxy fidati e il forzamento di HTTPS stanno in
         * AppServiceProvider::boot(), non qui: dentro withMiddleware() la
         * configurazione non e' ancora caricata, e `config()` solleva.
         * Leggere `env()` a questo punto sembrerebbe funzionare e poi
         * restituirebbe null con la config in cache, cioe' esattamente in
         * produzione.
         */

        /*
         * Il webhook di Telegram e' fuori dal CSRF.
         *
         * Non c'e' una sessione da proteggere: la chiamata arriva dai server
         * di Telegram, non da un browser con un cookie. Al posto del token
         * c'e' il segreto del webhook, verificato a tempo costante nel
         * controller - ed e' un controllo piu' forte, perche' il CSRF qui non
         * difenderebbe da niente.
         */
        $middleware->validateCsrfTokens(except: [
            'telegram/webhook',
        ]);

        $middleware->alias([
            'role' => EnsureUserRole::class,
            'resource.access' => EnsureProjectAccess::class,

            /*
             * Presa d'atto dell'informativa privacy, sulle sole rotte
             * dell'Area Cliente.
             *
             * Alias e non middleware globale: applicato a tutto il `web`
             * intercetterebbe anche il login e le pagine interne, e un gate
             * che blocca più di quanto deve su una pagina legale è il modo
             * più diretto per chiudere fuori qualcuno senza accorgersene.
             */
            'privacy.ack' => EnsurePrivacyAcknowledged::class,

            // L'azienda attiva, per chi ne segue più d'una.
            'company.active' => EnsureActiveCompany::class,

            // «Visualizza come cliente»: sempre prima di role:client.
            'client.preview' => PreviewClientArea::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
