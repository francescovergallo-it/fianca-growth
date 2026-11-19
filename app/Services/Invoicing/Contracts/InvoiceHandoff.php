<?php

namespace App\Services\Invoicing\Contracts;

/**
 * L'esito della consegna di una voce da fatturare.
 *
 * Tre esiti e non due: *consegnata*, *non consegnata con un motivo*, e
 * *integrazione assente*. Il terzo non e' un errore - e' lo stato normale
 * finche' l'hub non e' collegato - e confonderlo con un fallimento
 * riempirebbe i log di allarmi su una cosa che va come deve.
 */
class InvoiceHandoff
{
    private function __construct(
        public readonly bool $delivered,
        public readonly ?string $reference,
        public readonly string $message,
        public readonly bool $integrationMissing = false,
    ) {}

    public static function delivered(string $reference, string $message = 'Consegnata a FIANCA Hub.'): self
    {
        return new self(true, $reference, $message);
    }

    public static function failed(string $message): self
    {
        return new self(false, null, $message);
    }

    /**
     * Nessun hub collegato: la voce resta da fatturare a mano.
     */
    public static function notConfigured(): self
    {
        return new self(
            false,
            null,
            'Fatturazione non collegata: la voce resta nell\'elenco di cio\' che va fatturato.',
            true
        );
    }
}
