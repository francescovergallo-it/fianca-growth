# Architettura

FIANCA Growth è un modulo dell'ecosistema FIANCA di Growth Solution
Technology. Serve uno studio di consulenza che segue aziende su due fronti:
le **commesse del Metodo 4A** (ascolto, analisi, azioni, assistenza) e le
**pratiche di finanza agevolata** (bandi, domande, rendicontazione).

Questo documento spiega **dove sta cosa e perché**. Le regole di accesso
stanno in `RUOLI_E_PERMESSI.md`, la finanza agevolata in
`FINANZA_AGEVOLATA.md`, l'assistente in `ASSISTENTE_AI.md`.

## Lo stack

| Cosa | Scelta |
| --- | --- |
| Backend | Laravel 13, PHP 8.3 |
| Frontend | Inertia.js + Vue 3 + Tailwind, pagine server-driven |
| Database | SQLite in sviluppo, MariaDB in produzione |
| AI | Gemini via `AiGateway`; contratto `AiProvider` per passare a Vertex AI |
| File | disco privato `local`; Google Drive per le cartelle condivise |
| Qualità | Pint, Larastan/PHPStan, PHPUnit 12 |

Inertia e non una SPA con API separate: con una sola interfaccia e un solo
consumatore, un'API REST significherebbe scrivere e autorizzare ogni risorsa
due volte. Le pagine ricevono i dati dal controller, già filtrati.

## Le quattro regole che valgono in tutto il codice

### 1. Controller sottili, logica nei Domain Service

Un controller valida, autorizza, chiama un service e rende una pagina. Non
contiene regole di dominio e non scrive mai direttamente sui modelli
quando esiste un service.

La ragione è concreta: **ogni dato ha un solo punto di scrittura**, quindi un
invariante si garantisce in un posto. `TimeEntryService` controlla che
l'azione appartenga alla commessa; `ClientDocumentService` verifica il MIME
reale e calcola l'hash; `GrantApplicationStateMachine` decide quali
transizioni sono ammesse. Spargere questi controlli nei controller
significherebbe che il secondo form, o l'import massivo, li dimentica.

### 2. Il filtro di visibilità sta nella query

```php
GrantApplication::query()->visibleTo($user)        // elenchi
GrantApplication::query()->where('client_id', $user->client_id)  // Area Cliente
```

E non:

```php
$model = GrantApplication::findOrFail($id);
abort_unless($model->client_id === $user->client_id, 403);
```

Le due versioni si comportano identicamente **oggi**. La differenza è che la
seconda ha il controllo su una riga separata, che si può dimenticare
aggiungendo un metodo nuovo.

### 3. Gli enum sono l'unica fonte di verità

20 enum in `app/Enums`. Uno stato, una gravità, un tipo di avviso non sono
stringhe libere: i filtri delle pagine, le etichette e le transizioni si
generano da lì. Una stringa libera produce un valore fantasma che nessuno
cerca mai, e si scopre mesi dopo quando un filtro restituisce zero righe.

Gli enum portano con sé anche le **etichette per il cliente**
(`clientLabel()`, `clientDescription()`): «in_istruttoria» non dice niente a
un imprenditore, e tradurlo in una pagina Vue vorrebbe dire tradurlo in sei.

### 4. Negazione per default

Le policy negano ciò che non prevedono; l'admin passa da un unico
`Gate::before`. `users.role` ha default **NULL**: un utente creato senza
ruolo non accede a nulla.

## La forma del progetto

