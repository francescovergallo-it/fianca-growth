<?php

namespace App\Http\Middleware;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\Project;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Chiude gli accessi tramite ID nell'URL.
 *
 * Applicato al gruppo di rotte che contiene i parametri {project}, {client} e
 * {grantApplication}, verifica la visibilità della risorsa prima di entrare
 * nel controller. Nessuna rotta con quei parametri deve restare fuori da
 * questo gruppo: il test Tests\Feature\Security\RouteCoverageTest fallisce se
 * succede.
 *
 * Il permesso di scrittura resta a carico delle policy (update/delete/...)
 * e del middleware di ruolo: qui si decide solo *su quale cliente* l'utente
 * può operare.
 */
class EnsureProjectAccess
{
    /**
     * Parametri di rotta che identificano una risorsa di un cliente.
     *
     * Aggiungere qui il parametro quando nasce una nuova entità legata a un
     * cliente: dimenticarselo significa esporre i dati di un'azienda a chi
     * conosce un id.
     *
     * @var array<string, class-string<Model>>
     */
    private const GUARDED_PARAMETERS = [
        'project' => Project::class,
        'client' => Client::class,
        'grantApplication' => GrantApplication::class,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            abort(403);
        }

        foreach (self::GUARDED_PARAMETERS as $parameter => $class) {
            $resource = $request->route($parameter);

            if ($resource instanceof $class) {
                abort_unless($user->can('view', $resource), 403);
            }
        }

        return $next($request);
    }
}
