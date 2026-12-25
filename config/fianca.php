<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Prodotto
    |--------------------------------------------------------------------------
    |
    | Nome con cui la piattaforma si presenta. Separato da APP_NAME perché
    | quest'ultimo viene usato anche come mittente delle email.
    |
    */

    'product' => [
        'name' => (string) env('FIANCA_PRODUCT_NAME', 'FIANCA Growth'),
        'tagline' => (string) env('FIANCA_PRODUCT_TAGLINE', 'Metodo 4A e finanza agevolata'),
        'suite' => (string) env('FIANCA_PRODUCT_SUITE', 'Ecosistema FIANCA'),
        // Mostrata nel piede («ver. ...»). Vuota, la riga non compare.
        'version' => (string) env('FIANCA_PRODUCT_VERSION', ''),
    ],

    /*
    |--------------------------------------------------------------------------
    | Titolare del software
    |--------------------------------------------------------------------------
    |
    | Chi sviluppa e possiede la piattaforma. È un soggetto DIVERSO dallo
    | studio che eroga il servizio al cliente finale (config/owner_company.php):
    | lo stesso software servirà più studi.
    |
    | In pratica:
    | - owner_company  -> intestazione dei documenti, titolare del rapporto
    |                     con il cliente, chi fattura la consulenza;
    | - software_owner -> attribuzione discreta in footer e piè di pagina.
    |
    | I campi vuoti non vengono mostrati: niente dati inventati.
    |
    */

    /*
    | Il partner della collana FIANCA: nell'intestazione, nel piede e
    | nell'attribuzione dei documenti («in partnership con ...»). Distinto
    | dallo studio licenziatario (config/owner_company.php), anche se oggi
    | coincidono.
    */
    'partner' => [
        'name' => (string) (env('FIANCA_PARTNER_NAME') ?: 'P.A.N. Srls'),
        'logo' => '/brand/partner/logo-pan.png',
    ],

    'software_owner' => [
        // I predefiniti sono quelli del piede della collana FIANCA (kit brand
        // §4, public/brand): il produttore è lo stesso per tutti i programmi.
        'name' => (string) env('FIANCA_SOFTWARE_OWNER_NAME', 'Growth Solution Technology'),
        'holder' => (string) (env('FIANCA_SOFTWARE_OWNER_HOLDER') ?: 'di Vergallo Francesco'),
        'address' => (string) (env('FIANCA_SOFTWARE_OWNER_ADDRESS') ?: 'via Purgatorio snc'),
        'city' => (string) (env('FIANCA_SOFTWARE_OWNER_CITY') ?: '74026 Pulsano (TA)'),
        'vat_number' => (string) (env('FIANCA_SOFTWARE_OWNER_VAT') ?: '02989160730'),
        'email' => (string) (env('FIANCA_SOFTWARE_OWNER_EMAIL') ?: 'francescovergallo@pan4a.it'),
        'website_url' => (string) (env('FIANCA_SOFTWARE_OWNER_WEBSITE') ?: 'https://www.francescovergallo.it'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Registrazione pubblica
    |--------------------------------------------------------------------------
    |
    | Quando è disattivata (default) le rotte `register` non vengono nemmeno
    | registrate e rispondono 404. Gli utenti si creano solo da pannello admin
    | (staff) o tramite invito firmato (clienti).
    |
    */

    'registration_enabled' => (bool) env('FIANCA_REGISTRATION_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Multi-tenant
    |--------------------------------------------------------------------------
    |
    | Acceso per default. Con un solo studio il comportamento è identico a
    | prima — tutte le righe sono sullo stesso tenant, quindi il filtro non
    | esclude niente — e questo è esattamente il motivo per cui conviene
    | tenerlo acceso: un isolamento che si accende solo il giorno in cui
    | arriva il secondo studio è un isolamento mai provato in produzione.
    |
    | Il filtro vale sui modelli che usano `BelongsToTenant` (ventisette
    | tabelle). Il superadmin lo attraversa; fuori da una richiesta — comandi
    | pianificati, job in coda — non si applica, perché quei processi devono
    | attraversare tutti gli studi. Vedi App\Services\Tenancy\TenantContext.
    |
    | Spegnerlo serve in un caso solo: diagnosticare se un dato mancante
    | dipende dal filtro. Non va lasciato spento.
    |
    */

    'tenancy_enforced' => (bool) env('FIANCA_TENANCY_ENFORCED', true),

    /*
    |--------------------------------------------------------------------------
    | Mandato professionale
    |--------------------------------------------------------------------------
    |
    | `required_to_submit` blocca il passaggio a «Presentata» quando non c'e'
    | un mandato firmato e valido che copra il bando della pratica.
    |
    | Spento per default, e non per prudenza generica: le pratiche gia' in
    | corso non hanno un mandato registrato in piattaforma, e accendere
    | l'interruttore su un archivio esistente le bloccherebbe tutte insieme.
    | Si accende dopo aver registrato i mandati in essere.
    |
    */

    'mandates' => [
        'required_to_submit' => (bool) env('FIANCA_MANDATE_REQUIRED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Istruttoria
    |--------------------------------------------------------------------------
    |
    | `requires_paid_setup` impedisce di generare le attivita' di una pratica
    | finche' l'istruttoria del mandato non risulta **incassata** - non
    | fatturata: fra le due cose passano settimane, e sono settimane di lavoro
    | fatto su una promessa.
    |
    | L'incasso lo conferma il supervisore, non chi lavora la pratica.
    |
    | Spento per default: le pratiche in corso non hanno incassi registrati in
    | piattaforma, e accenderlo su un archivio esistente bloccherebbe tutto il
    | lavoro in essere.
    |
    */

    'work' => [
        'requires_paid_setup' => (bool) env('FIANCA_WORK_REQUIRES_PAID_SETUP', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Assistente dentro l'Area Cliente
    |--------------------------------------------------------------------------
    |
    | Spento per default, e non per prudenza generica: l'Area Cliente e' un
    | perimetro deliberatamente chiuso, dove il ruolo `client` e' bloccato in
    | tre punti dal gateway AI. Accenderlo significa far arrivare a un
    | provider esterno i dati di un'azienda su iniziativa dell'azienda stessa,
    | ed e' una decisione del committente.
    |
    | `requires_consent` lega l'assistente al consenso AI che l'azienda da'
    | dalla pagina privacy della sua area (`clients.ai_processing_consent`).
    | Acceso per default: il consenso esiste gia', ha una sua schermata, e
    | usarlo e' piu' difendibile che dedurlo dal fatto che il cliente ha
    | scritto nella chat.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Fatturazione e riconciliazione bancaria
    |--------------------------------------------------------------------------
    |
    | `vat_rate` serve a ricostruire il LORDO di un compenso: in banca arriva
    | l'importo con IVA, le voci da fatturare della piattaforma sono il netto.
    | DA VALIDARE con chi tiene la contabilita': se l'aliquota e' sbagliata
    | nessun bonifico combacia, e la pagina sembra rotta invece di sembrare
    | mal configurata. Un regime diverso - split payment, esenzione - cambia
    | il numero e va detto.
    |
    | `match_tolerance` sono i centesimi di scarto ammessi sull'importo.
    | `match_window_days` e' la finestra intorno alla scadenza entro cui la
    | data del movimento conta come indizio: non e' un requisito, perche' si
    | paga anche in ritardo di mesi e scartare per la data farebbe perdere
    | proprio gli incassi vecchi, che sono quelli che interessano.
    |
    */

    'invoicing' => [
        'vat_rate' => (float) env('FIANCA_VAT_RATE', 22),
        'match_tolerance' => (float) env('FIANCA_MATCH_TOLERANCE', 0.02),
        'match_window_days' => (int) env('FIANCA_MATCH_WINDOW_DAYS', 180),
    ],

    /*
    |--------------------------------------------------------------------------
    | Lettura dell'estratto conto con AI
    |--------------------------------------------------------------------------
    |
    | L'estratto conto e' un documento NOSTRO, non di un cliente: il consenso
    | AI delle aziende non c'entra e non si applica. Pero' dentro ci sono i
    | nomi dei clienti che hanno pagato, e sono proprio il dato con cui si
    | abbina: mandando il PDF al provider, quelle ragioni sociali escono dal
    | perimetro. Non c'e' modo di mascherarle e abbinare allo stesso tempo.
    |
    | Acceso per default perche' e' la funzione richiesta, ma e' spegnibile:
    | spento, le righe si inseriscono a mano e tutto il resto - abbinamento,
    | suggerimento, conferma - funziona identico, perche' l'abbinamento non lo
    | fa l'AI.
    |
    */

    'statement_reading' => [
        'ai_enabled' => (bool) env('FIANCA_STATEMENT_AI_ENABLED', true),
    ],

    /*
     * Lettura dei documenti ufficiali di un bando. `enabled` la fa partire da
     * sola quando un bando entra in catalogo; `ai_enabled` spento scarica e
     * archivia soltanto. Se la spesa stimata supera `max_eur`, la lettura non
     * parte finché chi la chiede non autorizza la cifra.
     */
    'grant_reading' => [
        'enabled' => (bool) env('FIANCA_GRANT_READING_ENABLED', true),
        'ai_enabled' => (bool) env('FIANCA_GRANT_READING_AI_ENABLED', true),
        'max_eur' => (float) env('FIANCA_GRANT_READING_MAX_EUR', 2.0),
    ],

    /*
     * Lo Spazio AI dei bandi: domande dello studio sui documenti. Spento, le
     * risposte già date restano leggibili.
     */
    'grant_space' => [
        'enabled' => (bool) env('FIANCA_GRANT_SPACE_ENABLED', true),
    ],

    /*
     * Lettura della visura caricata dal cliente in «La mia azienda».
     * Serve sempre il consenso dell'azienda; spenta, il cliente compila a mano.
     */
    'client_visura' => [
        'enabled' => (bool) env('FIANCA_CLIENT_VISURA_ENABLED', true),
        'max_per_day' => (int) env('FIANCA_CLIENT_VISURA_MAX_PER_DAY', 5),
    ],

    'client_assistant' => [
        'enabled' => (bool) env('FIANCA_CLIENT_ASSISTANT_ENABLED', false),
        'requires_consent' => (bool) env('FIANCA_CLIENT_ASSISTANT_REQUIRES_CONSENT', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Classificazione assistita dei documenti di spesa
    |--------------------------------------------------------------------------
    |
    | `client_classification_enabled` e' l'interruttore della proposta del
    | brief: far classificare i documenti anche all'imprenditrice o
    | all'imprenditore, che conosce la fornitura ricevuta. SPENTO per
    | impostazione predefinita, perche' e' un'ipotesi da provare sul campo e
    | non un requisito: va accesa per la prova e misurata.
    |
    | `low_confidence_below` e' la soglia sotto la quale una proposta va in
    | coda da abbinare invece di essere pronta da confermare. E' una scelta
    | operativa: alzarla manda piu' righe in coda, abbassarla ne manda meno e
    | ne lascia passare qualcuna sbagliata. Nessuno dei due versi e' gratis,
    | quindi lo decide chi guarda la coda.
    |
    | In nessun caso una proposta vale da sola: l'abbinamento diventa valido
    | solo con la conferma di una persona.
    */
    /*
    |--------------------------------------------------------------------------
    | Modulo deleghe, firme e timbri — BLOCCATO
    |--------------------------------------------------------------------------
    |
    | Nella riunione del 26/11/2026 e' emersa l'ipotesi di caricare in
    | piattaforma firma e timbro del cliente. La consulente ha segnalato i
    | rischi, ed e' stato deciso di SENTIRE UN LEGALE e di predisporre un
    | mandato per l'uso di timbro, firma e firma digitale.
    |
    | Finche' il parere non arriva, esiste solo il REGISTRO delle deleghe: non
    | c'e' nessuna tabella per immagini di firma o timbro, e nessun modo di
    | applicarle a un documento.
    |
    | Questo interruttore accende la pagina del registro. Resta SPENTO per
    | impostazione predefinita: una pagina «Deleghe e mandati» visibile
    | suggerisce che la piattaforma gestisca le firme, e qualcuno ci caricherebbe
    | un timbro aspettandosi che serva a qualcosa.
    |
    | Dal 27/11/2026 il parere legale è arrivato e il committente ha
    | autorizzato DUE usi: conservare timbro e firma grafica del cliente
    | (cifrati) e apporli a moduli generati dalla piattaforma, con permesso
    | dedicato `signature.use`, delega in vigore che lo preveda, conferma
    | esplicita e registro di ogni uso. Acceso, l'interruttore attiva solo
    | questi due usi. La firma digitale resta fuori: nessuna credenziale.
    | Vedi docs/RENDICONTAZIONE.md, «Firme e timbri: gli usi autorizzati».
    */
    'signature_module_enabled' => (bool) env('FIANCA_SIGNATURE_MODULE_ENABLED', false),

    'classification' => [
        'client_classification_enabled' => (bool) env('FIANCA_CLIENT_CLASSIFICATION_ENABLED', false),
        'low_confidence_below' => (float) env('FIANCA_CLASSIFICATION_LOW_CONFIDENCE', 70),
    ],

    'default_tenant' => (string) env('FIANCA_DEFAULT_TENANT', 'default'),

    /*
    |--------------------------------------------------------------------------
    | Account amministratore iniziale
    |--------------------------------------------------------------------------
    |
    | Usati solo dal seeder. Nessun valore di default nel codice: se l'email
    | manca il seeder si ferma, se la password manca viene generata casuale e
    | stampata una sola volta in console.
    |
    */

    'admin' => [
        'email' => env('FIANCA_ADMIN_EMAIL'),
        'name' => env('FIANCA_ADMIN_NAME', 'Amministratore'),
        // Compatibilità con la vecchia chiave PAN4A_ADMIN_PASSWORD.
        'password' => env('FIANCA_ADMIN_PASSWORD', env('PAN4A_ADMIN_PASSWORD')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Inviti utente
    |--------------------------------------------------------------------------
    */

    'invitations' => [
        'expires_hours' => (int) env('FIANCA_INVITATION_EXPIRES_HOURS', 72),
    ],

    /*
    |--------------------------------------------------------------------------
    | Intelligenza artificiale
    |--------------------------------------------------------------------------
    |
    | `provider` è predisposto per il passaggio a Vertex AI in regione UE:
    | oggi è implementato solo `gemini_api`.
    |
    */

    'ai' => [
        'provider' => (string) env('FIANCA_AI_PROVIDER', 'gemini_api'),
        'region' => (string) env('FIANCA_AI_REGION', 'europe-west8'),
        'retention_months' => (int) env('FIANCA_AI_RETENTION_MONTHS', 12),
        'intermediate_files_retention_days' => (int) env('FIANCA_AI_FILES_RETENTION_DAYS', 90),
        // Richieste AI al minuto per utente, applicate da AiGateway.
        'rate_limit_per_minute' => (int) env('FIANCA_AI_RATE_LIMIT_PER_MINUTE', 20),
    ],

    /*
    |--------------------------------------------------------------------------
    | Monitoraggio: previsto contro effettivo
    |--------------------------------------------------------------------------
    |
    | Ore equivalenti a una giornata di lavoro. Serve a confrontare
    | `action_plans.planned_days` (previsione contrattuale, in giornate) con
    | le ore consuntivate in `time_entries`.
    |
    | E' un parametro dell'organizzazione, non una costante: scriverlo nel
    | codice renderebbe il confronto sbagliato per chiunque lavori con una
    | giornata diversa da quella che avremmo scelto noi, e lo sbaglio non si
    | vedrebbe — i numeri sarebbero comunque plausibili.
    |
    */

    'monitoring' => [
        'hours_per_day' => (float) env('FIANCA_MONITORING_HOURS_PER_DAY', 8),

        // Quanto avanti guarda il riepilogo settimanale per le scadenze di
        // pratica. Trenta giorni e' una settimana di margine su quattro: piu'
        // corto e si scopre tardi, piu' lungo e ogni lunedi' si rileggono le
        // stesse scadenze finche' non si smette di guardarle.
        'weekly_digest_deadline_days' => (int) env('FIANCA_MONITORING_WEEKLY_DEADLINE_DAYS', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | TLS
    |--------------------------------------------------------------------------
    |
    | Percorso di un CA bundle (cacert.pem) da passare a Guzzle come `verify`.
    | Serve su Windows per non dover disattivare la verifica del certificato.
    | Vedi docs/WINDOWS_TLS.md.
    |
    */

    'ca_bundle' => env('FIANCA_CA_BUNDLE'),

    /*
    |--------------------------------------------------------------------------
    | Identità dall'hub FIANCA
    |--------------------------------------------------------------------------
    |
    | L'hub sa chi sei, per chi lavori e se puoi entrare; Growth sa cosa sai
    | fare e cosa vedi (contratto di integrazione dell'hub, docs/HUB_IDENTITA.md).
    |
    | `accesso` è l'interruttore: spento, si entra come prima con la password
    | locale; acceso, login, password, secondo fattore e inviti passano
    | dall'hub e Growth non tiene password. Si accende solo dopo aver messo
    | la chiave del modulo sul server e provato un accesso: acceso senza
    | chiave, non entra nessuno.
    |
    | Gli indirizzi si compongono da `url`, mai scritti nel codice: un
    | collaudo che punta a un hub di prova non deve mandare le persone sul
    | sito vero.
    |
    */

    'hub' => [
        'accesso' => (bool) env('FIANCA_HUB_ACCESSO', false),
        'url' => rtrim((string) (env('FIANCA_HUB_URL') ?: 'https://fianca.it'), '/'),
        'modulo_codice' => (string) (env('FIANCA_MODULO_CODICE') ?: 'growth'),
        'modulo_chiave' => env('FIANCA_MODULO_CHIAVE'),
        // Come in Contract: un'installazione di Growth per cliente FIANCA.
        // La credenziale d'installazione (fianca_ins_...) la genera il
        // cliente sul cruscotto FIANCA, e lega questa installazione al suo
        // cliente: serve ai lavori di fondo (revoche, anagrafica).
        'installazione' => env('FIANCA_INSTALLAZIONE_TOKEN'),
        // Il cliente FIANCA di questa installazione. Se è indicato (o
        // l'anagrafica l'ha già detto), entra solo chi lavora per lui: la
        // chiave del modulo è la stessa per tutte le installazioni di Growth,
        // e senza questo controllo la persona di un altro cliente con la sua
        // licenza entrerebbe qui.
        'cliente_id' => env('FIANCA_HUB_CLIENTE_ID') !== null && env('FIANCA_HUB_CLIENTE_ID') !== ''
            ? (int) env('FIANCA_HUB_CLIENTE_ID')
            : null,
        'timeout' => (int) env('FIANCA_HUB_TIMEOUT', 10),
        // Quanto vale una verifica della licenza prima di ripeterla. Il
        // contratto chiede cinque minuti: un accesso spento sull'hub deve
        // smettere di valere qui entro quel tempo.
        'riverifica_minuti' => 5,
    ],

];
