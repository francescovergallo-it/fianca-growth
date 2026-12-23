<?php

namespace App\Http\Resources\ClientArea;

use App\Enums\GrantDeadlineType;
use App\Enums\OpportunityStatus;
use App\Models\GrantOpportunity;

/**
 * Un'opportunita' proposta al cliente.
 *
 * Esce il messaggio scritto da una persona, non il punteggio del matcher:
 * «compatibilita' 7,5» non significa niente per un imprenditore, e
 * mostrarlo trasformerebbe una valutazione professionale in un numero.
 *
 * @mixin GrantOpportunity
 */
class OpportunityResource extends ClientAreaResource
{
    /**
     * @return array<string, mixed>
     */
    protected function allowed(): array
    {
        /** @var GrantOpportunity $opportunity */
        $opportunity = $this->resource;

        return [
            'id' => $opportunity->id,
            'program_name' => $opportunity->program->name ?? null,
            'funding_entity' => $opportunity->program->funding_entity ?? null,
            'official_url' => $opportunity->program->official_url ?? null,
            // Una data su cui le fonti non concordano non si dà al cliente per certa.
            'window_closes_at' => $opportunity->program?->deadlineType() === GrantDeadlineType::Conflicting
                ? null
                : $opportunity->program?->window_closes_at?->toDateString(),

            // Il testo scritto dall'operatore: e' questo che il cliente legge.
            'message' => $opportunity->client_message,

            'status' => $opportunity->status->value,
            'awaiting_decision' => $opportunity->status === OpportunityStatus::InviataCliente,
            'decided_at' => $opportunity->client_decision_at?->toDateString(),
            'application_id' => $opportunity->grant_application_id,
        ];
    }
}
