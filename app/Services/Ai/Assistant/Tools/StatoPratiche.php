<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Enums\GrantApplicationStatus;
use App\Models\User;
use App\Services\Monitoring\PlanVarianceService;

/**
 * Stato delle pratiche di finanza agevolata.
 *
 * Il filtro `scadenza_entro_giorni` guarda **tutte e tre** le date di
 * scadenza della pratica, non solo il rendiconto finale: una pratica con il
 * SAL fra dieci giorni e il rendiconto fra un anno deve comparire, e
 * filtrare sul solo rendiconto la nasconderebbe.
 *
 * `spesa_sotto_percento` risponde alla domanda che il committente ha portato
 * come esempio: «quali pratiche hanno la rendicontazione entro 60 giorni e la
 * spesa sotto il 70%». È il caso in cui si perde un contributo, e il calcolo
 * passa dalla bussola, non da una somma fatta qui.
 */
class StatoPratiche extends BaseTool
{
    public function __construct(private readonly PlanVarianceService $variance) {}

    public function name(): string
    {
        return 'stato_pratiche';
    }

    public function description(): string
    {
        return 'Elenco delle pratiche di finanza agevolata con stato, importi, scadenze e '
            .'quota di spesa rendicontabile raggiunta. '
            .'Filtri: azienda, stato, scadenza entro N giorni, spesa sotto una percentuale del piano. '
            .'Usalo per «quali pratiche hanno la rendicontazione entro 60 giorni e la spesa sotto il 70%».';
    }

    public function parameters(): array
    {
        return [
            'client_id' => [
                'type' => 'integer',
                'description' => 'Id dell\'azienda.',
            ],
            'stato' => [
                'type' => 'string',
                'description' => 'Stato della pratica.',
                'enum' => array_keys(GrantApplicationStatus::options()),
            ],
            'solo_aperte' => [
                'type' => 'boolean',
                'description' => 'Se vero, solo le pratiche aperte.',
            ],
            'scadenza_entro_giorni' => [
                'type' => 'integer',
                'description' => 'Solo le pratiche con una scadenza (investimenti, SAL o rendiconto) entro N giorni.',
            ],
            'spesa_sotto_percento' => [
                'type' => 'integer',
                'description' => 'Solo le pratiche la cui spesa rendicontabile è sotto questa percentuale del piano.',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        /*
         * Lo stato si normalizza QUI, una volta.
         *
         * Un valore non riconosciuto diventa stringa vuota, non resta il
         * testo ricevuto: il blocco `filters` della risposta e' quello che
         * l'assistente mostra come «dati usati», e rimandare un filtro mai
         * applicato farebbe credere a chi legge che la lista sia filtrata
         * quando non lo e'.
         */
        $stato = $this->text($arguments, 'stato', 40);
        $stato = GrantApplicationStatus::tryFrom($stato) !== null ? $stato : '';

        $entroGiorni = $this->positiveInt($arguments, 'scadenza_entro_giorni');
        $sottoPercento = $this->positiveInt($arguments, 'spesa_sotto_percento', 0, 100);
        $soloAperte = filter_var($arguments['solo_aperte'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $query = $this->visibleApplications($user)
            ->with(['client:id,company_name', 'program:id,name,funding_entity'])
            ->when(
                filled($arguments['client_id'] ?? null),
                fn ($q) => $q->where(
                    'client_id',
                    $this->requireClient($user, $arguments['client_id'])->id
                )
            )
            ->when($stato !== '', fn ($q) => $q->where('status', $stato))
            ->when($soloAperte, fn ($q) => $q->open())
            ->when($entroGiorni > 0, function ($q) use ($entroGiorni): void {
                $limite = now()->addDays($entroGiorni)->toDateString();

                $q->where(function ($inner) use ($limite): void {
                    foreach (['investment_end_date', 'interim_report_due_date', 'final_reporting_due_date'] as $campo) {
                        $inner->orWhere(
                            fn ($c) => $c->whereNotNull($campo)->where($campo, '<=', $limite)
                        );
                    }
                });
            })
            ->orderBy('final_reporting_due_date');

        $applications = $query->limit(self::MAX_ROWS)->get();

        $rows = [];

        foreach ($applications as $application) {
            $scostamento = $this->variance->forApplication($application);

            $percentualeSpesa = $scostamento['spend']['spent_percent'];

            /*
             * Il filtro sulla percentuale si applica QUI e non in SQL.
             *
             * La quota di spesa arriva dalla bussola, che somma spese
             * ammissibili con regole del bando: non è una colonna, e
             * riprodurla in SQL vorrebbe dire avere due versioni dello stesso
             * calcolo che col tempo dicono numeri diversi.
             */
            if ($sottoPercento > 0) {
                if ($percentualeSpesa === null || $percentualeSpesa >= $sottoPercento) {
                    continue;
                }
            }

            $rows[] = [
                'application_id' => $application->id,
                'code' => $application->code,
                'client_id' => $application->client_id,
                'client_name' => $application->client->company_name ?? null,
                'program_name' => $application->program->name ?? null,
                'funding_entity' => $application->program->funding_entity ?? null,
                'status' => $application->status->value,
                'status_label' => $application->status->label(),
                'days_in_status' => $application->daysInCurrentStatus(),
                'planned_investment_amount' => $application->planned_investment_amount,
                'requested_aid_amount' => $application->requested_aid_amount,
                'granted_aid_amount' => $application->granted_aid_amount,
                'disbursed_aid_amount' => $application->disbursed_aid_amount,
                'deadlines' => $scostamento['deadlines'],
                'spend' => $scostamento['spend'],
                'unmet_rules' => $scostamento['unmet_rules'],
                'link' => $this->link('grant-applications.show', $application->id),
            ];
        }

        return [
            'tool' => $this->name(),
            'filters' => [
                'stato' => $stato ?: null,
                'solo_aperte' => $soloAperte,
                'scadenza_entro_giorni' => $entroGiorni ?: null,
                'spesa_sotto_percento' => $sottoPercento ?: null,
            ],
            'total' => count($rows),
            'truncated' => $applications->count() >= self::MAX_ROWS,
            'applications' => $rows,
        ];
    }
}
