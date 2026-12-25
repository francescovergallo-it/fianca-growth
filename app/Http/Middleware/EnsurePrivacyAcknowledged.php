<?php

namespace App\Http\Middleware;

use App\Services\ClientArea\ClientAreaTextService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Presa d'atto dell'informativa privacy, al primo accesso all'Area Cliente.
 *
 * Il middleware è scritto per **non bloccare quando non deve**, e questa è la
 * sua proprietà più importante. Un gate di questo tipo, fatto male, chiude
 * fuori il cliente da tutta l'area e non c'è modo di rientrare: per questo
 *
 * - se non esiste un'informativa pubblicata non fa nulla (ed è il caso
 *   normale finché il titolare non ha scritto la sua: nessun testo
 *   segnaposto viene mai mostrato come informativa);
 * - la pagina dell'informativa e la registrazione della presa d'atto sono
 *   sempre raggiungibili, altrimenti il reindirizzamento girerebbe su se
 *   stesso;
 * - il logout è sempre raggiungibile, perché restare chiusi dentro senza
 *   poter uscire non è accettabile.
 *
 * Blocca solo l'**informativa**, che è una presa d'atto dovuta dal titolare.
 * Il consenso al trattamento tramite AI non blocca niente: un consenso
 * necessario per usare il servizio non è liberamente prestato, e quindi non è
 * un consenso valido.
 */
class EnsurePrivacyAcknowledged
{
    /**
     * Rotte raggiungibili anche senza presa d'atto.
     *
     * Costante e non stringhe sparse: un'omissione qui produce un giro
     * infinito di redirect, che è il tipo di guasto che si scopre in
     * produzione.
     */
    public const ALWAYS_ALLOWED = [
        'client-area.privacy.show',
        'client-area.privacy.acknowledge',
        // Chi segue più aziende deve poter tornare a un'altra.
        'client-area.company.switch',
        'logout',
        'profile.edit',
        'profile.update',
    ];

    public function __construct(private readonly ClientAreaTextService $texts) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isClientUser() || PreviewClientArea::isActive($request)) {
            return $next($request);
        }

        if ($request->routeIs(self::ALWAYS_ALLOWED)) {
            return $next($request);
        }

        $pending = $this->texts->pendingPrivacyFor($user);

        if ($pending === null) {
            return $next($request);
        }

        return redirect()->route('client-area.privacy.show');
    }
}
