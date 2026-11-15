<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un utente autenticato ma senza ruolo non accede a nulla.
 *
 * Il default di `users.role` è NULL: chi viene creato senza ruolo esplicito
 * resta parcheggiato sulla pagina "Account in attesa di abilitazione" finché
 * un amministratore non gli assegna un ruolo.
 */
class EnsureUserIsActivated
{
    /**
     * Rotte raggiungibili anche senza ruolo.
     *
     * @var array<int, string>
     */
    private const ALLOWED_ROUTES = [
        'pending-activation',
        'logout',
        'password.confirm',
        'password.update',
        'verification.notice',
        'verification.verify',
        'verification.send',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || $user->hasRole()) {
            return $next($request);
        }

        if (in_array((string) $request->route()?->getName(), self::ALLOWED_ROUTES, true)) {
            return $next($request);
        }

        return redirect()->route('pending-activation');
    }
}
