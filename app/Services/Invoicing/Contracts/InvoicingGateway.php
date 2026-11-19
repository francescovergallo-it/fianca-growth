<?php

namespace App\Services\Invoicing\Contracts;

use App\Models\BillableItem;

/**
 * La via verso chi emette la fattura.
 *
 * La piattaforma **non emette fatture**: le emette FIANCA Hub, che ha gia' il
 * suo sistema fino all'emissione. Qui si decide soltanto *cosa* va fatturato e
 * con quali condizioni - il mandato, gli scaglioni, l'importo congelato - e si
 * consegna.
 *
 * Un contratto e non una chiamata diretta, per la stessa ragione per cui
 * `FileScanner` e `InvoiceSourceConnector` sono contratti: finche' l'hub non
 * e' collegato la piattaforma deve funzionare lo stesso, e il giorno in cui si
 * collega non deve cambiare niente nel resto del codice.
 */
interface InvoicingGateway
{
    /**
     * Consegna una voce da fatturare.
     *
     * Non deve sollevare per un hub non configurato: una voce non consegnata
     * resta «da fatturare», che e' un'informazione corretta. Sollevare
     * bloccherebbe la firma di un mandato per un'integrazione assente.
     */
    public function send(BillableItem $item): InvoiceHandoff;

    /**
     * L'integrazione e' configurata e utilizzabile.
     */
    public function isConfigured(): bool;
}
