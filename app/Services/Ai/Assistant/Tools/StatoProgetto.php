<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\User;
use App\Services\Monitoring\PlanVarianceService;

/**
 * Stato di una commessa: fasi, azioni, interventi, scostamenti.
 *
 * I numeri arrivano da `PlanVarianceService`, già calcolati. L'assistente li
 * **spiega**: non li ottiene e non li ricalcola, perché un modello che fa i
 * conti sbaglia in modo plausibile.
 */
class StatoProgetto extends BaseTool
{
    public function __construct(private readonly PlanVarianceService $variance) {}

    public function name(): string
    {
        return 'stato_progetto';
    }

    public function description(): string
    {
        return 'Stato completo di una commessa: fase corrente, azioni pianificate/completate/in ritardo, '
            .'giornate previste contro consuntivate, fasi del Metodo 4A, interventi aperti per priorità. '
            .'Richiede l\'id della commessa: se l\'utente nomina un\'azienda, usa prima cerca_clienti '
            .'e poi stato_pratiche o questo strumento sulle sue commesse.';
    }

    public function parameters(): array
    {
        return [
            'project_id' => [
                'type' => 'integer',
                'description' => 'Id della commessa.',
                'required' => true,
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $project = $this->requireProject($user, $arguments['project_id'] ?? 0);

        $result = $this->variance->forProject($project);

        return [
            'tool' => $this->name(),
            ...$result,
            'link' => $this->link('projects.show', $project->id),
            'actions_link' => $this->link('projects.actions-board', $project->id),
        ];
    }
}
