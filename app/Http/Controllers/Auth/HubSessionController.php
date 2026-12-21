<?php

namespace App\Http\Controllers\Auth;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureHubSession;
use App\Models\User;
use App\Services\Hub\HubAuthenticator;
use App\Services\Hub\HubClient;
use App\Services\Hub\HubLoginResult;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * L'accesso quando l'identità sta nell'hub FIANCA.
 *
 * Growth chiede email e password e le passa all'hub, poi l'eventuale codice
 * del secondo fattore. Non le conserva e non le registra: la password non
 * finisce né a database né nei log.
 */
class HubSessionController extends Controller
{
    private const SFIDA = 'hub_sfida';

    public function __construct(private HubAuthenticator $hub) {}

    public function store(Request $request): RedirectResponse
    {
        $dati = $request->validate([
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
        ]);

        // Smistamento, senza ripieghi fra le due vie: un cliente locale entra
        // con la password locale di Growth e non tocca mai l'hub; chiunque
        // altro passa dall'hub. Un'email dell'hub non si autentica in locale
        // (password nulla), una locale non va all'hub (darebbe «non abilitato»).
        $riga = User::withoutGlobalScopes()->where('email', $dati['email'])->first();
        if ($riga?->isLocalClient()) {
            return $this->accessoLocaleCliente($request, $dati);
        }

        $chiave = 'accesso-hub:'.Str::lower($dati['email']).'|'.$request->ip();
        if (RateLimiter::tooManyAttempts($chiave, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Troppi tentativi. Riprova fra '.RateLimiter::availableIn($chiave).' secondi.',
            ]);
        }

        $esito = $this->hub->login($dati['email'], $dati['password']);

        if ($esito->esito === HubLoginResult::SERVE_TOTP) {
            RateLimiter::clear($chiave);
            // La sfida resta sul server, non in un campo nascosto della pagina.
            $request->session()->put(self::SFIDA, $esito->dati['sfida']);

            return redirect()->route('hub.totp');
        }

        if ($esito->riuscito()) {
            RateLimiter::clear($chiave);

            return $this->entra($request, $esito);
        }

        if ($esito->esito === HubLoginResult::CREDENZIALI) {
            RateLimiter::hit($chiave, 60);
        }

        return $this->rifiuta($esito);
    }

    public function totp(Request $request): Response|RedirectResponse
    {
        if (blank($request->session()->get(self::SFIDA))) {
            return redirect()->route('login');
        }

        return Inertia::render('Auth/HubTotp');
    }

    public function verifyTotp(Request $request): RedirectResponse
    {
        $sfida = (string) $request->session()->get(self::SFIDA, '');
        if ($sfida === '') {
            return redirect()->route('login');
        }

        $dati = $request->validate(['codice' => ['required', 'string', 'max:40']]);

        $esito = $this->hub->totp($sfida, trim($dati['codice']));

        if ($esito->riuscito()) {
            $request->session()->forget(self::SFIDA);

            return $this->entra($request, $esito);
        }

        if ($esito->esito === HubLoginResult::CODICE_ERRATO) {
            throw ValidationException::withMessages(['codice' => $esito->messaggio()]);
        }

        // Sfida scaduta, sconosciuta o finita: si ricomincia dalla password.
        $request->session()->forget(self::SFIDA);

        return $this->rifiuta($esito);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $this->hub->esci();

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * Accesso di un cliente locale: password di Growth, mai l'hub.
     *
     * Le condizioni (ruolo client, nessuna identità hub) stanno nel `where`
     * dell'attempt, non in un controllo dopo l'accesso: così solo un cliente
     * locale può entrare da qui, qualunque riga combaci con l'email. Limite di
     * tentativi per sola email (l'hub conta email+IP; qui la via è un'altra) e
     * stesso testo d'errore della via hub, per non rivelare quali email siano
     * locali.
     */
    private function accessoLocaleCliente(Request $request, array $dati): RedirectResponse
    {
        $chiave = 'accesso-locale:'.Str::lower($dati['email']);
        if (RateLimiter::tooManyAttempts($chiave, 5)) {
            throw ValidationException::withMessages([
                'email' => 'Troppi tentativi. Riprova fra '.RateLimiter::availableIn($chiave).' secondi.',
            ]);
        }

        $riuscito = Auth::guard('web')->attempt([
            'email' => $dati['email'],
            'password' => $dati['password'],
            'role' => UserRole::Client->value,
            'hub_utente_id' => null,
        ]);

        if (! $riuscito) {
            RateLimiter::hit($chiave, 60);

            return redirect()->route('login')
                ->withErrors(['email' => 'Email o password non corrette.'])
                ->withInput($request->only('email'));
        }

        RateLimiter::clear($chiave);
        $request->session()->regenerate();
        // L'ora d'accesso: EnsureHubSession ci confronta `sessioni_valide_da`
        // per chiudere le sessioni locali già aperte dopo una revoca.
        $request->session()->put(EnsureHubSession::ACCESSO_LOCALE_AT, now()->getTimestamp());

        return redirect()->intended($request->user()->homeUrl());
    }

    private function entra(Request $request, HubLoginResult $esito): RedirectResponse
    {
        Auth::login($esito->user);
        // `regenerate` cambia l'id della sessione e ne conserva i dati: i
        // gettoni dell'hub appena messi restano.
        $request->session()->regenerate();

        return redirect()->intended($esito->user->homeUrl());
    }

    private function rifiuta(HubLoginResult $esito): RedirectResponse
    {
        $ritorno = redirect()->route('login')->withErrors(['email' => $esito->messaggio()])->withInput(request()->only('email'));

        if ($esito->esito === HubLoginResult::TOTP_DA_ATTIVARE) {
            $ritorno->with('hub_attiva_su', $esito->dati['attiva_su'] ?? HubClient::pagina('cruscotto/sicurezza'));
        }

        return $ritorno;
    }
}
