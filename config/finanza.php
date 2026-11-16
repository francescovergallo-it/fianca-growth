<?php

/*
|--------------------------------------------------------------------------
| Finanza agevolata — parametri configurabili
|--------------------------------------------------------------------------
|
| Qui stanno SOLO i parametri trasversali: quelli che valgono per tutti i
| bandi perché derivano dalla norma generale (plafond de minimis, soglie
| dimensionali) o da scelte operative dello studio (preavvisi, limiti sui
| file).
|
| Tutto ciò che riguarda UN SINGOLO BANDO — percentuali, capitoli di spesa,
| intensità, massimali, scadenze — NON va qui: sta nel catalogo dei bandi,
| in tabella, modificabile dall'interfaccia. Il codice sa come verificare una
| regola, non quale regola valga.
|
| ATTENZIONE: i valori qui sotto sono VALORI DI PARTENZA NON VERIFICATI su
| fonte normativa. Vanno confermati prima del go-live.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Plafond de minimis
    |--------------------------------------------------------------------------
    |
    | Massimale e durata del periodo mobile su cui si somma l'aiuto ricevuto.
    | Il periodo è "mobile": si guardano gli ultimi N mesi a partire da oggi,
    | non gli anni di calendario.
    |
    | DA VALIDARE CON SERENA: massimali e durata del periodo. I valori qui
    | sotto sono di partenza e l'interfaccia li mostra come non validati.
    |
    */
    'de_minimis' => [
        'period_months' => (int) env('FINANZA_DE_MINIMIS_PERIOD_MONTHS', 36),

        // Massimali per settore. La chiave è il valore salvato su
        // client_state_aids.de_minimis_sector.
        'ceilings' => [
            'general' => (float) env('FINANZA_DE_MINIMIS_CEILING_GENERAL', 300000),
            'agriculture' => (float) env('FINANZA_DE_MINIMIS_CEILING_AGRICULTURE', 50000),
            'fishery' => (float) env('FINANZA_DE_MINIMIS_CEILING_FISHERY', 40000),
            'sgei' => (float) env('FINANZA_DE_MINIMIS_CEILING_SGEI', 750000),
        ],

        // Percentuale di consumo del plafond oltre la quale si genera un
        // avviso, prima del superamento. Scelta operativa, non normativa.
        'warning_threshold_percent' => (float) env('FINANZA_DE_MINIMIS_WARNING_PERCENT', 80),

        'validation_state' => 'da_validare',
    ],

    /*
    |--------------------------------------------------------------------------
    | Soglie di dimensione d'impresa
    |--------------------------------------------------------------------------
    |
    | Una classe si applica quando gli ULA sono sotto il limite E almeno uno
    | fra fatturato e attivo di bilancio è sotto il proprio limite. Le classi
    | vanno valutate dalla più piccola alla più grande: la prima che rientra
    | vince.
    |
    | Il calcolo NON è una decisione: imprese associate e collegate vanno
    | valutate a parte da una persona, e l'interfaccia lo dichiara.
    |
    | DA VALIDARE CON SERENA.
    |
    */
    'company_size' => [
        'thresholds' => [
            'micro' => [
                'max_employees_ula' => 10,
                'max_revenue' => 2000000,
                'max_balance_sheet_total' => 2000000,
            ],
            'piccola' => [
                'max_employees_ula' => 50,
                'max_revenue' => 10000000,
                'max_balance_sheet_total' => 10000000,
            ],
            'media' => [
                'max_employees_ula' => 250,
                'max_revenue' => 50000000,
                'max_balance_sheet_total' => 43000000,
            ],
            // Oltre queste soglie: grande impresa. Non serve una voce.
        ],

        'validation_state' => 'da_validare',
    ],

    /*
    |--------------------------------------------------------------------------
    | Documenti e file
    |--------------------------------------------------------------------------
    |
    | I file dei clienti vivono sul disco privato. Non esiste un percorso
    | pubblico: il download passa sempre da un controller che verifica la
    | policy e registra l'accesso.
    |
    */
    'documents' => [
        'disk' => (string) env('FINANZA_DOCUMENTS_DISK', 'local'),
        'path_prefix' => 'private/clients',

        'max_file_size_kb' => (int) env('FINANZA_MAX_FILE_SIZE_KB', 20480),

        // Tipi MIME ammessi, verificati sul contenuto reale del file e non
        // sull'estensione dichiarata.
        'allowed_mime_types' => [
            'application/pdf',
            'application/xml',
            'text/xml',
            'application/pkcs7-mime',
            'application/x-pkcs7-mime',
            'application/octet-stream',
            'image/jpeg',
            'image/png',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/msword',
            'application/zip',
        ],

        // Durata degli URL firmati di download, in minuti.
        'signed_url_minutes' => (int) env('FINANZA_SIGNED_URL_MINUTES', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Avvisi e scadenze
    |--------------------------------------------------------------------------
    |
    | Scelte operative dello studio, non norme.
    |
    */
    'alerts' => [
        // Giorni di preavviso per le scadenze di pratica e documenti.
        'lead_days' => [
            'document_expiry' => (int) env('FINANZA_ALERT_DOCUMENT_EXPIRY_DAYS', 30),
            'application_deadline' => (int) env('FINANZA_ALERT_APPLICATION_DEADLINE_DAYS', 30),
            'program_window_closing' => (int) env('FINANZA_ALERT_PROGRAM_WINDOW_DAYS', 15),
        ],

        // Giorni di permanenza nello stesso stato oltre i quali la pratica
        // viene segnalata come ferma.
        'stale_application_days' => (int) env('FINANZA_ALERT_STALE_APPLICATION_DAYS', 45),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rendicontazione
    |--------------------------------------------------------------------------
    */
    'reporting' => [
        /*
         * Convenzione di denominazione dei file negli ZIP di rendicontazione.
         *
         * I segnaposto ammessi sono quelli dichiarati in
         * GrantReportTemplate::availablePlaceholders(): uno inventato viene
         * rimosso dal nome, non lasciato fra graffe, perche' l'ente
         * rifiuterebbe il file. Un test lo verifica.
         *
         * Vale come default; ogni modello di export puo' avere la sua, perche'
         * ogni ente ne pretende una diversa.
         */
        'filename_convention' => (string) env(
            'FINANZA_REPORT_FILENAME_CONVENTION',
            '{capitolo}_{fornitore}_{numero_fattura}_{data}'
        ),
    ],

    /*
    |--------------------------------------------------------------------------
    | Suggerimento del capitolo di spesa
    |--------------------------------------------------------------------------
    |
    | Il sistema PROPONE un capitolo; la conferma è sempre di una persona.
    | Questi valori regolano solo quanto è esplicito il suggerimento.
    |
    */
    'expense_suggestion' => [
        // Sotto questa confidenza il suggerimento non viene mostrato: un
        // suggerimento debole fa più danni che l'assenza di suggerimento.
        'min_confidence' => (float) env('FINANZA_SUGGESTION_MIN_CONFIDENCE', 0.4),

        // Confidenza attribuita alla corrispondenza con il fornitore previsto
        // in piano, che è un segnale forte e non richiede AI.
        'planned_supplier_confidence' => 0.8,
    ],

];
