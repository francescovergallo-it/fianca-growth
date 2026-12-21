<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chi ha `must_change_password = true` non naviga finché non cambia password.
 *
 * Succede per l'admin creato dal seeder con password generata e per gli
 * utenti a cui l'admin ha reimpostato la password a mano.
 */
class ForcePasswordChange
{
    /**
     * @var array<int, string>
     */
    private const ALLOWED_ROUTES = [
        'password.change',
        'password.update',
        'logout',
        'pending-activation',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->must_change_password) {
            return $next($request);
        }

        // Con l'accesso dall'hub lo staff cambia la password sull'hub, non qui;
        // i clienti locali, che vivono dentro Growth, restano soggetti al
        // cambio obbligatorio come con l'hub spento.
        if (config('fianca.hub.accesso') && ! $user->isLocalClient()) {
            return $next($request);
        }

        if (in_array((string) $request->route()?->getName(), self::ALLOWED_ROUTES, true)) {
            return $next($request);
        }

        return redirect()->route('password.change');
    }
}
