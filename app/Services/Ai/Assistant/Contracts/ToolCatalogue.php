<?php

namespace App\Services\Ai\Assistant\Contracts;

use App\Models\User;

/**
 * Un catalogo di strumenti: il limite di ciò che l'assistente sa fare.
 *
 * Esiste per una ragione sola: ci sono **due** cataloghi, e devono restare
 * due. Quello dello staff legge il portafoglio; quello del cliente legge la
 * sua azienda e parla la sua lingua. Un catalogo unico «filtrato a runtime»
 * sarebbe stato più corto da scrivere e sbagliato: la differenza non è quali
 * righe escono, è quali domande esistono.
 *
 * L'orchestrazione (`AssistantService`) dipende da questa interfaccia e non
 * da un catalogo concreto, così i due perimetri condividono il meccanismo —
 * scelta, esecuzione in PHP, spiegazione — senza condividere il contenuto.
 */
interface ToolCatalogue
{
    /**
     * @return array<string, AssistantTool>
     */
    public function all(): array;

    public function has(string $name): bool;

    /**
     * Esegue uno strumento per conto di un utente.
     *
     * `$user` arriva dalla sessione del chiamante, **mai dal prompt**.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function execute(string $name, User $user, array $arguments = []): array;

    /**
     * Il catalogo come testo, per le istruzioni di sistema.
     */
    public function catalogueAsText(): string;
}
