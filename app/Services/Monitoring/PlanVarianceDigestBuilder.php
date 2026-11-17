<?php

namespace App\Services\Monitoring;

use App\Models\Client;
use App\Models\GrantApplication;
use App\Models\Project;
use App\Models\User;

/**
 * Il riepilogo settimanale «programmato contro fatto», per operatore.
 *
 * Costruisce il contenuto; a mandarlo è il comando schedulato. La
 * separazione serve ai test: il contenuto si verifica senza passare da una
 * mail, e la mail si verifica su un contenuto noto.
 *
 * Raggruppato **per azienda** e non per commessa. La domanda del lunedì
 * mattina non è «come va la commessa 14», è «di quali clienti devo
 * occuparmi»: un elenco piatto di commesse obbliga a ricostruire a mente a
 * quale azienda appartengono.
 *
 * Ogni query passa da `visibleTo($user)`: il riepilogo di un editor contiene
 * i suoi clienti, e i totali in cima sono i suoi, non quelli dello studio.
 */
class PlanVarianceDigestBuilder
{
    public function __construct(private readonly PlanVarianceService $variance) {}

    /**
     * Il riepilogo per un operatore.
     *
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $deadlineDays = (int) config('fianca.monitoring.weekly_digest_deadline_days', 30);

        $clients = Client::query()
            ->visibleTo($user)
            ->orderBy('company_name')
            ->get(['id', 'company_name']);

        $rows = [];

        $totali = [
            'clients' => 0,
            'projects' => 0,
            'late_actions' => 0,
            'planned_days' => 0.0,
            'consumed_days' => 0.0,
            'applications' => 0,
            'deadlines_soon' => 0,
        ];

        foreach ($clients as $client) {
            $riga = $this->forClient($user, $client, $deadlineDays);

            // Un'azienda senza commesse e senza pratiche non entra: in un
            // riepilogo di venti clienti, quindici righe vuote fanno
            // scorrere oltre quelle che contano.
            if ($riga === null) {
                continue;
            }

            $rows[] = $riga;

            $totali['clients']++;
            $totali['projects'] += count($riga['projects']);
            $totali['late_actions'] += $riga['late_actions'];
            $totali['planned_days'] += $riga['planned_days'];
            $totali['consumed_days'] += $riga['consumed_days'];
            $totali['applications'] += count($riga['applications']);
            $totali['deadlines_soon'] += $riga['deadlines_soon'];
        }

        $totali['planned_days'] = round($totali['planned_days'], 2);
        $totali['consumed_days'] = round($totali['consumed_days'], 2);
        $totali['days_variance'] = round(
            $totali['consumed_days'] - $totali['planned_days'],
            2
        );

        return [
            'deadline_days' => $deadlineDays,
            'hours_per_day' => $this->variance->hoursPerDay(),
            'totals' => $totali,
            'clients' => $rows,

            /*
             * Vero quando non c'è niente che richieda attenzione.
             *
             * La mail si manda comunque: un riepilogo settimanale che dice
             * «nessun ritardo, tre pratiche in corso» è informazione, non
             * rumore. È il contrario del digest giornaliero, che si manda
             * solo quando c'è qualcosa — là una mail quotidiana «tutto a
             * posto» insegna a ignorare il mittente, qui la conferma
             * settimanale è metà del valore.
             */
            'all_clear' => $totali['late_actions'] === 0
                && $totali['deadlines_soon'] === 0,
        ];
    }

    /**
     * La riga di un'azienda, o null se non c'è niente da dire.
     *
     * @return array<string, mixed>|null
     */
    private function forClient(User $user, Client $client, int $deadlineDays): ?array
    {
        $projects = Project::query()
            ->visibleTo($user)
            ->where('client_id', $client->id)
            ->orderBy('name')
            ->get();

        $applications = GrantApplication::query()
            ->visibleTo($user)
            ->where('client_id', $client->id)
            ->open()
            ->with(['program:id,name'])
            ->get();

        if ($projects->isEmpty() && $applications->isEmpty()) {
            return null;
        }

        $righeCommesse = [];
        $ritardi = 0;
        $previste = 0.0;
        $consuntivate = 0.0;

        foreach ($projects as $project) {
            $azioni = $this->variance->actions($project);

            $ritardi += $azioni['late'];
            $previste += $azioni['planned_days'];
            $consuntivate += $azioni['consumed_days'];

            $righeCommesse[] = [
                'id' => $project->id,
                'name' => $project->name,
                'current_phase' => $project->current_phase,
                'planned' => $azioni['planned'],
                'completed' => $azioni['completed'],
                'late' => $azioni['late'],
                'completion_percent' => $azioni['completion_percent'],
                'planned_days' => $azioni['planned_days'],
                'consumed_days' => $azioni['consumed_days'],
                'days_variance' => $azioni['days_variance'],
                // Le prime tre azioni in ritardo: l'elenco intero sta in
                // piattaforma, qui serve capire di cosa si tratta.
                'late_titles' => array_slice(
                    array_column($azioni['late_rows'], 'title'),
                    0,
                    3
                ),
            ];
        }

        $righePratiche = [];
        $scadenzeVicine = 0;

        foreach ($applications as $application) {
            $scostamento = $this->variance->forApplication($application);

            $prossime = array_values(array_filter(
                $scostamento['deadlines'],
                fn (array $deadline): bool => $deadline['days'] <= $deadlineDays
            ));

            $scadenzeVicine += count($prossime);

            $righePratiche[] = [
                'id' => $application->id,
                'code' => $application->code,
                'program_name' => $application->program->name ?? null,
                'status_label' => $application->status->label(),
                'spent_percent' => $scostamento['spend']['spent_percent'],
                'deadlines' => $prossime,
                'unmet_rules' => count($scostamento['unmet_rules']),
            ];
        }

        return [
            'client_id' => $client->id,
            'company_name' => $client->company_name,
            'projects' => $righeCommesse,
            'applications' => $righePratiche,
            'late_actions' => $ritardi,
            'planned_days' => round($previste, 2),
            'consumed_days' => round($consuntivate, 2),
            'days_variance' => round($consuntivate - $previste, 2),
            'deadlines_soon' => $scadenzeVicine,
            // Le aziende con qualcosa che non va vanno in cima nella mail.
            'needs_attention' => $ritardi > 0 || $scadenzeVicine > 0,
        ];
    }
}
