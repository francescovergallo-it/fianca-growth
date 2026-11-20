<?php

namespace App\Services\Messaging\Contracts;

/**
 * Un'email in arrivo, nella forma minima che serve per diventare un messaggio.
 *
 * Volutamente povero: nessun allegato, nessun HTML, nessuna intestazione. Gli
 * allegati di un cliente hanno già una strada — l'archivio documenti, con il
 * controllo del tipo reale e l'hash — e farli entrare da qui vorrebbe dire
 * avere documenti in due posti, di cui uno senza controlli.
 */
class InboundMail
{
    public function __construct(
        /** Identificativo presso la sorgente: serve a non importare due volte. */
        public readonly string $externalId,

        public readonly string $fromAddress,

        public readonly string $subject,

        /** Solo testo. L'HTML va ridotto a testo dalla sorgente. */
        public readonly string $body,

        /**
         * Il riferimento al filo, se l'email risponde a una nostra.
         *
         * Si ricava da un marcatore che la piattaforma mette nelle email che
         * manda. Senza, una risposta aprirebbe un filo nuovo ogni volta e la
         * conversazione si spezzerebbe in dieci pezzi.
         */
        public readonly ?int $threadId = null,
    ) {}
}
