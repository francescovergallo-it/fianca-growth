<?php

namespace App\Services\Ai\Assistant\Tools;

use App\Models\User;
use App\Services\Grants\GrantDashboardService;

/**
 * Scadenze in una finestra di date.
 *
 * Riusa il calcolo del cruscotto: le scadenze che l'assistente racconta e
 * quelle che l'operatore vede in pagina devono essere le stesse, altrimenti
 * una delle due fonti è sbagliata e non si sa quale.
 *
 * Le scadenze **passate** ci sono, con giorni negativi: sono quelle su cui si
 * agisce, e nasconderle renderebbe lo strumento inutile proprio nel caso che
 * conta.
 */
class Scadenze extends BaseTool
{
    public function __construct(private readonly GrantDashboardService $dashboard) {}

    public function name(): string
    {
        return 'scadenze';
    }

    public function description(): string
    {
        return 'Scadenze in arrivo e già passate: fine investimenti, SAL, rendiconto finale, '
            .'chiusura sportelli dei bandi, documenti in archivio che scadono. '
            .'Il parametro giorni indica quanti giorni avanti guardare (default 30); '
            .'le scadenze passate negli ultimi 30 giorni compaiono sempre, con giorni negativi.';
    }

    public function parameters(): array
    {
        return [
            'giorni' => [
                'type' => 'integer',
                'description' => 'Quanti giorni avanti guardare. Default 30, massimo 365.',
            ],
            'client_id' => [
                'type' => 'integer',
                'description' => 'Id dell\'azienda, per restringere alle sue scadenze.',
            ],
            'solo_passate' => [
                'type' => 'boolean',
                'description' => 'Se vero, solo le scadenze già passate.',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $giorni = $this->positiveInt($arguments, 'giorni', 30);

        $rows = $this->dashboard->deadlines($user, $giorni);

        if (filled($arguments['client_id'] ?? null)) {
            $client = $this->requireClient($user, $arguments['client_id']);

            // Il filtro è sul nome azienda perché è il campo che il
            // cruscotto espone per tutte le fonti: le scadenze di bando non
            // hanno un client_id, e cercarlo le farebbe sparire tutte.
            $rows = array_values(array_filter(
                $rows,
                fn (array $row): bool => $row['subject'] === $client->company_name
            ));
        }

        if (filter_var($arguments['solo_passate'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $rows = array_values(array_filter($rows, fn (array $row): bool => $row['days'] < 0));
        }

        $totale = count($rows);
        $rows = array_slice($rows, 0, self::MAX_ROWS);

        foreach ($rows as $index => $row) {
            $rows[$index]['link'] = $row['parameter'] === null
                ? $this->link($row['route'])
                : $this->link($row['route'], $row['parameter']);

            // Nome di rotta e parametro non servono al modello: lo
            // confonderebbero senza aggiungere niente alla risposta.
            unset($rows[$index]['route'], $rows[$index]['parameter']);
        }

        return [
            'tool' => $this->name(),
            'window_days' => $giorni,
            'total' => $totale,
            'truncated' => $totale > count($rows),
            'overdue_count' => count(array_filter($rows, fn (array $r): bool => $r['days'] < 0)),
            'deadlines' => $rows,
        ];
    }
}
