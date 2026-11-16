<?php

namespace App\Services\Invoices\Contracts;

use App\Models\GrantApplication;

/**
 * Sorgente di fatture passive.
 *
 * PREDISPOSIZIONE (§3.11): oggi l'unica implementazione e' l'upload manuale e
 * l'import da cartella Drive. L'interfaccia esiste perche' il giorno in cui si
 * collega il gestionale del cliente, un intermediario o il cassetto fiscale,
 * il resto della piattaforma non debba cambiare: ExpenseService non sa da dove
 * arrivano le fatture, e non deve saperlo.
 *
 * Il contratto e' deliberatamente minimo. In particolare NON prevede un metodo
 * «importa tutto»: un connettore che tira dentro l'intero ciclo passivo di
 * un'azienda riempirebbe la pratica di fatture che non c'entrano con il bando.
 * Si chiede un elenco, si decide cosa prendere, si prende.
 */
interface InvoiceSourceConnector
{
    /**
     * Nome leggibile della sorgente, per l'interfaccia.
     */
    public function label(): string;

    /**
     * La sorgente e' configurata e utilizzabile.
     *
     * Serve a non mostrare all'operatore un pulsante che non puo' funzionare.
     */
    public function isAvailable(): bool;

    /**
     * Elenca le fatture disponibili per una pratica, senza importarle.
     *
     * Restituisce descrittori leggeri: numero, data, fornitore, importo e un
     * identificativo con cui chiederne il contenuto. Non si scaricano tutti i
     * file per mostrare un elenco.
     *
     * @return array<int, InvoiceDescriptor>
     */
    public function listAvailable(GrantApplication $application): array;

    /**
     * Recupera il contenuto di una fattura.
     *
     * Restituisce i byte del file originale: la trasformazione in spesa resta
     * di FatturaPaExpenseImporter, che e' gia' testato e non va duplicato.
     */
    public function fetch(GrantApplication $application, string $externalId): ?string;
}
