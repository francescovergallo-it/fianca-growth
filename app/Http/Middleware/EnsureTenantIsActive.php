<?php

namespace App\Http\Middleware;

use App\Models\Tenant;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Uno studio sospeso non entra.
 *
 * Serve a sospendere un abbonamento senza cancellare niente: i dati restano,
 * il registro di chi ha fatto cosa resta, l'accesso no. L'alternativa —
 * eliminare gli utenti — distruggerebbe proprio la traccia che un domani
 * potrebbe servire a entrambe le parti.
 *
 * Fa **logout** invece di mostrare un errore a ogni pagina: una sessione
 * aperta che rimbalza su ogni richiesta è il modo per ritrovarsi con un utente
 * che non capisce se è dentro o fuori.
 *
 * Il superadmin è escluso dal controllo: deve poter entrare in uno studio
 * sospeso, altrimenti riattivarlo richiederebbe un accesso al database.
 */
class EnsureTenantIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->isSuperadmin()) {
            return $next($request);
        }

        // Il tenant di default non si cerca nemmeno: su un'installazione a uno
        // studio solo, un errore qui chiuderebbe fuori tutti.
        $tenant = Tenant::query()->whereKey($user->tenant_id)->first();

        if ($tenant === null || $tenant->is_active) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors([
            'email' => 'L\'accesso di questo studio è sospeso. Contatta l\'amministratore della piattaforma.',
        ]);
    }
}
