<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Su quale azienda sta lavorando chi ne segue più d'una.
 *
 * L'azienda attiva è una per persona, non una per scheda del browser. Chi
 * tiene aperta una pagina dell'azienda A e intanto passa alla B da un'altra
 * scheda, o dal telefono, caricherebbe sulla B un documento della A. La pagina
 * dice quindi con l'intestazione `X-Azienda` per chi è stata disegnata
 * (resources/js/app.js), e qui una scrittura che non torna si ferma.
 */
class EnsureActiveCompany
{
    public const HEADER = 'X-Azienda';

    /** Il cambio di azienda è per definizione una richiesta che non torna. */
    private const ALWAYS_ALLOWED = ['client-area.company.switch'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isClientUser() || PreviewClientArea::isActive($request)) {
            return $next($request);
        }

        $companyIds = $user->companyIds();

        // L'azienda attiva è stata tolta o archiviata: si passa a una delle
        // altre, invece di mostrare un'area vuota.
        if ($companyIds !== [] && ! in_array((int) $user->client_id, $companyIds, true)) {
            $user->switchToCompany($companyIds[0]);
        }

        if (count($companyIds) > 1
            && ! $request->isMethodSafe()
            && ! $request->routeIs(self::ALWAYS_ALLOWED)
            && (int) $request->header(self::HEADER) !== (int) $user->client_id) {
            $message = 'Nel frattempo siete passati a '.($user->client->company_name ?? 'un\'altra azienda')
                .': non abbiamo salvato nulla. Controllate l\'azienda in alto e ripetete l\'operazione.';

            // Una chiamata JSON non sa seguire un reindirizzamento.
            return $request->expectsJson()
                ? response()->json(['message' => $message], 409)
                : redirect()->route('client-area.index')->with('error', $message);
        }

        return $next($request);
    }
}
