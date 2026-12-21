<?php

namespace App\Http\Middleware;

use App\Models\User;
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
 *
 * Unica eccezione: i CLIENTI LOCALI (`User::isLocalClient()`). Non fanno parte
 * dell'organizzazione, vivono dentro Growth e non hanno un gettone dell'hub da
 * verificare; per loro non si passa di qui. L'eccezione è sul confine stretto
 * `isLocalClient()` e non sulla sola assenza del gettone: l'accesso
 * d'emergenza (superadmin locale, id 1) ha gettone nullo ma NON è un cliente,
 * e lasciarlo passare salterebbe anche il secondo fattore.
 */
class EnsureHubSession
{
    /** Ora d'accesso di un cliente locale, in sessione: la revoca la confronta. */
    public const ACCESSO_LOCALE_AT = 'accesso_locale_at';

    public function __construct(
        private HubSession $sessione,
        private HubAuthenticator $hub,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! config('fianca.hub.accesso') || ($user = $request->user()) === null) {
            return $next($request);
        }

        // Cliente locale: niente verifica hub, ma resta soggetto a
        // `sessioni_valide_da` (un reset o una chiusura forzata chiudono anche
        // le sue sessioni già aperte), confrontata con l'ora d'accesso tenuta
        // in sessione — qui non c'è un gettone dell'hub da cui leggerla.
        if ($user->isLocalClient()) {
            if ($this->clienteLocaleRevocato($request, $user)) {
                return $this->chiudi($request, 'La tua sessione è scaduta: rientra con le tue credenziali.');
            }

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

        return $this->chiudi($request, 'Il tuo accesso è cambiato su FIANCA, o la sessione è scaduta: rientra con le tue credenziali.');
    }

    private function clienteLocaleRevocato(Request $request, User $user): bool
    {
        if ($user->sessioni_valide_da === null) {
            return false;
        }

        $acceso = (int) $request->session()->get(self::ACCESSO_LOCALE_AT, 0);

        // Sessione senza ora d'accesso (anomala) o aperta prima della revoca:
        // si chiude. Meglio un rientro che una sessione che ignora la revoca.
        return $acceso === 0 || $acceso < $user->sessioni_valide_da->getTimestamp();
    }

    private function chiudi(Request $request, string $messaggio): Response
    {
        $this->sessione->dimentica();
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', $messaggio);
    }
}
