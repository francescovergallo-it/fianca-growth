<?php

namespace App\Http\Middleware;

use App\Services\Hub\HubAuthenticator;
use App\Services\Hub\HubSession;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Con l'accesso dall'hub, chi è dentro resta dentro solo finché l'hub è
 * d'accordo.
 *
 * Ogni cinque minuti (o a gettone scaduto) si ripassa da `verifica`: una
 * persona spenta sull'hub, una password reimpostata, un secondo fattore
 * cambiato, una licenza decaduta o un accesso tolto chiudono la sessione
 * qui entro quel tempo. Il modulo non mostra un errore: rimanda al login,
 * come per una sessione scaduta (contratto, §4bis e §6).
 *
 * Una sessione senza gettone dell'hub — aperta con la password locale prima
 * che l'interruttore si accendesse — si chiude subito: con l'hub acceso
 * l'unica porta è l'hub.
 */
class EnsureHubSession
{
    public function __construct(
        private HubSession $sessione,
        private HubAuthenticator $hub,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('fianca.hub.accesso') || ($user = $request->user()) === null) {
            return $next($request);
        }

        // Revocata dall'hub dopo che questa sessione si è aperta
        // (`fianca:hub-revoche`): spenta, password reimpostata, 2FA cambiato.
        $revocata = $user->sessioni_valide_da !== null
            && $this->sessione->accesoAt() < $user->sessioni_valide_da->getTimestamp();

        $valida = $this->sessione->presente()
            && ! $revocata
            && (! ($this->sessione->daRiverificare() || $this->sessione->scaduto())
                || $this->hub->riverifica($user));

        if ($valida) {
            return $next($request);
        }

        $this->sessione->dimentica();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')
            ->with('status', 'Il tuo accesso è cambiato su FIANCA, o la sessione è scaduta: rientra con le tue credenziali.');
    }
}
