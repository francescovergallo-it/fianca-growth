<?php

namespace App\Services\Messaging\Contracts;

/**
 * Da dove arrivano le email dei clienti.
 *
 * **Non è implementato**, e il perché è una decisione del committente ancora
 * aperta: una casella IMAP dedicata che la piattaforma legge, oppure un
 * indirizzo della piattaforma a cui si inoltra. Sono due architetture diverse
 * — la prima legge e marca come lette, la seconda riceve webhook — e
 * costruire quella sbagliata sarebbe stato lavoro buttato.
 *
 * Quello che **è** deciso, e sta già scritto nel resto del codice:
 *
 * - un'email in arrivo diventa un messaggio in un filo, non un'email in una
 *   casella: `MessageThreadService::append()` è l'unico punto di scrittura, e
 *   aggiorna stato, data e notifica. Un import che scrivesse direttamente su
 *   `thread_messages` dimenticherebbe uno dei tre;
 * - `thread_messages.source = 'email'` distingue cosa è arrivato da fuori: un
 *   messaggio indistinguibile dall'originale farebbe sembrare che il cliente
 *   abbia scritto in piattaforma cose che ha mandato per posta;
 * - `external_id` è unico per studio: la stessa email letta due volte non
 *   diventa due messaggi. È un vincolo di database, non un controllo nel
 *   codice che importa.
 */
interface InboundMailSource
{
    /**
     * La sorgente è configurata e utilizzabile?
     */
    public function isConfigured(): bool;

    /**
     * Le email da lavorare.
     *
     * @return array<int, InboundMail>
     */
    public function fetch(int $limit = 50): array;

    /**
     * Segna un'email come lavorata, perché non torni al giro successivo.
     */
    public function acknowledge(InboundMail $mail): void;
}
