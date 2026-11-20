<?php

namespace App\Services\Messaging\Sources;

use App\Services\Messaging\Contracts\InboundMail;
use App\Services\Messaging\Contracts\InboundMailSource;

/**
 * Nessuna sorgente collegata.
 *
 * Dichiara di non essere configurata e restituisce niente. Il comando che la
 * usa lo dice e **non va in errore**: un comando schedulato che fallisce ogni
 * notte per un'integrazione non ancora attiva insegna a ignorare gli errori di
 * quel comando — e il giorno in cui fallisce per un motivo vero nessuno
 * guarda.
 */
class NullInboundMailSource implements InboundMailSource
{
    public function isConfigured(): bool
    {
        return false;
    }

    /**
     * @return array<int, InboundMail>
     */
    public function fetch(int $limit = 50): array
    {
        return [];
    }

    public function acknowledge(InboundMail $mail): void
    {
        // Niente da segnare: non è arrivato niente.
    }
}
