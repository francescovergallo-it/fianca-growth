<?php

namespace App\Http\Resources\ClientArea;

use App\Models\Alert;

/**
 * Un avviso destinato al cliente.
 *
 * Esce SOLO `client_message`. `staff_message` non compare in nessuna forma:
 * «pratica ferma da 50 giorni» produce ansia senza dare nulla da fare, e il
 * motivo spesso e' l'ente, non lo studio.
 *
 * @mixin Alert
 */
class AlertResource extends ClientAreaResource
{
    /**
     * @return array<string, mixed>
     */
    protected function allowed(): array
    {
        /** @var Alert $alert */
        $alert = $this->resource;

        return [
            'id' => $alert->id,
            'message' => $alert->client_message,
            'due_date' => $alert->due_date?->toDateString(),
            'is_overdue' => $alert->isOverdue(),
            // La gravita' arriva come urgenza, non come gergo interno.
            'is_urgent' => $alert->severity->blocksProgress(),
            'application_id' => $alert->grant_application_id,
        ];
    }
}
