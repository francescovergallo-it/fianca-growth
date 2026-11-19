<?php

namespace App\Services\Invoicing\Gateways;

use App\Models\BillableItem;
use App\Services\Invoicing\Contracts\InvoiceHandoff;
use App\Services\Invoicing\Contracts\InvoicingGateway;

/**
 * Nessuna consegna: la voce resta nell'elenco da fatturare.
 *
 * E' l'implementazione predefinita, e non e' un segnaposto inerte: dichiara
 * che la fatturazione **non** e' collegata, cosi' l'interfaccia puo' dirlo
 * invece di far credere che le fatture partano da sole.
 *
 * Il giorno in cui l'hub espone la sua interfaccia, si scrive un'altra
 * implementazione e si cambia una riga in AppServiceProvider.
 */
class NullInvoicingGateway implements InvoicingGateway
{
    public function send(BillableItem $item): InvoiceHandoff
    {
        return InvoiceHandoff::notConfigured();
    }

    public function isConfigured(): bool
    {
        return false;
    }
}
