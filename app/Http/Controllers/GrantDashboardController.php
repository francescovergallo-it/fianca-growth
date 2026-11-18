<?php

namespace App\Http\Controllers;

use App\Models\GrantApplication;
use App\Services\Grants\GrantDashboardService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Cruscotto di finanza agevolata.
 *
 * Pagina separata dalla dashboard del Metodo 4A, non una scheda in più dentro
 * quella: le due rispondono a domande diverse. La dashboard 4A risponde a
 * «come vanno le commesse e chi ci sta lavorando», questa a «cosa devo
 * sbloccare oggi sulle pratiche». Metterle insieme avrebbe prodotto una
 * pagina che non risponde bene a nessuna delle due.
 *
 * Tutti i numeri arrivano da `GrantDashboardService`, dove ogni query passa
 * da `visibleTo($user)`. Il controller non fa conteggi: l'ha fatto una volta
 * sola chi ha scritto il service, e c'è un test che verifica che un editor
 * assegnato a un cliente non veda i numeri di un altro.
 */
class GrantDashboardController extends Controller
{
    public function __construct(private readonly GrantDashboardService $dashboard) {}

    public function index(Request $request): Response
    {
        // Chi non può vedere le pratiche non vede nemmeno i loro totali: un
        // conteggio aggregato è comunque un dato su quelle pratiche.
        Gate::authorize('viewAny', GrantApplication::class);

        $user = $request->user();

        return Inertia::render('Grants/Dashboard', [
            ...$this->dashboard->forUser($user),

            /*
             * Cosa può fare chi guarda.
             *
             * Serve a NASCONDERE i comandi, non a proteggerli: il viewer non
             * deve vedere «Verifica» e «Conferma» su documenti e fatture che
             * non può toccare, ma il controllo vincolante resta sulle policy
             * delle rispettive rotte.
             */
            'can' => [
                'manage' => (bool) $user->canWrite(),
                'administer' => (bool) $user->canAdminister(),
            ],
        ]);
    }
}
