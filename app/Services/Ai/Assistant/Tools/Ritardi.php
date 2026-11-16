<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\User;
use App\Services\Monitoring\PlanVarianceService;

/**
 * Cosa è in ritardo.
 *
 * La domanda più frequente, ed è la ragione per cui `lateActionsFor()` esiste
 * come query unica invece di passare per `forProject()` su ogni commessa:
 * quello costerebbe una query per azione, e un assistente lento non si usa.
 *
 * In ritardo significa: scadenza passata e azione non chiusa. Un'azione
 * **annullata non è in ritardo** — è stata esclusa dal piano — e una senza
 * scadenza non è né in ritardo né in orario.
 */
class Ritardi extends BaseTool
{
    public function __construct(private readonly PlanVarianceService $variance) {}

    public function name(): string
    {
        return 'ritardi';
    }

    public function description(): string
    {
        return 'Elenco delle azioni in ritardo: scadenza passata e azione non ancora chiusa, '
            .'con giorni di ritardo, responsabile e priorità. '
            .'Senza parametri copre tutte le commesse visibili; con project_id o client_id si restringe. '
            .'Usalo per domande come «cosa è in ritardo?» o «quali azioni sono scadute su X?».';
    }

    public function parameters(): array
    {
        return [
            'project_id' => [
                'type' => 'integer',
                'description' => 'Id della commessa, per restringere a una sola.',
            ],
            'client_id' => [
                'type' => 'integer',
                'description' => 'Id dell\'azienda, per restringere alle sue commesse.',
            ],
            'priorita' => [
                'type' => 'string',
                'description' => 'Solo le azioni di questa priorità.',
                'enum' => ['low', 'medium', 'high', 'critical'],
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $projectId = null;

        if (filled($arguments['project_id'] ?? null)) {
            $projectId = $this->requireProject($user, $arguments['project_id'])->id;
        }

        $rows = $this->variance->lateActionsFor($user, $projectId);

        // Il filtro per azienda si applica sul risultato: la query di
        // `lateActionsFor` è già filtrata sulla visibilità, e aggiungere un
        // parametro in più al service per un caso d'uso dell'assistente
        // avrebbe allargato la sua interfaccia senza bisogno.
        if (filled($arguments['client_id'] ?? null)) {
            $client = $this->requireClient($user, $arguments['client_id']);

            $commesse = $this->visibleProjects($user)
                ->where('client_id', $client->id)
                ->pluck('id')
                ->all();

            $rows = array_values(array_filter(
                $rows,
                fn (array $row): bool => in_array($row['project_id'], $commesse, true)
            ));
        }

        $priorita = $this->text($arguments, 'priorita', 20);

        if (in_array($priorita, ['low', 'medium', 'high', 'critical'], true)) {
            $rows = array_values(array_filter(
                $rows,
                fn (array $row): bool => $row['priority'] === $priorita
            ));
        }

        $totale = count($rows);

        $rows = array_slice($rows, 0, self::MAX_ROWS);

        foreach ($rows as $index => $row) {
            $rows[$index]['link'] = $this->link('projects.actions-board', $row['project_id']);
        }

        return [
            'tool' => $this->name(),
            'total' => $totale,
            'truncated' => $totale > count($rows),
            // Il ritardo più vecchio è il dato che fa capire la gravità:
            // dieci azioni in ritardo di due giorni sono una cosa, una in
            // ritardo di otto mesi è un'altra.
            'oldest_days_late' => $rows === [] ? null : max(array_column($rows, 'days_late')),
            'actions' => $rows,
        ];
    }
}
