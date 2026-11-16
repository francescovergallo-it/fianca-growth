<?php

namespace App\Http\Resources\ClientArea;

use App\Models\GrantApplication;

/**
 * Una pratica, come la vede il cliente nell'elenco.
 *
 * Gli importi dell'agevolazione ci sono: sono i suoi soldi, e nasconderli
 * renderebbe la pagina inutile. Non ci sono invece l'importo dell'intervento
 * dello studio, le note interne e lo stato dell'analisi AI.
 *
 * @mixin GrantApplication
 */
class ApplicationSummaryResource extends ClientAreaResource
{
    /**
     * @return array<string, mixed>
     */
    protected function allowed(): array
    {
        /** @var GrantApplication $application */
        $application = $this->resource;

        return [
            'id' => $application->id,
            'code' => $application->code,
            'program_name' => $application->program->name ?? null,
            'funding_entity' => $application->program->funding_entity ?? null,

            // Lo stato in linguaggio semplice: «in_istruttoria» non dice
            // niente a un imprenditore.
            'status_label' => $application->status->clientLabel(),
            'status_description' => $application->status->clientDescription(),
            'is_open' => $application->status->isOpen(),

            'submitted_at' => $application->submitted_at?->toDateString(),
            'granted_at' => $application->granted_at?->toDateString(),
            'investment_end_date' => $application->investment_end_date?->toDateString(),
            'final_reporting_due_date' => $application->final_reporting_due_date?->toDateString(),

            // I soldi del cliente: previsto, concesso, incassato.
            'planned_investment_amount' => $application->planned_investment_amount,
            'granted_aid_amount' => $application->granted_aid_amount,
            'disbursed_aid_amount' => $application->disbursed_aid_amount,
        ];
    }
}
