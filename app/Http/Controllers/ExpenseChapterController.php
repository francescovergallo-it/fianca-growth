<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\GrantProgram;
use App\Services\Grants\CompassService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * I capitoli di spesa su tutte le pratiche insieme.
 *
 * La bussola risponde a «come va questa pratica». Questa pagina risponde a una
 * domanda diversa: **su cosa si sta spendendo**, e dove il pianificato non si
 * sta trasformando in speso. Sono due domande, e la seconda non si ricava
 * guardando venti bussole una per una.
 *
 * I numeri vengono dallo **stesso** servizio della bussola
 * (`CompassService::chaptersAcross`): due letture degli stessi importi
 * avrebbero dato due risposte diverse alla stessa domanda.
 */
class ExpenseChapterController extends Controller
{
    public function __construct(private readonly CompassService $compass) {}

    public function index(Request $request): Response
    {
        $user = $request->user();

        /*
         * Non il cliente.
         *
         * La rotta è già `role:staff`, ma il filtro vero è `visibleTo()` più
         * sotto: un utente cliente non vedrebbe nulla di altri, e qui non
         * entra comunque. Ridondante di proposito — è una pagina aggregata su
         * tutto il portafoglio.
         */
        abort_unless($user !== null && $user->isStaff(), 403);

        $programId = (int) $request->query('program', 0);
        $clientId = (int) $request->query('client', 0);
        $soloAperte = $request->query('open', '1') !== '0';

        $pratiche = GrantApplication::query()
            ->visibleTo($user)
            ->when($programId > 0, fn ($query) => $query->where('grant_program_id', $programId))
            ->when($clientId > 0, fn ($query) => $query->where('client_id', $clientId))
            ->when($soloAperte, fn ($query) => $query->open())
            ->with('client:id,company_name')
            ->get();

        return Inertia::render('Grants/ExpenseChapters', [
            'board' => $this->compass->chaptersAcross($pratiche),

            'filters' => [
                'program' => $programId > 0 ? $programId : null,
                'client' => $clientId > 0 ? $clientId : null,
                'open' => $soloAperte,
            ],

            /*
             * Le opzioni dei filtri si limitano a ciò che l'utente vede.
             *
             * Un elenco di bandi che comprende quelli di clienti non assegnati
             * direbbe, scegliendolo, «nessun dato» — e sembrerebbe un errore
             * invece di un permesso.
             */
            'programOptions' => GrantProgram::query()
                ->whereIn('id', GrantApplication::query()->visibleTo($user)
                    ->select('grant_program_id'))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (GrantProgram $p): array => ['value' => $p->id, 'label' => $p->name])
                ->all(),

            'clientOptions' => Client::query()
                ->whereIn('id', GrantApplication::query()->visibleTo($user)
                    ->select('client_id'))
                ->orderBy('company_name')
                ->get(['id', 'company_name'])
                ->map(fn (Client $c): array => ['value' => $c->id, 'label' => $c->company_name])
                ->all(),
        ]);
    }
}
