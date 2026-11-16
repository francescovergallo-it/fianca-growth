<?php

namespace App\Services\Invoices\Contracts;

/**
 * Descrittore leggero di una fattura disponibile su una sorgente.
 *
 * Esiste per non scaricare tutti i file solo per mostrare un elenco: su un
 * ciclo passivo di un anno sarebbero centinaia di documenti.
 */
final class InvoiceDescriptor
{
    public function __construct(
        /** Identificativo con cui richiedere il contenuto alla sorgente. */
        public readonly string $externalId,
        public readonly ?string $supplierName = null,
        public readonly ?string $supplierVatNumber = null,
        public readonly ?string $invoiceNumber = null,
        public readonly ?string $invoiceDate = null,
        public readonly ?float $totalAmount = null,
        public readonly ?string $filename = null,
    ) {}

    /**
     * Etichetta per l'elenco.
     */
    public function label(): string
    {
        $parts = array_filter([
            $this->invoiceNumber === null ? null : 'fatt. '.$this->invoiceNumber,
            $this->supplierName,
            $this->invoiceDate,
        ]);

        return $parts === [] ? $this->externalId : implode(' · ', $parts);
    }
}
