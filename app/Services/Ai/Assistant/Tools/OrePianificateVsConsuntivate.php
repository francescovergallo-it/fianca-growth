<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\User;
use App\Services\Monitoring\PlanVarianceService;

/**
 * Ore e giornate: previste contro consuntivate.
 *
 * La risposta include sempre `hours_per_day`, perché il confronto fra ore e
 * giornate dipende da quel parametro: una risposta che dice «12 giornate»
 * senza dire quante ore valgono non è verificabile.
 */
class OrePianificateVsConsuntivate extends BaseTool
{
    public function __construct(private readonly PlanVarianceService $variance) {}

    public function name(): string
    {
        return 'ore_pianificate_vs_consuntivate';
    }

    public function description(): string
    {
        return 'Ore e giornate previste contro consuntivate, per commessa. '
            .'Senza parametri copre tutte le commesse visibili. '
            .'Il periodo filtra le ore registrate, non le previsioni. '
            .'Usalo per «quante giornate abbiamo pianificato e quante consumate su X?».';
    }

    public function parameters(): array
    {
        return [
            'project_id' => [
                'type' => 'integer',
                'description' => 'Id della commessa.',
            ],
            'da' => [
                'type' => 'string',
                'description' => 'Data iniziale (AAAA-MM-GG).',
            ],
            'a' => [
                'type' => 'string',
                'description' => 'Data finale (AAAA-MM-GG).',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $projectId = null;

        if (filled($arguments['project_id'] ?? null)) {
            $projectId = $this->requireProject($user, $arguments['project_id'])->id;
        }

        $result = $this->variance->hoursVarianceFor(
            $user,
            $projectId,
            $this->date($arguments, 'da'),
            $this->date($arguments, 'a')
        );

        foreach ($result['rows'] as $index => $row) {
            $result['rows'][$index]['link'] = $this->link('projects.show', $row['project_id']);
        }

        return ['tool' => $this->name(), ...$result];
    }
}
