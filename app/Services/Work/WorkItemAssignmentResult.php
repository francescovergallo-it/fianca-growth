<?php

namespace App\Services\Work;

use App\Models\WorkItem;

/**
 * Esito di un'assegnazione: l'attività aggiornata e se chi l'ha ricevuta ha
 * ottenuto ADESSO l'accesso al cliente.
 *
 * Serve a chi assegna per dire la verità: «ora vede questo cliente» va detto
 * solo quando l'accesso è stato creato davvero, non quando c'era già.
 */
readonly class WorkItemAssignmentResult
{
    public function __construct(
        public WorkItem $item,
        public bool $accessGranted,
    ) {}
}
