<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Integrazione Notion
    |--------------------------------------------------------------------------
    |
    | **FIANCA Growth resta la fonte di verità.** La direzione principale è in
    | uscita: su Notion si scrivono metadati operativi e link, mai documenti,
    | importi di bilancio o dati personali.
    |
    | Il token e gli ID dei database si impostano dall'Area Configurazioni
    | (gruppo «Notion»), non nel `.env`: cambiano quando Francesco riorganizza
    | il suo spazio di lavoro, e non deve servire un rilascio per seguirlo.
    | I valori qui sono la riserva.
    |
    */

    'enabled' => (bool) env('NOTION_ENABLED', false),

    /*
     * Token di integrazione interna (`ntn_…`).
     *
     * Salvato cifrato a database dall'Area Configurazioni. Qui resta la
     * riserva da `.env` per chi preferisce tenerlo fuori dal database.
     */
    'token' => env('NOTION_TOKEN'),

    /*
     * Versione dell'API, mandata nell'header `Notion-Version`.
     *
     * Fissata e non «l'ultima»: Notion cambia il formato delle proprietà fra
     * versioni, e seguire automaticamente l'ultima significa che una mattina
     * la sincronizzazione smette di funzionare per un cambio che nessuno ha
     * chiesto.
     */
    'version' => env('NOTION_VERSION', '2022-06-28'),

    'base_url' => env('NOTION_BASE_URL', 'https://api.notion.com/v1'),

    /*
    |--------------------------------------------------------------------------
    | I database di destinazione
    |--------------------------------------------------------------------------
    |
    | Un ID vuoto = quel tipo non si sincronizza. È il modo di attivare solo
    | ciò che serve senza toccare il codice: chi usa Notion per l'agenda e non
    | per il CRM imposta solo `deadlines` e `actions`.
    |
    */

    'databases' => [
        'applications' => env('NOTION_DB_APPLICATIONS'),
        'deadlines' => env('NOTION_DB_DEADLINES'),
        'actions' => env('NOTION_DB_ACTIONS'),
        'clients' => env('NOTION_DB_CLIENTS'),

        // In entrata: le note di riunione da importare come note interne.
        'meeting_notes' => env('NOTION_DB_MEETING_NOTES'),

        // In entrata: anagrafiche che nascono in Notion.
        'crm' => env('NOTION_DB_CRM'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Mappatura delle proprietà
    |--------------------------------------------------------------------------
    |
    | Nome della proprietà in Notion per ogni campo che esce da FIANCA. È
    | configurabile perché i nomi delle colonne di un database Notion li
    | decide chi lo ha creato, e imporre i nostri obbligherebbe a rifare il
    | database esistente.
    |
    | La chiave `title` indica quale proprietà è il titolo della pagina: in
    | Notion ogni database ne ha esattamente una, e scrivere su una proprietà
    | di testo normale invece che sul titolo produce pagine senza nome.
    |
    */

    'properties' => [
        'applications' => [
            'title' => env('NOTION_PROP_APPLICATION_TITLE', 'Pratica'),
            'client' => 'Cliente',
            'program' => 'Bando',
            'status' => 'Stato',
            'owner' => 'Responsabile',
            'next_deadline' => 'Prossima scadenza',
            'spent_percent' => 'Spesa %',
            'granted_amount' => 'Contributo concesso',
            'link' => 'Link FIANCA',
        ],
        'deadlines' => [
            'title' => env('NOTION_PROP_DEADLINE_TITLE', 'Scadenza'),
            'client' => 'Cliente',
            'date' => 'Data',
            'kind' => 'Tipo',
            'severity' => 'Gravità',
            'link' => 'Link FIANCA',
        ],
        'actions' => [
            'title' => env('NOTION_PROP_ACTION_TITLE', 'Azione'),
            'client' => 'Cliente',
            'project' => 'Commessa',
            'status' => 'Stato',
            'due_date' => 'Scadenza',
            'responsible' => 'Responsabile',
            'progress' => 'Avanzamento',
            'link' => 'Link FIANCA',
        ],
        'clients' => [
            'title' => env('NOTION_PROP_CLIENT_TITLE', 'Azienda'),
            'province' => 'Provincia',
            'ateco' => 'ATECO',
            'size' => 'Dimensione',
            'open_applications' => 'Pratiche aperte',
            'link' => 'Link FIANCA',
        ],

        /*
         * In entrata: da quali proprietà si LEGGE.
         *
         * `client` è la proprietà che dice a quale azienda appartiene la nota.
         * Senza una corrispondenza la nota non si importa: appenderla al
         * cliente sbagliato è peggio che non importarla, perché il verbale di
         * una riunione finirebbe nella scheda di un'altra azienda.
         *
         * Funziona con una proprietà di testo, un `select`, o una relazione
         * verso il database dei clienti.
         */
        'meeting_notes' => [
            'title' => env('NOTION_PROP_NOTE_TITLE', 'Titolo'),
            'client' => 'Cliente',
            'date' => 'Data',
            'author' => 'Autore',
        ],

        /*
         * In entrata: anagrafiche che nascono in Notion.
         *
         * L'import CREA i clienti che non esistono e non modifica mai quelli
         * esistenti. `vat_number` serve come chiave di riconoscimento: la
         * ragione sociale si scrive in dieci modi, la partita IVA in uno.
         */
        'crm' => [
            'title' => env('NOTION_PROP_CRM_TITLE', 'Azienda'),
            'vat_number' => 'Partita IVA',
            'province' => 'Provincia',
            'city' => 'Città',
            'ateco' => 'ATECO',
            'size' => 'Dimensione',
            'contact_name' => 'Referente',
            'contact_email' => 'Email',
            'contact_phone' => 'Telefono',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Import (in entrata)
    |--------------------------------------------------------------------------
    |
    | Un tetto alle righe lette per esecuzione: un database Notion con
    | tremila righe farebbe trenta richieste di fila e consumerebbe il limite
    | di frequenza. Le righe oltre il tetto vengono dichiarate nel registro,
    | non scartate in silenzio.
    |
    */

    'import' => [
        'max_pages' => (int) env('NOTION_IMPORT_MAX_PAGES', 200),

        // Quanti giorni di registro degli import si conservano.
        'log_retention_days' => (int) env('NOTION_IMPORT_LOG_DAYS', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Limiti di frequenza
    |--------------------------------------------------------------------------
    |
    | Notion accetta circa 3 richieste al secondo. Superarlo restituisce 429 e,
    | se si insiste, l'integrazione viene bloccata: il riallineamento notturno
    | su cento pratiche farebbe cento richieste di fila senza questa pausa.
    |
    */

    'requests_per_second' => (int) env('NOTION_REQUESTS_PER_SECOND', 3),
    'max_retries' => (int) env('NOTION_MAX_RETRIES', 3),
    'timeout_seconds' => (int) env('NOTION_TIMEOUT_SECONDS', 20),

];
