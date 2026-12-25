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
    | Con un bando non ancora validato si possono aprire pratiche nuove?
    | Ogni studio decide dal pannello Configurazioni: spenta, si può sempre.
    */
    'require_grant_validation' => false,

    /*
    | Ogni quanti giorni si rileggono le fonti ufficiali dei bandi a catalogo.
    | 0 = mai. I chiusi si seguono per un po', perché possono riaprire.
    */
    'source_checks' => [
        'days' => 1,
        'closed_days' => 7,
        'closed_within_days' => 180,
    ],

    /*
    |--------------------------------------------------------------------------
    | Plafond de minimis
    |--------------------------------------------------------------------------
    |
    | Massimale e durata del periodo mobile su cui si somma l'aiuto ricevuto.
    | Il periodo è "mobile": si guardano gli ultimi N mesi a partire da oggi,
    | non gli anni di calendario.
    |
    | VALIDATO il 26/11/2026, con le fonti riportate in
    | docs/VALIDAZIONE_NORMATIVA.md. Due cose che la validazione ha corretto:
    |
    | 1. il periodo NON e' uguale per tutti. Generale, agricoltura e SIEG: tre
    |    anni mobili contati a ritroso in giorni dalla data della NUOVA
    |    concessione. Pesca e acquacoltura: tre ESERCIZI FINANZIARI
    |    dell'impresa, che non e' un periodo mobile e dipende dalla data di
    |    chiusura del bilancio. `period_months` resta il default per i tre
    |    regolamenti mobili; la pesca va a esercizi, vedi `period_mode`.
    |
    | 2. gli aiuti agricoli e ittici SI SOMMANO a quelli generali entro il
    |    tetto di 300.000 euro. Contando solo per settore, un'azienda con
    |    50.000 agricoli e 280.000 generali risultava capiente su entrambi i
    |    contatori e aveva sfondato il tetto combinato di 30.000. Vedi
    |    `cumulates_into`.
    |
    | Fonti: Reg. (UE) 2023/2831 artt. 1, 3 par. 2-3, 5; Reg. (UE) 1408/2013
    | art. 3 par. 2 come modificato dal Reg. (UE) 2024/3118; Reg. (UE)
    | 717/2014 art. 3 par. 2 e 2 bis; Reg. (UE) 2023/2832 art. 3 par. 2.
    |
    */
    'de_minimis' => [
        'period_months' => (int) env('FINANZA_DE_MINIMIS_PERIOD_MONTHS', 36),

        /*
         * Come si misura il periodo, per settore.
         *
         * `rolling`: N mesi a ritroso dalla data della nuova concessione. Vale
         * per il generale, l'agricoltura e il SIEG.
         *
         * `fiscal_years`: gli ultimi tre ESERCIZI FINANZIARI dell'impresa, che
         * non e' un periodo mobile e dipende da quando l'impresa chiude il
         * bilancio. Vale per la pesca e l'acquacoltura (Reg. UE 717/2014 art.
         * 3 par. 2).
         *
         * La differenza non e' accademica: un aiuto appena fuori dai 36 mesi
         * puo' essere ancora dentro il terzo esercizio, e la capienza
         * dichiarata col conteggio mobile non esiste.
         *
         * VALIDATO il 26/11/2026.
         */
        'period_mode' => [
            'general' => 'rolling',
            'agriculture' => 'rolling',
            'sieg' => 'rolling',
            'fishery' => 'fiscal_years',
        ],

        // Quanti esercizi, dove il periodo e' a esercizi.
        'period_fiscal_years' => (int) env('FINANZA_DE_MINIMIS_FISCAL_YEARS', 3),

        // Chiusura d'esercizio assunta quando l'anagrafica non la dichiara.
        // Si assume il 31/12 e si DICE: un'assunzione detta si corregge.
        'default_fiscal_year_end' => [
            'month' => 12,
            'day' => 31,
        ],

        // Massimali per settore. La chiave è il valore salvato su
        // client_state_aids.de_minimis_sector.
        'ceilings' => [
            'general' => (float) env('FINANZA_DE_MINIMIS_CEILING_GENERAL', 300000),
            'agriculture' => (float) env('FINANZA_DE_MINIMIS_CEILING_AGRICULTURE', 50000),

            /*
             * Pesca: 40.000 perche' l'Italia ha un registro centrale
             * nazionale. Il massimale base del regolamento e' 30.000
             * (art. 3 par. 2); i 40.000 stanno al par. 2 bis, introdotto dal
             * Reg. (UE) 2023/2391, per gli Stati membri che hanno il
             * registro. Che l'Italia applichi 40.000 e' riscontrato su bandi
             * e schede italiane, non su un atto ministeriale: resta da
             * confermare con chi gestisce pratiche pesca.
             */
            'fishery' => (float) env('FINANZA_DE_MINIMIS_CEILING_FISHERY', 40000),

            'sgei' => (float) env('FINANZA_DE_MINIMIS_CEILING_SGEI', 750000),
        ],

        /*
         * Quali settori confluiscono in quale tetto comune.
         *
         * Gli aiuti agricoli e ittici consumano anche il plafond generale: il
         * loro massimale di settore e' un sotto-limite dentro i 300.000, non
         * un plafond parallelo. Il SIEG invece e' cumulabile per intero e non
         * confluisce da nessuna parte.
         *
         * Sta in configurazione e non nel codice perche' e' una regola
         * normativa: cambiando i regolamenti cambia qui.
         */
        'cumulates_into' => [
            'agriculture' => 'general',
            'fishery' => 'general',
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
    | DA VALIDARE SU FONTE.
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

        /*
         * Carte d'identita' CARTACEE: ultimo giorno utile verso la PA.
         *
         * Dal 03/08/2026 hanno perso validita' (Reg. UE 2025/1208); il DL
         * 108/2026 art. 11 le lascia utilizzabili, se non scadute, fino al
         * 31/01/2027 per i rapporti con la pubblica amministrazione.
         * VALIDATO il 26/11/2026.
         *
         * E' un dato normativo e sta in configurazione: le proroghe su queste
         * finestre sono frequenti, e una data inchiodata nel codice
         * continuerebbe ad allarmare dopo una proroga - o, peggio, a tacere
         * dopo un anticipo.
         *
         * Vuoto = nessun avviso: se la finestra viene abolita si svuota il
         * valore, invece di aspettare un rilascio.
         */
        /*
         * L'estratto conto deve arrivare rasterizzato.
         *
         * Il controllo e' strutturale: un PDF di sole immagini non dichiara
         * font, quindi la presenza di una risorsa font significa che il testo
         * c'e' ancora - e i movimenti coperti con rettangoli neri si possono
         * selezionare e copiare.
         *
         * L'interruttore esiste perche' un controllo che rifiuta un documento
         * va potuto spegnere se si rivela troppo severo su qualche PDF: ma il
         * default e' ACCESO, perche' il verso dell'errore non e' simmetrico -
         * un falso allarme costa un caricamento rifatto, un silenzio costa i
         * movimenti bancari di un cliente in mano a chi legge la pratica.
         */
        'enforce_bank_statement_redaction' => (bool) env(
            'FINANZA_ENFORCE_BANK_STATEMENT_REDACTION',
            true
        ),

        'paper_identity_card_deadline' => (string) env(
            'FINANZA_PAPER_ID_CARD_DEADLINE',
            '2027-01-31'
        ),

        // Quanto prima avvisare che la finestra si chiude. Una nostra scelta:
        // 90 giorni sono il tempo tipico per ottenere una CIE in Comune.
        'paper_identity_card_lead_days' => (int) env(
            'FINANZA_PAPER_ID_CARD_LEAD_DAYS',
            90
        ),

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
    | Territorio
    |--------------------------------------------------------------------------
    |
    | Corrispondenza provincia -> regione, usata dall'abbinamento bisogni /
    | bandi: un bando «per la Puglia» va riconosciuto come compatibile con
    | un'azienda in provincia di Taranto, e un confronto testuale fra «Puglia»
    | e «TA» non ci arriverebbe mai.
    |
    | E' geografia, non normativa: non ha bisogno di validazione.
    |
    */
    'territory' => [
        'province_to_region' => [
            'AQ' => 'Abruzzo',
            'CH' => 'Abruzzo',
            'PE' => 'Abruzzo',
            'TE' => 'Abruzzo',
            'MT' => 'Basilicata',
            'PZ' => 'Basilicata',
            'CS' => 'Calabria',
            'CZ' => 'Calabria',
            'KR' => 'Calabria',
            'RC' => 'Calabria',
            'VV' => 'Calabria',
            'AV' => 'Campania',
            'BN' => 'Campania',
            'CE' => 'Campania',
            'NA' => 'Campania',
            'SA' => 'Campania',
            'BO' => 'Emilia-Romagna',
            'FC' => 'Emilia-Romagna',
            'FE' => 'Emilia-Romagna',
            'MO' => 'Emilia-Romagna',
            'PC' => 'Emilia-Romagna',
            'PR' => 'Emilia-Romagna',
            'RA' => 'Emilia-Romagna',
            'RE' => 'Emilia-Romagna',
            'RN' => 'Emilia-Romagna',
            'GO' => 'Friuli-Venezia Giulia',
            'PN' => 'Friuli-Venezia Giulia',
            'TS' => 'Friuli-Venezia Giulia',
            'UD' => 'Friuli-Venezia Giulia',
            'FR' => 'Lazio',
            'LT' => 'Lazio',
            'RI' => 'Lazio',
            'RM' => 'Lazio',
            'VT' => 'Lazio',
            'GE' => 'Liguria',
            'IM' => 'Liguria',
            'SP' => 'Liguria',
            'SV' => 'Liguria',
            'BG' => 'Lombardia',
            'BS' => 'Lombardia',
            'CO' => 'Lombardia',
            'CR' => 'Lombardia',
            'LC' => 'Lombardia',
            'LO' => 'Lombardia',
            'MB' => 'Lombardia',
            'MI' => 'Lombardia',
            'MN' => 'Lombardia',
            'PV' => 'Lombardia',
            'SO' => 'Lombardia',
            'VA' => 'Lombardia',
            'AN' => 'Marche',
            'AP' => 'Marche',
            'FM' => 'Marche',
            'MC' => 'Marche',
            'PU' => 'Marche',
            'CB' => 'Molise',
            'IS' => 'Molise',
            'AL' => 'Piemonte',
            'AT' => 'Piemonte',
            'BI' => 'Piemonte',
            'CN' => 'Piemonte',
            'NO' => 'Piemonte',
            'TO' => 'Piemonte',
            'VB' => 'Piemonte',
            'VC' => 'Piemonte',
            'BA' => 'Puglia',
            'BR' => 'Puglia',
            'BT' => 'Puglia',
            'FG' => 'Puglia',
            'LE' => 'Puglia',
            'TA' => 'Puglia',
            'CA' => 'Sardegna',
            'NU' => 'Sardegna',
            'OR' => 'Sardegna',
            'SS' => 'Sardegna',
            'SU' => 'Sardegna',
            'AG' => 'Sicilia',
            'CL' => 'Sicilia',
            'CT' => 'Sicilia',
            'EN' => 'Sicilia',
            'ME' => 'Sicilia',
            'PA' => 'Sicilia',
            'RG' => 'Sicilia',
            'SR' => 'Sicilia',
            'TP' => 'Sicilia',
            'AR' => 'Toscana',
            'FI' => 'Toscana',
            'GR' => 'Toscana',
            'LI' => 'Toscana',
            'LU' => 'Toscana',
            'MS' => 'Toscana',
            'PI' => 'Toscana',
            'PO' => 'Toscana',
            'PT' => 'Toscana',
            'SI' => 'Toscana',
            'BZ' => 'Trentino-Alto Adige',
            'TN' => 'Trentino-Alto Adige',
            'PG' => 'Umbria',
            'TR' => 'Umbria',
            'AO' => 'Valle d Aosta',
            'BL' => 'Veneto',
            'PD' => 'Veneto',
            'RO' => 'Veneto',
            'TV' => 'Veneto',
            'VE' => 'Veneto',
            'VI' => 'Veneto',
            'VR' => 'Veneto',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Avvisi e scadenze
    |--------------------------------------------------------------------------
    |
    | Scelte operative dello studio, non norme.
    |
    */
    /*
    |--------------------------------------------------------------------------
    | Cruscotto di finanza agevolata
    |--------------------------------------------------------------------------
    |
    | Quanti giorni avanti guarda il widget delle scadenze. Trenta e' la
    | finestra chiesta dal committente; e' configurabile perche' su bandi con
    | tempi lunghi un mese non basta a organizzare il lavoro.
    |
    | Le scadenze passate degli ultimi 30 giorni si mostrano comunque: una
    | scadenza passata e non gestita e' il motivo per cui si guarda un
    | cruscotto.
    |
    */
    'dashboard' => [
        'deadline_window_days' => (int) env('FINANZA_DASHBOARD_DEADLINE_DAYS', 30),
    ],

    'alerts' => [
        // Giorni di preavviso per le scadenze di pratica e documenti.
        'lead_days' => [
            'application_deadline' => (int) env('FINANZA_ALERT_APPLICATION_DEADLINE_DAYS', 30),
            'program_window_closing' => (int) env('FINANZA_ALERT_PROGRAM_WINDOW_DAYS', 15),

            /*
             * Pagamenti sospesi: quanto prima del termine ultimo avvisare.
             *
             * Il termine ultimo e' la fine del periodo di realizzazione:
             * dopo, il bonifico non si puo' piu' fare e la spesa non si
             * rendiconta. Tre soglie perche' un avviso solo a 30 giorni
             * arriva quando l'impresa non ha piu' tempo di liberare la
             * liquidita'.
             */
            'suspended_payments' => (int) env('FINANZA_ALERT_SUSPENDED_PAYMENTS_DAYS', 90),
        ],

        // Quanti giorni prima si ricorda un documento in scadenza: un promemoria per numero.
        'document_expiry_steps' => env('FINANZA_ALERT_DOCUMENT_EXPIRY_DAYS', 30).', 7',

        /*
         * Le soglie successive del promemoria pagamenti.
         *
         * Il promemoria mensile va comunque; questi sono i richiami finali.
         */
        'suspended_payments_steps' => [90, 60, 30],

        /*
         * Le soglie dell'avviso sulle richieste d'integrazione.
         *
         * Piu' strette delle altre, e di proposito: il termine di una
         * richiesta d'integrazione e' di giorni, non di mesi, e un preavviso
         * di 30 giorni su un termine di 15 non arriverebbe mai.
         */
        'integration_request_steps' => [10, 5, 2],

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
