<?php

namespace App\Services\Ai\Assistant\ClientTools;

use App\Http\Resources\ClientArea\AlertResource;
use App\Models\Alert;
use App\Models\User;

/**
 * Le scadenze dell'azienda, e cosa c'è da fare entro quando.
 *
 * Gli avvisi passano da `AlertResource`, che espone `client_message` e non
 * `staff_message`: «pratica ferma da 50 giorni» produce ansia senza dare
 * niente da fare, e il motivo spesso è l'ente e non lo studio. La gravità
 * interna esce come «urgente», non col nome tecnico.
 *
 * Alle scadenze degli avvisi si aggiungono quelle delle pratiche — fine
 * investimenti, SAL, rendiconto — perché sono le date su cui il cliente
 * organizza gli acquisti, e stanno sulla pratica e non su un avviso.
 *
 * Gli avvisi arrivano da `Alert::visibleTo($user)`, che per un utente cliente
 * filtra sulla sua azienda: la rete di `BaseTool` non ha `client_id` da
 * controllare su quel ramo, ed è giusto così — il filtro è nella query, non
 * in un campo aggiunto per dare al controllo qualcosa da guardare.
 */
class LeMieScadenze extends BaseClientTool
{
    public function name(): string
    {
        return 'le_mie_scadenze';
    }

    public function description(): string
    {
        return 'Le scadenze della tua azienda: cosa c\'è da fare, entro quando, e cosa è '
            .'già in ritardo. Comprende le date delle pratiche (fine lavori, rendiconto) '
            .'e le richieste aperte dello studio. '
            .'Usalo per «cosa scade», «sono in ritardo su qualcosa», «entro quando devo '
            .'finire gli acquisti».';
    }

    public function parameters(): array
    {
        return [
            'entro_giorni' => [
                'type' => 'integer',
                'description' => 'Solo le scadenze entro N giorni. Senza, tutte.',
            ],
        ];
    }

    public function run(User $user, array $arguments): array
    {
        $entro = $this->positiveInt($arguments, 'entro_giorni');
        $limite = $entro > 0 ? now()->addDays($entro) : null;

        $avvisi = Alert::query()
            ->visibleTo($user)
            ->with('application:id,code')
            ->when(
                $limite !== null,
                fn ($q) => $q->where(
                    fn ($inner) => $inner->whereNull('due_date')->orWhere('due_date', '<=', $limite)
                )
            )
            ->orderByDesc('severity')
            ->orderBy('due_date')
            ->limit(self::MAX_ROWS)
            ->get();

        $dellePratiche = [];

        $campi = [
            'investment_end_date' => 'Fine degli investimenti',
            'interim_report_due_date' => 'Rendiconto intermedio',
            'final_reporting_due_date' => 'Rendiconto finale',
        ];

        foreach ($this->ownApplications($user)->open()->get() as $pratica) {
            foreach ($campi as $campo => $etichetta) {
                $data = $pratica->{$campo};

                if ($data === null) {
                    continue;
                }

                if ($limite !== null && $data->gt($limite)) {
                    continue;
                }

                $dellePratiche[] = [
                    'client_id' => $pratica->client_id,
                    'application_code' => $pratica->code,
                    'what' => $etichetta,
                    'due_date' => $data->toDateString(),
                    'is_overdue' => $data->isPast(),
                    'link' => $this->clientLink('client-area.applications.show', $pratica->id),
                ];
            }
        }

        usort(
            $dellePratiche,
            fn (array $a, array $b): int => $a['due_date'] <=> $b['due_date']
        );

        $totale = $avvisi->count() + count($dellePratiche);

        return [
            'tool' => $this->name(),
            'filters' => ['entro_giorni' => $entro ?: null],
            'total' => $totale,

            /*
             * Due elenchi separati e non uno fuso.
             *
             * Una richiesta dello studio («mandaci la visura») e una data del
             * bando («finire gli investimenti») chiedono due cose diverse:
             * mescolarle in un'unica lista ordinata per data farebbe sembrare
             * tutto ugualmente nelle mani del cliente.
             */
            'richieste_dello_studio' => AlertResource::collection($avvisi)->resolve(),
            'date_delle_pratiche' => $dellePratiche,

            'nota' => $totale === 0
                ? 'Non risultano scadenze aperte.'
                : null,
        ];
    }
}