```
app/
  Enums/              20 enum: stati, gravità, tipi, ruoli
  Http/
    Controllers/      58 controller sottili
      ClientArea/     perimetro separato del cliente
    Middleware/       role, resource.access, privacy.ack, attivazione, password
    Requests/         validazione + authorize() PRIMA della validazione
    Resources/
      ClientArea/     API Resource con ALLOWLIST dei campi
  Models/             77 modelli; scope #[Scope], relazioni, enum nei cast
  Policies/           6 policy: Client, Project, GrantApplication,
                      GrantProgram, ClientDocument, User
  Services/
    Ai/               gateway, redazione PII, provider
      Assistant/      catalogo strumenti + orchestrazione
    Alerts/           motore avvisi e scadenze
    Audit/            registro azioni
    Calendar/         Google Calendar
    ClientArea/       testi versionati e accettazioni
    Documents/        archivio, carta intestata, richieste, scanner (hook)
    Drive/            Google Drive
    Grants/           catalogo bandi, pratiche, piano, spese, bussola,
                      rendicontazione, opportunità, onboarding, cruscotto
    Invoices/         FatturaPA (parser locale) e connettori
    Invoicing/        consegna a FIANCA Hub: qui NON si emettono fatture
    Mandates/         mandati, compensi, voci da fatturare, incassi
    Messaging/        conversazioni con il cliente, posta in arrivo
    Sales/            attribuzione del fatturato, obiettivi, riconciliazione
    Monitoring/       previsto contro effettivo
    Notifications/    notifiche dell'Area Cliente
    Projects/         ore lavorate
    Settings/         configurazioni a database
    Telegram/         canale e agente
    Tenancy/          contesto studio e isolamento
    Users/            provisioning e inviti
    Work/             attività dell'istruttoria e carico di lavoro
  Jobs/               7 job: AI e Drive, mai in sincrono
  Console/Commands/   24 comandi
database/migrations/  81 migrazioni, ognuna con down()
resources/js/Pages/   66 pagine Vue
```

## I tre perimetri

La piattaforma ha **tre insiemi di pagine** con regole diverse, e la
separazione è strutturale e non di stile.

### Pagine interne (staff)

`/dashboard`, `/clients`, `/projects`, `/pratiche`, `/bandi`, `/avvisi`,
`/cruscotto`, `/assistente`. Filtrate da `visibleTo($user)`; le rotte con
`{project}`, `{client}` o `{grantApplication}` passano dal middleware
`resource.access`.

### Area Cliente

`/area-cliente/*`, controller dedicati, `ClientLayout.vue` mobile-first.

**Nessun id di cliente negli URL**, di proposito: ogni query filtra su
`auth()->user()->client_id`, e ciò che appartiene a un'altra azienda non
esiste. Non c'è niente da manipolare.

Ogni risposta passa da una API Resource con **allowlist** dei campi. Con una
denylist, ogni colonna aggiunta domani a `grant_applications` finirebbe
automaticamente sotto gli occhi del cliente; con un'allowlist non esce finché
qualcuno non la nomina.

### Assistente AI

`/assistente`. Il modello non legge il database: nomina uno strumento del
catalogo e PHP esegue, applicando `visibleTo`. Vedi `ASSISTENTE_AI.md`.

## Il doppio binario: Metodo 4A e finanza agevolata

Due domini che condividono il cliente e restano distinti.

| | Metodo 4A | Finanza agevolata |
| --- | --- | --- |
| Entità | `Project` (commessa) | `GrantApplication` (pratica) |
| Unità di lavoro | fasi, azioni, interventi | stati della pratica, documenti, spese |
| Domanda | «come va la commessa e chi ci lavora» | «cosa devo sbloccare sulle pratiche» |
| Pagina d'insieme | `/dashboard` | `/cruscotto`, piu' `/capitoli-spesa` |

Sono due cruscotti e non uno: rispondono a domande diverse, e metterli insieme
avrebbe prodotto una pagina che non risponde bene a nessuna delle due.

Il ponte fra i due è `PlanVarianceService`, che confronta previsto ed
effettivo su entrambi — azioni e giornate da una parte, scadenze e spesa
dall'altra — ed è ciò che l'assistente AI spiega.

La migrazione `projects` → `grant_applications` (fase 3.2) è **idempotente** e
reversibile a specchio: `down()` cancella solo le righe con
`migrated_from_*`, e le colonne vecchie restano finché la fase 3 non è
validata in produzione.

## Dove passano le cose che possono far danno

Ogni operazione che può uscire dal server o perdere dati ha **un solo
passaggio obbligato**, e un test che verifica che sia l'unico.

