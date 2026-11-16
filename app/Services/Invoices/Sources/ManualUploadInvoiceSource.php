<?php

namespace App\Services\Invoices\Sources;

use App\Models\GrantApplication;
use App\Services\Invoices\Contracts\InvoiceDescriptor;
use App\Services\Invoices\Contracts\InvoiceSourceConnector;

/**
 * Sorgente predefinita: l'upload manuale.
 *
 * Non elenca nulla e non recupera nulla, perche' i file li porta l'operatore o
 * il cliente. Esiste perche' il container abbia sempre un'implementazione da
 * restituire, e perche' l'interfaccia resti verificabile anche senza un
 * connettore esterno configurato.
 *
 * Non e' un placeholder vuoto per pigrizia: dichiarare `isAvailable() === true`
 * e un elenco vuoto e' la descrizione corretta di questa sorgente, e
 * l'interfaccia sa che non deve offrire un pulsante «importa dalla sorgente».
 */
class ManualUploadInvoiceSource implements InvoiceSourceConnector
{
    public function label(): string
    {
        return 'Caricamento manuale';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    /**
     * @return array<int, InvoiceDescriptor>
     */
    public function listAvailable(GrantApplication $application): array
    {
        // Nessun elenco da offrire: i file arrivano dall'esterno.
        return [];
    }

    public function fetch(GrantApplication $application, string $externalId): ?string
    {
        return null;
    }
}
