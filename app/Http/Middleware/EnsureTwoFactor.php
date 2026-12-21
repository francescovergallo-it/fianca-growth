<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Secondo fattore: configurazione obbligatoria e verifica a ogni accesso.
 *
 * Gemello di `ForcePasswordChange`: intercetta la navigazione e dirotta,
 * invece di aggiungere un controllo in ogni controller.
 *
 * Due casi distinti, e la distinzione conta:
 *
 * 1. **da configurare** — il ruolo lo richiede e l'utente non l'ha ancora
 *    attivato: si dirotta sulla pagina di configurazione. Non si blocca
 *    l'accesso, si blocca il *lavoro* finché non è configurato;
 * 2. **da verificare** — l'utente l'ha attivato e la sessione non è stata
 *    confermata: si chiede il codice.
 *
 * Il codice si chiede **a ogni nuovo accesso**, scelta del committente: la
 * conferma vive nella sessione e non in un cookie «ricordami». Un cookie che
 * salta il secondo fattore per trenta giorni riduce il 2FA a una formalità —
 * chi lo rubasse non avrebbe bisogno del telefono.
 *
 * Come per il gate della privacy, il middleware è scritto per **non bloccare
 * quando non deve**: le rotte della configurazione, della verifica e il
 * logout passano sempre, altrimenti il reindirizzamento girerebbe su se
 * stesso e non ci sarebbe modo di uscire.
 */
class EnsureTwoFactor
{
    /** Chiave di sessione della conferma. */
    public const SESSION_KEY = 'two_factor_confirmed_at';

    /**
     * Rotte raggiungibili senza secondo fattore confermato.
     *
     * Costante e non stringhe sparse: un'omissione qui produce un giro
     * infinito di redirect, che è il tipo di guasto che si scopre in
     * produzione.
     */
    public const ALWAYS_ALLOWED = [
        'two-factor.enroll',
        'two-factor.store',
        'two-factor.confirm',
        'two-factor.challenge',
        'two-factor.verify',
        'logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $request->routeIs(self::ALWAYS_ALLOWED)) {
            return $next($request);
        }

        // Con l'accesso dall'hub il secondo fattore è dell'hub: un secondo
        // fattore anche qui sarebbe un'altra app autenticatrice e un altro
        // elenco di codici di recupero (contratto, «Cosa NON fa il modulo»).
        // I clienti locali fanno eccezione: vivono dentro Growth, quindi il
        // loro secondo fattore (facoltativo per il ruolo) è quello di Growth.
        if (config('fianca.hub.accesso') && ! $user->isLocalClient()) {
            return $next($request);
        }

        /*
         * Il cambio password obbligatorio viene PRIMA.
         *
         * Chi deve cambiare la password è già dirottato da
         * `ForcePasswordChange`: intervenire anche qui farebbe litigare i due
         * middleware, e l'utente rimbalzerebbe fra due pagine.
         */
        if ($user->must_change_password) {
            return $next($request);
        }

        if ($user->needsTwoFactorEnrollment()) {
            return $this->redirect($request, 'two-factor.enroll');
        }

        if ($user->hasTwoFactorEnabled() && ! $request->session()->has(self::SESSION_KEY)) {
            return $this->redirect($request, 'two-factor.challenge');
        }

        return $next($request);
    }

    /**
     * Dirotta, distinguendo le richieste Inertia.
     *
     * Una visita Inertia che riceve un redirect lo segue via XHR e l'utente
     * resta sulla pagina: serve il 409 con `X-Inertia-Location`, che è il
     * modo con cui Inertia forza una navigazione vera.
     */
    private function redirect(Request $request, string $route): Response
    {
        if ($request->header('X-Inertia')) {
            return response('', 409)->header('X-Inertia-Location', route($route));
        }

        return redirect()->route($route);
    }
}
