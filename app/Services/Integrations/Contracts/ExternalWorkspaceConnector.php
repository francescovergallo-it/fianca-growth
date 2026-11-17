<?php

namespace App\Services\Integrations\Contracts;

/**
 * Uno spazio di lavoro esterno su cui FIANCA Growth scrive.
 *
 * L'interfaccia esiste perché il dominio non deve sapere che esiste Notion.
 * `NotionSyncService` traduce una pratica in righe; il connettore le scrive.
 * Aggiungere Google Sheets o un altro strumento domani significa scrivere una
 * seconda implementazione, non toccare le pratiche.
 *
 * Due proprietà che ogni implementazione deve garantire, e che qui sono
 * dichiarate perché non siano una scoperta:
 *
 * - **idempotenza**: `upsertPage()` riceve l'eventuale id della pagina già
 *   creata e la aggiorna, invece di crearne un'altra. Senza, ogni
 *   riallineamento notturno duplicherebbe tutto;
 * - **rispetto dei limiti**: il connettore si occupa della frequenza e dei
 *   tentativi. Lasciarlo al chiamante vorrebbe dire ripeterlo in ogni job, e
 *   dimenticarlo in uno.
 */
interface ExternalWorkspaceConnector
{
    /**
     * Nome dello strumento, per messaggi e registro.
     */
    public function name(): string;

    /**
     * Vero quando è configurato abbastanza per funzionare.
     *
     * Il chiamante non prova nemmeno a sincronizzare se è falso: un job che
     * parte e falla per configurazione mancante riempie la coda di tentativi
     * inutili.
     */
    public function isConfigured(): bool;

    /**
     * Crea o aggiorna una pagina.
     *
     * @param  string  $databaseId  Database di destinazione.
     * @param  array<string, mixed>  $properties  Proprietà già tradotte nel formato dello strumento.
     * @param  string|null  $pageId  Pagina esistente, se c'è: si aggiorna invece di crearne una nuova.
     * @return string L'id della pagina creata o aggiornata.
     */
    public function upsertPage(string $databaseId, array $properties, ?string $pageId = null): string;

    /**
     * Archivia una pagina.
     *
     * Archiviare e non eliminare: una pagina cancellata porta via i commenti
     * e i collegamenti che qualcuno ci ha messo dentro, e quelli non sono
     * nostri.
     */
    public function archivePage(string $pageId): void;

    /**
     * Legge le righe di un database.
     *
     * @param  array<string, mixed>  $filter  Filtro nel formato dello strumento.
     * @return array<int, array<string, mixed>>
     */
    public function queryDatabase(string $databaseId, array $filter = [], int $limit = 100): array;

    /**
     * Legge il contenuto testuale di una pagina.
     *
     * Serve alle note di riunione: il testo sta nei blocchi, non nelle
     * proprietà.
     */
    public function pagePlainText(string $pageId, int $maxBlocks = 100): string;

    /**
     * Verifica la connessione e restituisce un messaggio leggibile.
     *
     * Serve al pulsante «prova la connessione» nella pagina Integrazioni:
     * scoprire che il token è sbagliato quando la prima sincronizzazione
     * notturna fallisce in silenzio è il modo peggiore.
     *
     * @return array{ok: bool, message: string}
     */
    public function testConnection(): array;
}
