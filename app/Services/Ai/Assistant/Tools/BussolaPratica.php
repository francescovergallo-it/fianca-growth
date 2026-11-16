<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\User;
use App\Services\Grants\CompassService;

/**
 * La bussola di una pratica: piano, spese, regole del bando.
 *
 * Qui l'assistente riceve la bussola **interna**, non quella semplificata
 * dell'Area Cliente: confermato e in verifica restano distinti, perché a un
 * operatore quella distinzione serve — è la differenza fra lavoro fatto e
 * lavoro da fare.
 *
 * Le regole del bando che escono da qui sono **dati del catalogo**, non
 * regole scritte nel codice: l'assistente le riporta, non le interpreta.
 * Una percentuale minima non rispettata la dichiara il bando, non il modello.
 */
class BussolaPratica extends BaseTool
{
    public function __construct(private readonly CompassService $compass) {}

    public function name(): string
    {
        return 'bussola_pratica';
    }

    public function description(): string
    {
        return 'Bussola di una pratica: per ogni capitolo di spesa quanto era previsto, '
            .'quanto è confermato, quanto è in verifica e quanto manca; più le regole del bando '
            .'rispettate e non rispettate e le fatture senza pagamento. '
            .'Usalo per «su quali clienti la quota marketing è sotto soglia» (dopo stato_pratiche) '
            .'e per spiegare perché una pratica non può chiudere.';
    }

    public function parameters(): array
    {
        return [
            'grant_application_id' => [
                'type' => 'integer',
                'description' => 'Id della pratica.',
                'required' => true,
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $application = $this->requireApplication($user, $arguments['grant_application_id'] ?? 0);

        $compass = $this->compass->forApplication($application);

        return [
            'tool' => $this->name(),
            'application' => [
                'application_id' => $application->id,
                'code' => $application->code,
                'client_id' => $application->client_id,
                'client_name' => $application->client->company_name ?? null,
                'program_name' => $application->program->name ?? null,
                'status_label' => $application->status->label(),
            ],
            'has_plan' => (bool) ($compass['has_plan'] ?? false),
            'totals' => $compass['totals'] ?? [],
            'categories' => $compass['categories'] ?? [],
            'rules' => $compass['rules'] ?? [],
            'payments' => $compass['payments'] ?? [],
            'link' => $this->link('grant-applications.show', $application->id),
            'expenses_link' => $this->link('grant-applications.expenses.index', $application->id),
        ];
    }
}
