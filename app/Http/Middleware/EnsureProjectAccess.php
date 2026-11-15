<?php

namespace App\Http\Middleware;

use App\Models\Client;
use App\Models\Project;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chiude gli accessi tramite ID nell'URL.
 *
 * Applicato al gruppo di rotte che contiene i parametri {project} e {client},
 * verifica la visibilità della risorsa prima di entrare nel controller.
 * Nessuna rotta con {project} deve restare fuori da questo gruppo: il test
 * Tests\Feature\Security\RouteCoverageTest fallisce se succede.
 *
 * Il permesso di scrittura resta a carico delle policy (update/delete/...)
 * e del middleware di ruolo: qui si decide solo *su quale cliente* l'utente
 * può operare.
 */
class EnsureProjectAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            abort(403);
        }

        $project = $request->route('project');

        if ($project instanceof Project) {
            abort_unless($user->can('view', $project), 403);
        }

        $client = $request->route('client');

        if ($client instanceof Client) {
            abort_unless($user->can('view', $client), 403);
        }

        return $next($request);
    }
}
