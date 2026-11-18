<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Protegge una rotta con un GRUPPO di ruoli, non con un elenco.
 *
 * `role:staff`, `role:write`, `role:admin`, `role:client`. L'elenco dei ruoli
 * di ogni gruppo sta in `UserRole`.
 *
 * Perché non i ruoli uno per uno: con le liste scritte a mano, aggiungere un
 * ruolo voleva dire ritrovare tutte le quaranta occorrenze nelle rotte, e
 * quella dimenticata non si manifesta come errore — nega l'accesso a chi
 * dovrebbe averlo, o lo concede a chi non dovrebbe. Un nome di gruppo
 * sbagliato invece solleva subito, con il messaggio che dice quali esistono.
 */
class EnsureUserRole
{
    public function handle(Request $request, Closure $next, string ...$groups): Response
    {
        if ($groups === []) {
            return $next($request);
        }

        $ammessi = [];

        foreach ($groups as $group) {
            $ammessi = [...$ammessi, ...UserRole::group($group)];
        }

        $role = $request->user()?->role?->value;

        if ($role === null || ! in_array($role, $ammessi, true)) {
            abort(403);
        }

        return $next($request);
    }
}