| Operazione | Punto obbligato | Cosa garantisce |
| --- | --- | --- |
| Chiamata AI | `AiGateway` | Blocco del ruolo client, autorizzazione dell'azienda, redazione PII, rate limit, registrazione in `ai_interactions` |
| Creazione utenti | `UserProvisioningService` | Nessun controller istanzia `User` o chiama `Hash::make()` |
| Documenti del cliente | `ClientDocumentService` | MIME reale (non l'estensione), limite dimensione, hash, versioni, hook antivirus |
| Ore lavorate | `TimeEntryService` | L'azione appartiene alla commessa |
| Stato pratica | `GrantApplicationStateMachine` | Transizioni ammesse e precondizioni |
| Avvisi | `AlertEngine` | Deduplica per chiave, chiusura automatica |
| Notifiche al cliente | `ClientNotifier` | Testo già scritto per il cliente, fan-out per destinatario, idempotenza |
| Letture dell'assistente | `ToolRegistry` | Il catalogo è il limite; `visibleTo` su tutto |
| Configurazioni | `SettingsManager` | Segreti cifrati, mai restituiti in chiaro |

`AiGatewayTest::test_nessun_service_chiama_il_provider_direttamente` fallisce
se qualcuno reintroduce una chiamata HTTP sparsa. Lo stesso vale per il
provisioning utenti.

## I lavori lunghi stanno nei job

AI e Google Drive non vengono chiamati in sincrono da una richiesta web: un
documento che Gemini legge in venti secondi diventa un timeout, e un errore di
rete diventa un 500 su un form compilato a mano.

I quattro job in `app/Jobs` usano `tryGenerate()`, che ritorna `null` invece
di sollevare: un errore AI non deve far fallire l'intera elaborazione.

## I comandi schedulati

| Quando | Comando | Cosa fa |
| --- | --- | --- |
| — | `app:sync-visure-from-drive` | Visure nuove da Drive: **non più pianificato** dal 29/11/2026, l'AI si usa solo su richiesta |
| 02:30 | `fianca:sync-notion` | Riallineamento verso Notion dei clienti con sincronizzazione attiva |
| 02:50 | `fianca:import-notion` | Note di riunione e anagrafiche da Notion |
| 03:15 | `fianca:prune-ai-data` | Retention: interazioni oltre 12 mesi, file intermedi oltre 90 giorni |
| 07:00 | `fianca:refresh-grant-alerts` | Ricalcolo avvisi + allineamento notifiche cliente |
| 07:45 | `app:verify-platform-storage-integrity` | Cartella dei documenti e chiave di Google Drive, se collegato |
| 08:00 (lun-ven) | `fianca:send-alert-digest` | Coda di lavoro agli operatori |
| 08:30 | `app:send-action-reminders` | Promemoria azioni |
| 08:45 (lun-ven) | `fianca:send-client-digest` | Riepilogo giornaliero ai clienti |
| lunedì 06:30 | `fianca:match-opportunities` | Abbinamento bisogni / bandi |
| lunedì 07:30 | `fianca:send-plan-variance-digest` | Riepilogo settimanale previsto/effettivo |

L'import da Notion gira **dopo** il riallineamento in uscita: il
riconoscimento del cliente su una nota usa anche la relazione verso la *nostra*
pagina, e quella pagina la crea l'uscita.

L'ordine non è casuale: gli avvisi si ricalcolano alle 07:00 **prima** del
digest delle 08:00, altrimenti ogni mattina si manderebbe la situazione del
giorno prima. Il digest dei clienti arriva dopo quello dello staff, così un
cliente che risponde subito trova qualcuno che sa di cosa sta parlando.

### Code di lavoro contro riepiloghi di stato

Una distinzione che ritorna in tre punti:

- una **coda di lavoro** vuota non si manda (avvisi, notifiche cliente): una
  mail quotidiana «tutto a posto» insegna a ignorare il mittente proprio nei
  giorni in cui conta;
- un **riepilogo di stato** si manda comunque (settimanale previsto/effettivo):
  «settimana in ordine, nessun ritardo» è informazione, e la conferma è metà
  del valore.

## Configurazione: tre livelli

1. **`.env`** — segreti e ambiente. Mai letti fuori da `config/`.
2. **`config/*.php`** — `fianca` (prodotto, AI, monitoraggio, TLS), `finanza`
   (parametri della finanza agevolata), `owner_company` (lo studio),
   `interventions`.
3. **`app_settings`** a database, via `SettingsManager` — precedenza sul file
   di configurazione, modificabile dall'Area Configurazioni. I segreti sono
   cifrati con la `APP_KEY` e non tornano mai in chiaro al frontend.

Dal 18/11/2026 le impostazioni sono **per studio**: ogni riga di
`app_settings` appartiene a uno studio o alla piattaforma (`'*'`, la riserva
per tutti), e la precedenza va dal più specifico — studio → piattaforma →
`.env`. Lo scope di ogni gruppo (chi può cambiare cosa) è dichiarato in
`SettingsRegistry`, e il default di una voce nuova è «solo piattaforma»:
nasce riservata e se serve si apre. Vedi `MULTI_TENANT.md`.

Le **regole normative non stanno nel codice**. Percentuali, massimali,
intensità di aiuto, cumulabilità e scadenze dei bandi sono **dati** nel
catalogo (`grant_programs` e tabelle collegate): una regola scritta in PHP
richiede un rilascio per ogni bando nuovo, e nessuno sa più da dove viene un
numero. Vedi `FINANZA_AGEVOLATA.md` §5.

I **testi dell'Area Cliente** (guida, informativa privacy, consenso AI) sono
dati versionati in `client_area_texts`, scritti dall'amministratore: le
spiegazioni cambiano dopo un mese di telefonate coi clienti, e l'informativa
la scrive il titolare del trattamento.

## Dati personali e AI

`PiiRedactor` maschera codici fiscali, IBAN, email, telefoni, indirizzi e
numeri di documento prima che il prompt esca dal server; `ai_interactions`
registra **il prompt già mascherato**, cioè quello che è davvero uscito.

I documenti interi (visure, bilanci, fatture in PDF) non si possono
mascherare: partono così come sono. Per questi, e dal 20/12/2026 per ogni
richiesta che riguarda un'azienda, serve `clients.ai_processing_consent`. Il consenso prestato dal cliente nell'Area
Cliente registra l'**utente cliente** come autore, distinguendolo da quello
registrato da un operatore. Vedi `AI_E_DATI_PERSONALI.md`.

Le fatture elettroniche si leggono **interamente in locale**: una fattura è un
documento strutturato, e mandarla a un modello farebbe uscire la contabilità
di un'azienda senza alcun guadagno.

## Test: cosa si presidia e come

754 test. Quelli che contano non verificano che una funzione restituisca il
valore giusto, ma che **una proprietà non si possa perdere aggiungendo
codice**:

| Test | Proprietà |
| --- | --- |
| `Security/RouteCoverageTest` | Enumera tutte le rotte con `{project}`, `{client}`, `{grantApplication}` e fallisce su una rotta nuova non protetta. Verifica anche che `GUARDED_PARAMETERS` e l'elenco del test non divergano |
| `ClientArea/ClientAreaIsolationTest` | Attraversa ricorsivamente ogni payload dell'Area Cliente cercando chiavi vietate **e** sentinelle piantate nel database. Enumera dal router ogni rotta `client-area.*` con un parametro: una rotta nuova entra da sola nel test |
| `Ai/AssistantToolIsolationTest` | Gira su **tutti** gli strumenti dell'assistente con un data provider costruito dalla costante del registro. Include uno strumento scritto volutamente senza filtro, per verificare che la classe base lo fermi |
| `Grants/GrantDashboardTest` | Confronta **tutti** i contatori del cruscotto fra admin ed editor assegnato a una sola azienda: un widget nuovo senza filtro fa coincidere i due numeri e il test cade |
| `Security/AiGatewayTest` | Nessun service chiama il provider direttamente |
| `Security/UserProvisioningTest` | Il service è l'unico punto di creazione utenti |

Il motivo di questa forma: **un numero sbagliato per eccesso non sembra
sbagliato**. Un widget che mostra i dati di dieci clienti invece di tre, o un
assistente che racconta un'azienda in più, producono risposte plausibili che
nessuno ricontrolla. Un test che enumera e confronta è l'unica difesa.

`phpunit.xml` imposta `memory_limit` a 512M: la suite superava il default di
128M a metà esecuzione, con un errore che non somigliava a un problema di
memoria.

### La baseline di PHPStan

87 errori preesistenti, concentrati in `SurveyController`,
`ListeningProcessImporter`, `ProjectController`, `ProcessController`. Non si
sommano: ogni fase verifica di non aggiungerne. Oggi sono **86**, perché le
annotazioni di tipo aggiunte a `ProjectPhase` e `Intervention` ne hanno
risolto uno.

## Convenzioni

- Codice, tabelle e colonne in **inglese**; testo dell'interfaccia e
  commenti in **italiano**.
- Ogni migrazione ha un `down()` che funziona. Le migrazioni di dati sono
  idempotenti.
- Gli scope dei modelli usano l'attributo `#[Scope]`.
- `scopeBindings()` richiede sul genitore una relazione chiamata
  `Str::plural(Str::camel($parametro))`: `{clientDocument}` sotto `{client}`
  vuole `Client::clientDocuments()`. Il nome non è arbitrario.
- `authorize()` nelle FormRequest gira **prima** della validazione: un
  controllo nel controller gira dopo, e un utente senza permessi riceverebbe
  un 302 di validazione invece di un 403.

## Cosa non c'è, e perché

- **Nessuna API pubblica.** Una sola interfaccia e un solo consumatore:
  un'API REST significherebbe autorizzare ogni risorsa due volte. I
  connettori per i gestionali esterni sono predisposti come interfacce
  (`InvoiceSourceConnector`), non come endpoint.
- **Nessuna registrazione pubblica.** `fianca.registration_enabled` è
  `false`: le rotte `register` non vengono nemmeno dichiarate. Gli utenti
  nascono da un admin o da un invito monouso.
- **Nessun multi-tenant attivo.** `fianca.tenancy_enforced` (default `false`)
  accende un global scope su `tenant_id`. I test coprono entrambi gli stati.
- **Nessun text-to-SQL.** L'assistente usa un catalogo di strumenti. Il
  livello 2 previsto dalla specifica (view `ai_v_*` in sola lettura) non è
  implementato: con dodici strumenti che coprono le domande attese, aggiunge
  soprattutto superficie di attacco — è l'unico punto dove un prompt
  potrebbe influenzare una query. Decisione aperta per il committente.

## Dove guardare per cambiare qualcosa

| Devo… | Guarda |
| --- | --- |
| aggiungere una rotta su una commessa | `RUOLI_E_PERMESSI.md` → «Aggiungere una rotta su una commessa» |
| aggiungere una risorsa legata a un cliente | `FINANZA_AGEVOLATA.md` → due elenchi da aggiornare insieme |
| cambiare una regola di bando | il catalogo, non il codice |
| capire su cosa si sta spendendo in tutto lo studio | `FINANZA_AGEVOLATA.md` → `/capitoli-spesa`; i numeri vengono dallo stesso servizio della bussola, di proposito |
| cambiare un testo dell'Area Cliente | Configurazioni → Testi dell'Area Cliente |
| aggiungere una lettura all'assistente | una classe in `Ai/Assistant/Tools` + una riga in `ToolRegistry::CLASSES` |
| cambiare cosa si legge da una fattura o da un bilancio | `ESTRAZIONE_DOCUMENTI.md` |
| aggiungere un'elaborazione AI | `AI_E_DATI_PERSONALI.md` → «Aggiungere una nuova elaborazione AI» |
| cambiare dove viene elaborata una richiesta AI | `AI_E_DATI_PERSONALI.md` -> `FIANCA_AI_PROVIDER` (`gemini_api` o `vertex_ai`) |
| toccare l'appuntamento di onboarding sul calendario | `INTEGRAZIONE_CALENDAR.md` |
| cambiare la struttura delle cartelle su Drive | `ARCHIVIO_DRIVE.md` -> `DriveFolderBlueprint` (la struttura e' un dato) |
| cambiare cosa esce sul canale Telegram | `CANALE_TELEGRAM.md` -> `ChannelPolicy` e `AssistantChannel` |
| cambiare cosa esce o entra da Notion | `INTEGRAZIONE_NOTION.md` → mappatura delle proprietà in `config/notion.php` |
| cambiare l'intestazione dei documenti | `CARTA_INTESTATA_E_PIANO.md` → `LetterheadService`; il logo con `fianca:studio-logo` |
| capire perché un import di piano ha scartato delle righe | `CARTA_INTESTATA_E_PIANO.md` → le righe scartate sono elencate una per una |
| registrare amministratori, soci o partecipazioni | `STRUTTURA_SOCIETARIA.md` |
| aggiungere uno studio o sospenderne uno | `MULTI_TENANT.md` → `fianca:tenants` |
| capire perché un dato non si vede | `MULTI_TENANT.md` → il filtro per studio, e `fianca:tenants --check` |
| chiedere un documento a un cliente e tenerne traccia | `RICHIESTE_DOCUMENTI.md` → il registro si chiude da solo quando il documento arriva |
| cambiare un listino o capire da dove viene una success fee | `MANDATO_E_COMPENSI.md` → le condizioni sono congelate sul mandato, non lette dal listino |
| capire perche' una pratica non si presenta | i blocchi in `GrantApplicationStateMachine::blockers()`, mandato compreso |
| cambiare le attività di un'istruttoria o le loro scadenze | `ISTRUTTORIA.md` → la pagina del bando per quelle sue, `/modelli-attivita` per i generici; le date si calcolano a ritroso dalla data di riferimento |
| capire chi è carico e chi no | `ISTRUTTORIA.md` → `WorkloadService`; il carico è in peso, la percentuale solo se la capacità è dichiarata |
| registrare un incasso o leggere il quadro contabile | `ISTRUTTORIA.md` → `CollectionService`; conferma il supervisore, e atteso ≠ ricevuto |
| far partire il lavoro solo a pagamento ricevuto | `ISTRUTTORIA.md` → `FIANCA_WORK_REQUIRES_PAID_SETUP` |
| fatturare un mandato | `ISTRUTTORIA.md` → la fattura la emette FIANCA Hub; qui si consegna con `fianca:billing-handoff` |
| capire chi ha venduto cosa, o dove siamo con gli obiettivi | `PERFORMANCE_E_INCASSI.md` → l'attribuzione si scrive quando la voce nasce, e un anno chiuso non si muove |
| far diventare «incassato» un bonifico dell'estratto conto | `PERFORMANCE_E_INCASSI.md` → l'AI trascrive, PHP abbina, il supervisore conferma |
| rispondere a un cliente, o capire cosa gli e' stato detto | `CONVERSAZIONI.md` → il filo sta sulla pratica, e tutto quello che c'e' dentro il cliente lo vede |
| collegare le email dei clienti | `CONVERSAZIONI.md` → `[CHIEDERE]`: l'innesto c'e', manca la decisione su come arrivano |
| mettere in produzione | la checklist di go-live |

## I flussi documentali di rendicontazione (26/11/2026)

Dieci fasi, dal brief sui flussi documentali. La documentazione sta in:

- [TASSONOMIA_SPESE.md](TASSONOMIA_SPESE.md) - il censimento delle spese
- [RENDICONTAZIONE.md](RENDICONTAZIONE.md) - ciclo documentale, variazioni,
  abbinamento, pagamenti, titoli tecnici, integrazioni, output, deleghe
- [PROVA_ABBINAMENTI.md](PROVA_ABBINAMENTI.md) - la prova su pratica reale
- [DOMANDE_APERTE_RENDICONTAZIONE.md](DOMANDE_APERTE_RENDICONTAZIONE.md) - le
  decisioni che non si prendono scrivendo codice
