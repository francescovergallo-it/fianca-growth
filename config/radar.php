<?php

/*
|--------------------------------------------------------------------------
| Radar bandi
|--------------------------------------------------------------------------
|
| Le fonti che il radar interroga ogni giorno (`fianca:radar-collect`).
| Riportate dal programma radar-bandi (config/sources.yaml) il 29/11/2026,
| con le note di verifica di ciascuna fonte.
|
| type:  rss | wp_json | html | html_auto, dalla più affidabile alla più
|        grezza. html_auto prende i link che «parlano» di bandi: rumoroso
|        per costruzione, è il filtro a valle a scartare.
| level: ue | nazionale | regionale | provinciale | comunale | gal | camerale
| only_calls: la fonte pubblica SOLO avvisi, il titolo può non dichiararlo.
| news_feed:  la fonte è un flusso di notizie, il titolo deve APRIRE come
|             un avviso.
|
| Una fonte nuova si prova prima di attivarla:
|   php artisan fianca:radar-collect --source=<id> --dry-run
|
*/

return [

    'enabled' => env('FIANCA_RADAR_ENABLED', true),

    // Sotto questo punteggio (0-10) una voce non entra nella coda.
    'min_score' => (float) env('FIANCA_RADAR_MIN_SCORE', 2.5),

    // Da questo punteggio in su la voce riceve la scheda operativa dal
    // modello. Ogni scheda è una chiamata AI: la soglia è il costo.
    'enrich_min_score' => (float) env('FIANCA_RADAR_ENRICH_MIN_SCORE', 6.0),
    'enrich_daily_limit' => (int) env('FIANCA_RADAR_ENRICH_DAILY_LIMIT', 20),

    'http' => [
        'user_agent' => 'Mozilla/5.0 (compatible; FiancaRadar/1.0; monitoraggio avvisi pubblici)',
        'timeout' => 25,
        // Secondi fra due richieste allo stesso host: cortesia verso i
        // portali della PA, che spesso girano su server piccoli.
        'pause_seconds' => 1.2,
        'retries' => 3,
        // Pagine di dettaglio scaricate per fonte, al massimo.
        'detail_pages' => 15,
    ],

    /*
    | Portali da proporre quando si aggiunge una fonte a un bando. `manual`:
    | la pagina non si legge senza browser o accesso, la guarda una persona.
    | Verificati il 25/12/2026.
    */
    'portals' => [
        ['name' => 'Regione Puglia, catalogo bandi', 'host' => 'sistema.regione.puglia.it', 'role' => 'info', 'manual' => false],
        ['name' => 'Puglia Sviluppo', 'host' => 'pugliasviluppo.eu', 'role' => 'info', 'manual' => false],
        ['name' => 'Sistema Puglia', 'host' => 'www.sistema.puglia.it', 'role' => 'platform', 'manual' => false],
        ['name' => 'Puglia Semplice', 'host' => 'pugliasemplice.sistema.puglia.it', 'role' => 'platform', 'manual' => true],
    ],

    'sources' => [
        'cciaa_brindisi_taranto_rss' => [
            'name' => 'CCIAA Brindisi-Taranto (feed)',
            'level' => 'camerale',
            'type' => 'rss',
            'url' => 'https://www.brta.camcom.it/rss.xml',
            'active' => true,
            'news_feed' => true,
            'note' => 'VERIFICATO 17/10/2026. Attenzione: il feed e\' in ritardo di ~2 settimane rispetto alla pagina /notizie e mescola notizie ed eventi. Da solo non basta: tenere attiva anche la fonte HTML qui sotto.',
        ],
        'cciaa_brindisi_taranto_html' => [
            'name' => 'CCIAA Brindisi-Taranto (sviluppo locale)',
            'level' => 'camerale',
            'type' => 'html_auto',
            'url' => 'https://www.brta.camcom.it/taxonomy/term/1',
            'active' => true,
            'fetch_detail' => true,
            'news_feed' => true,
            'note' => 'Tassonomia "Sviluppo locale": e\' qui che compaiono i bandi di contributo. Drupal, nessuna API. Il bando annuale per MPMI ("Doppia Transizione", 70% fino a 8.000 EUR) esce a inizio luglio e chiude per esaurimento in 3-4 settimane: presidiare da giugno.',
        ],
        'unioncamere_puglia' => [
            'name' => 'Unioncamere Puglia',
            'level' => 'regionale',
            'type' => 'wp_json',
            'url' => 'https://www.unioncamerepuglia.it/wp-json/wp/v2/posts',
            'active' => true,
            'max_items' => 50,
            'news_feed' => true,
            'note' => 'VERIFICATO 17/10/2026. La fonte tecnicamente migliore: REST API, campi data ISO, filtrabile. Si pollano tutti i post senza filtro di categoria perche\' i bandi finiscono spesso fuori dalla categoria "bandi".',
        ],
        'gal_magna_grecia' => [
            'name' => 'GAL Magna Grecia',
            'level' => 'gal',
            'type' => 'wp_json',
            'url' => 'https://www.galmagnagrecia.it/wp-json/wp/v2/posts?categories=1',
            'active' => true,
            'fetch_detail' => true,
            'max_items' => 30,
            'only_calls' => true,
            'note' => 'VERIFICATO 17/10/2026. REST API aperta: la fonte migliore tra i GAL. categories=1 e\' "BANDI PAL ATTIVI". Copre Statte, Crispiano, Montemesola, Grottaglie, Monteiasi, Carosino, San Giorgio Jonico, Roccaforzata, Monteparano, Faggiano, PULSANO, Leporano. NB: il GAL Colline Joniche e\' confluito qui nel 2017, non esiste piu\'.',
        ],
        'gal_terre_primitivo' => [
            'name' => 'GAL Terre del Primitivo',
            'level' => 'gal',
            'type' => 'wp_json',
            'url' => 'https://www.galterredelprimitivo.it/wp-json/wp/v2/posts',
            'active' => true,
            'fetch_detail' => true,
            'max_items' => 30,
            'news_feed' => true,
            'note' => 'VERIFICATO 17/10/2026. REST API aperta. Copre Avetrana, Fragagnano, Lizzano, Manduria, Maruggio, San Marzano, Sava, Torricella (TA) + Erchie, Oria, Torre S. Susanna (BR). Usa anche il custom post type /bando/ oltre a /notizie/: la REST API su posts potrebbe non vederli tutti, da controllare al primo giro.',
        ],
        'rete_rurale_gal_puglia' => [
            'name' => 'Rete Rurale - bandi GAL Puglia',
            'level' => 'gal',
            'type' => 'html_auto',
            'url' => 'https://www.reterurale.it/leader/bandigalpuglia',
            'active' => true,
            'news_feed' => true,
            'note' => 'Aggregatore nazionale dei bandi GAL pugliesi. Da verificare.',
        ],
        'comune_taranto' => [
            'name' => 'Comune di Taranto',
            'level' => 'comunale',
            'type' => 'rss',
            'url' => 'https://www.comune.taranto.it/it/news/feed',
            'active' => true,
            'news_feed' => true,
            'note' => 'VERIFICATO 17/10/2026. Piattaforma Municipium. Il feed non e\' filtrabile per tipo: arrivano tutte le news, filtra il punteggio a valle.',
        ],
        'comune_grottaglie' => [
            'name' => 'Comune di Grottaglie',
            'level' => 'comunale',
            'type' => 'rss',
            'url' => 'https://www.comune.grottaglie.ta.it/it/news/feed',
            'active' => true,
            'news_feed' => true,
            'note' => 'VERIFICATO 17/10/2026. Municipium.',
        ],
        'comune_mottola' => [
            'name' => 'Comune di Mottola',
            'level' => 'comunale',
            'type' => 'rss',
            'url' => 'https://www.comune.mottola.ta.it/it/news/feed',
            'active' => true,
            'news_feed' => true,
            'note' => 'Municipium: schema identico a Taranto/Grottaglie. NON ancora verificato.',
        ],
        'comune_massafra' => [
            'name' => 'Comune di Massafra',
            'level' => 'comunale',
            'type' => 'html_auto',
            'url' => 'https://www.comune.massafra.ta.it/argomento/bandi-concorsi/',
            'active' => true,
            'news_feed' => true,
            'note' => 'WordPress ma feed e wp-json INUTILIZZABILI (restituiscono solo il post demo del 2023: i contenuti sono in custom post type). Solo scraping HTML.',
        ],
        'comune_martina_franca' => [
            'name' => 'Comune di Martina Franca',
            'level' => 'comunale',
            'type' => 'html_auto',
            'url' => 'https://www.comune.martinafranca.ta.it/Novita/Avvisi',
            'active' => true,
            'news_feed' => true,
            'note' => 'OpenCity Italia. Feed non verificato.',
        ],
        'comune_manduria' => [
            'name' => 'Comune di Manduria',
            'level' => 'comunale',
            'type' => 'html_auto',
            'url' => 'https://www.comune.manduria.ta.it/',
            'active' => false,
            'note' => 'DISATTIVATA: sito irraggiungibile al 17/10/2026. Riprovare.',
        ],
        'provincia_taranto' => [
            'name' => 'Provincia di Taranto',
            'level' => 'provinciale',
            'type' => 'rss',
            'url' => 'https://www.provincia.taranto.it/feed-rss',
            'active' => true,
            'news_feed' => true,
            'note' => 'Feed dichiarato nel footer, NON verificato. Rilevanza bassa per finanza agevolata (la Provincia pubblica esami, servizio civile, gare), media per manifestazioni di interesse rivolte a operatori economici.',
        ],
        'asi_taranto' => [
            'name' => 'ASI Taranto',
            'level' => 'provinciale',
            'type' => 'html_auto',
            'url' => 'https://www.asitaranto.it/bandi-di-gara/',
            'active' => true,
            'news_feed' => true,
            'note' => 'WordPress. Non eroga contributi: pubblica locazioni/cessioni di aree industriali, albo fornitori, spazi incubatore. Nessuna scadenza indicata sulle pagine. I link alla piattaforma gare sono malformati nel sorgente.',
        ],
        'mimit_incentivi' => [
            'name' => 'MIMIT - Tutti gli incentivi',
            'level' => 'nazionale',
            'type' => 'html_auto',
            'url' => 'https://www.mimit.gov.it/it/incentivi',
            'active' => true,
            'fetch_detail' => true,
            'max_items' => 60,
            'only_calls' => true,
            'note' => 'VERIFICATO 17/10/2026 (lista e paginazione). Joomla, nessun feed. Paginazione ?start=0,20,40... fino a 280. La lista non espone lo stato aperto/chiuso: va letto nella scheda di dettaglio. Risponde a intermittenza: non interpretare un singolo errore come misura rimossa.',
        ],
        'mimit_incentivi_p2' => [
            'name' => 'MIMIT - incentivi (pag. 2)',
            'level' => 'nazionale',
            'type' => 'html_auto',
            'url' => 'https://www.mimit.gov.it/it/incentivi?start=20',
            'active' => true,
            'max_items' => 60,
            'only_calls' => true,
        ],
        'invitalia_incentivi' => [
            'name' => 'Invitalia - incentivi attivi',
            'level' => 'nazionale',
            'type' => 'html_auto',
            'url' => 'https://www.invitalia.it/per-le-imprese/incentivi-e-strumenti?stato=attivo',
            'active' => false,
            'note' => 'DISATTIVATA: l\'elenco e\' renderizzato in JavaScript, un fetch HTTP restituisce solo i filtri. Serve browser headless (Playwright) oppure individuare l\'endpoint XHR interno. Vedi README, sezione "fonti difficili".',
        ],
        'incentivi_gov_opendata' => [
            'name' => 'incentivi.gov.it - open data',
            'level' => 'nazionale',
            'type' => 'html_auto',
            'url' => 'https://www.incentivi.gov.it/it/open-data',
            'active' => false,
            'note' => 'DISATTIVATA ma e\' la fonte piu\' promettente: export CSV/JSON con schema documentato (Data_apertura, Data_chiusura, Regioni, Codici_ATECO, Stanziamento), ~1.000 misure incluse camerali e regionali. Blocco robots.txt + 403: va gestita con un ingestor dedicato. Vedi README, sezione "fonti difficili".',
        ],
        'jtf_gov_posts' => [
            'name' => 'JTF Italia - notizie',
            'level' => 'nazionale',
            'type' => 'wp_json',
            'url' => 'https://www.jtf.gov.it/wp-json/wp/v2/posts',
            'active' => true,
            'max_items' => 30,
            'news_feed' => true,
            'note' => 'VERIFICATO 17/10/2026. WordPress REST API attiva: e\' la fonte tecnicamente piu\' solida di tutta la mappatura. Meta\' degli avvisi riguarda il Sulcis: il punteggio territoriale filtra a valle.',
        ],
        'jtf_gov_avvisi' => [
            'name' => 'JTF Italia - tabella avvisi',
            'level' => 'nazionale',
            'type' => 'html_auto',
            'url' => 'https://www.jtf.gov.it/avvisi/',
            'active' => true,
            'fetch_detail' => true,
            'max_items' => 40,
            'only_calls' => true,
            'note' => 'VERIFICATO 17/10/2026. 30 avvisi in una pagina sola, ciascuno con Stato, Apertura e Scadenza espliciti. La pagina stessa dichiara valore non esaustivo e contiene errori noti (un link sbagliato sull\'Azione 1.7, la CER Taranto marcata chiusa mentre la Regione la da\' aperta): incrociare sempre con la fonte regionale.',
        ],
        'jtf_taranto_regione' => [
            'name' => 'JTF Taranto - portale regionale',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://jtf-taranto.regione.puglia.it/elenco-bandi',
            'active' => false,
            'note' => 'DISATTIVATA: Liferay, la lista arriva via AJAX e la pagina restituisce solo i filtri. Il portlet instance ID va ricavato dall\'HTML. Nel frattempo jtf.gov.it copre gli stessi avvisi meglio.',
        ],
        'regione_puglia_feed' => [
            'name' => 'Regione Puglia - bandi e avvisi (feed)',
            'level' => 'regionale',
            'type' => 'rss',
            'url' => 'https://www.regione.puglia.it/feed-bandi-regione-puglia?p_p_id=com_liferay_asset_publisher_web_portlet_AssetPublisherPortlet_INSTANCE_zY8SiKCyhUKl&p_p_lifecycle=2&p_p_state=normal&p_p_mode=view&p_p_resource_id=getRSS&p_p_cacheability=cacheLevelPage',
            'active' => true,
            'max_items' => 60,
            'note' => 'VERIFICATO 17/10/2026. Feed trasversale a TUTTA la Regione: arrivano caccia, concorsi, servizio civile. Le description sono vuote, quindi il punteggio si basa sul solo titolo. ATTENZIONE LEGALE: il feed dichiara uso personale e non commerciale e vieta la ripubblicazione dei titoli senza autorizzazione. Per uso interno non e\' un problema; se i dati finiscono in un prodotto rivenduto, va chiesta autorizzazione.',
        ],
        'regione_puglia_competitivita' => [
            'name' => 'Regione Puglia - Competitivita\' e Innovazione',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://www.regione.puglia.it/web/competitivita-e-innovazione/elenco-bandi?p_p_id=RicercaNews_INSTANCE_AQG9FM3QEgTb&p_p_lifecycle=2&p_p_state=normal&p_p_resource_id=%2Fricerca%2Fnews%2Fnews-list&_RicercaNews_INSTANCE_AQG9FM3QEgTb_delta=75',
            'active' => true,
            'fetch_detail' => true,
            'max_items' => 75,
            'only_calls' => true,
            'note' => 'VERIFICATO 17/10/2026 (88 risultati). La pagina normale restituisce solo i filtri: questo e\' l\'endpoint AJAX sottostante. Parametri: _delta=75 elementi per pagina, _cur=N pagina, _searchContent= ricerca full-text.',
        ],
        'catalogo_bandi_puglia' => [
            'name' => 'Regione Puglia - catalogo bandi',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://sistema.regione.puglia.it/catalogo-bandi',
            'active' => true,
            'fetch_detail' => true,
            'max_items' => 40,
            'only_calls' => true,
            'note' => 'VERIFICATO 17/10/2026. L\'unica fonte regionale con campi strutturati (stato, apertura, chiusura con ora, beneficiari, dimensione, ATECO) e resa server-side. Esiste un export CSV su ?p_p_resource_id=/downloadExportCatalogo&_exportType=csv che pero\' richiede sessione: se si riesce ad agganciarlo e\' la via piu\' pulita. QUALITA\' DATI: le etichette Aperto/Chiuso sono incoerenti (bandi marcati chiusi con scadenza futura e viceversa) e le date segnaposto 2099-12-31 indicano "senza scadenza". Lo stato va ricalcolato dalle date, mai letto dall\'etichetta.',
        ],
        'pugliasviluppo_news' => [
            'name' => 'Puglia Sviluppo - news',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://pugliasviluppo.eu/it/news',
            'active' => true,
            'fetch_detail' => true,
            'news_feed' => true,
            'note' => 'VERIFICATO 17/10/2026. Nessun feed, nessuna API (e\' Laravel, non WordPress). E\' il canale piu\' tempestivo per sospensioni, riaperture e rifinanziamenti: e\' qui che e\' comparsa per prima la sospensione della filiera PIA e il rifinanziamento NIDI da 12 mln.',
        ],
        'pugliasviluppo_jtf_taranto' => [
            'name' => 'Puglia Sviluppo - avvisi JTF Taranto',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://pugliasviluppo.eu/it/Just-Transition-Fund-Avvisi-per-la-provincia-di-Taranto',
            'active' => true,
            'fetch_detail' => true,
            'note' => 'VERIFICATO. Attenzione: il path e\' case-sensitive, le maiuscole servono.',
        ],
        'pugliasviluppo_micro_piccole' => [
            'name' => 'Puglia Sviluppo - sviluppo aziendale micro imprese',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://pugliasviluppo.eu/sviluppo-aziendale-micro-imprese',
            'active' => true,
            'fetch_detail' => true,
            'only_calls' => true,
            'note' => 'Pagina-misura (MiniPIA), non una lista: va monitorata per diff del testo. La sospensione appare come nota in testa alla pagina, non come stato.',
        ],
        'pr_fesr_puglia' => [
            'name' => 'PR FESR-FSE+ Puglia 2021-2027',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://pr2127.regione.puglia.it/web/pr-2021-2027/elenco-avvisi-pubblicati',
            'active' => true,
            'only_calls' => true,
            'note' => 'Liferay AJAX come competitivita-e-innovazione, ma con un portlet instance ID diverso da ricavare dall\'HTML. Finche\' non lo si ricava, html_auto raccoglie quello che trova. Filtro utile: ?p_r_p_categoryId=6458362 (Professionisti e imprese).',
        ],
        'arti_puglia' => [
            'name' => 'ARTI Puglia',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://www.arti.puglia.it/sezione/news',
            'active' => true,
            'max_items' => 20,
            'news_feed' => true,
            'note' => 'WordPress ma REST API disabilitata e /feed/ restituisce HTML. Priorita\' bassa: ARTI pubblica call, hackathon e programmi di accompagnamento, non finanza agevolata in conto impianti.',
        ],
        'sistema_puglia' => [
            'name' => 'Sistema Puglia',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://www.sistema.puglia.it/portal/page/portal/SistemaPuglia/bandi',
            'active' => false,
            'note' => 'DISATTIVATA: robots.txt blocca i bot. Non e\' una perdita: Sistema Puglia e\' la piattaforma dove si PRESENTANO le domande, non dove si annunciano i bandi. Gli URL di procedura si ricavano dalle schede regionali.',
        ],
        'pugliasemplice' => [
            'name' => 'PugliaSemplice',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://pugliasemplice.sistema.puglia.it/home/',
            'active' => false,
            'note' => 'DISATTIVATA: single page application, l\'HTML contiene solo il title. E\' la piattaforma di presentazione domande per PIA/MiniPIA/Contratti di Programma, non una fonte-elenco.',
        ],
        'innovapuglia' => [
            'name' => 'InnovaPuglia',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://www.innovapuglia.it/',
            'active' => false,
            'note' => 'DISATTIVATA: robots.txt blocca i bot. Gestisce EmPULIA (gare d\'appalto) e opera come Organismo Intermedio dietro avvisi gia\' pubblicati su regione.puglia.it: nessuna perdita di copertura.',
        ],
        'gal_valle_ditria' => [
            'name' => 'GAL Valle d\'Itria',
            'level' => 'gal',
            'type' => 'rss',
            'url' => 'https://www.galvalleditria.it/leader-2023-2027/bandi.html?format=feed&type=rss',
            'active' => true,
            'fetch_detail' => true,
            'note' => 'VERIFICATO 17/10/2026. Joomla, non WordPress: niente /feed ne\' wp-json. Usare QUESTO feed di sezione, non quello di root che torna vuoto. In provincia di Taranto copre solo MARTINA FRANCA (gli altri comuni sono Cisternino, Fasano, Locorotondo).',
        ],
        'gal_luoghi_del_mito' => [
            'name' => 'GAL Luoghi del Mito e delle Gravine',
            'level' => 'gal',
            'type' => 'html_auto',
            'url' => 'https://luoghidelmito.it/bandi-e-avvisi/bandi-attivi',
            'active' => true,
            'fetch_detail' => true,
            'note' => 'ATTENZIONE: il 17/10/2026 il sito restituiva HTTP 503 per ore. Il GAL e\' attivo e finanziato (5,5 mln, SSL 2023-2027), quindi la fonte va tenuta accesa e monitorata: se fallisce per giorni, telefonare allo 099 2217754. Copre Castellaneta, Ginosa, Laterza, MASSAFRA, MOTTOLA, Palagianello, Palagiano. URL dedotta dagli indici di ricerca, mai verificata aprendola: da correggere al primo giro utile.',
        ],
        'csr_puglia_bandi' => [
            'name' => 'CSR Puglia - bandi sviluppo rurale',
            'level' => 'regionale',
            'type' => 'html_auto',
            'url' => 'https://csr.regione.puglia.it/bandi',
            'active' => true,
            'fetch_detail' => true,
            'only_calls' => true,
            'note' => 'VERIFICATO 17/10/2026. Liferay, nessun feed. Pubblica SOLO le misure regionali, non i bandi dei singoli GAL: quelli vanno presi dai siti dei GAL. Ha sostituito psr.regione.puglia.it, che e\' fermo al 2023.',
        ],
    ],

];
