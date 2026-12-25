<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\User;
use App\Services\Grants\GrantDashboardService;
use App\Services\Monitoring\PlanVarianceService;

/**
 * I numeri d'insieme del portafoglio visibile all'utente.
 *
 * Riusa il cruscotto e `PlanVarianceService`: i numeri che l'assistente
 * racconta e quelli che l'operatore vede in pagina devono coincidere.
 * Ricalcolarli qui vorrebbe dire avere due verità e scoprire quale è
 * sbagliata solo quando qualcuno le confronta.
 *
 * Nessun dato sulle persone: il carico per operatore sta nel cruscotto
 * dell'admin, non qui. Un assistente a cui si può chiedere «quante pratiche
 * ha in mano una persona» è uno strumento diverso, e non è quello che è stato
 * chiesto.
 */
class KpiPortafoglio extends BaseTool
{
    public function __construct(
        private readonly GrantDashboardService $dashboard,
        private readonly PlanVarianceService $variance,
    ) {}

    public function name(): string
    {
        return 'kpi_portafoglio';
    }

    public function description(): string
    {
        return 'Numeri d\'insieme sul portafoglio visibile: pratiche per stato, importi richiesti, '
            .'concessi ed erogati, quanto resta da incassare, avvisi per gravità, documenti da '
            .'verificare, fatture da confermare, opportunità da valutare, azioni in ritardo. '
            .'Usalo per «come stiamo andando?» e per aprire un riepilogo prima di scendere nei dettagli.';
    }

    public function parameters(): array
    {
        return [];
    }

    public function run(User $user, array $arguments): array
    {
        $importi = $this->dashboard->amounts($user);
        $perStato = $this->dashboard->applicationsByStatus($user);
        $avvisi = $this->dashboard->alertsBySeverity($user);
        $ritardi = $this->variance->lateActionsFor($user);
        $ore = $this->variance->hoursVarianceFor($user);

        return [
            'tool' => $this->name(),

            // Si dichiara su quanti clienti sono calcolati: un operatore
            // assegnato a tre aziende deve sapere che il totale è il suo, non
            // quello dello studio.
            'scope' => [
                'visible_clients' => $this->visibleClients($user)->count(),
                'is_full_portfolio' => $user->visibleClientIds() === null,
            ],

            'amounts' => $importi,
            'applications_by_status' => $perStato,
            'open_applications' => array_sum(array_map(
                fn (array $row): int => $row['is_open'] ? $row['total'] : 0,
                $perStato
            )),

            'alerts_by_severity' => $avvisi,
            'blocking_alerts' => array_sum(array_map(
                fn (array $row): int => $row['blocks_progress'] ? $row['total'] : 0,
                $avvisi
            )),

            'documents_to_verify' => $this->dashboard->documentsToVerify($user)['total'],
            'expenses_to_confirm' => $this->dashboard->expensesToConfirm($user)['total'],
            'opportunities_to_approve' => $this->dashboard->opportunitiesToApprove($user)['total'],

            'late_actions' => count($ritardi),
            'hours' => $ore['totals'],

            'link' => $this->link('grants.dashboard'),
        ];
    }
}
