# Ruoli e permessi

## I sei ruoli

| Ruolo | Nome in pagina | Visibilità | Cosa può fare |
|---|---|---|---|
| `superadmin` | Superamministratore | **Tutti gli studi** | Tutto quello che fa un admin, più la gestione degli studi e dei superamministratori. È il nostro ruolo, non quello del cliente. |
| `admin` | Amministratore studio | **Tutti** i clienti del suo studio | Tutto dentro il suo studio: utenti e ruoli, assegnazioni, Area Configurazioni, registro azioni, export massivi. |
| `supervisor` | Supervisore | **Tutti** i clienti del suo studio | Vede e **corregge** l'intero portafoglio, verifica il lavoro degli operatori, vede il carico di ognuno. **Non** gestisce utenti né configurazioni. |
| `editor` | Operatore | Solo i clienti **assegnati** | Crea e modifica clienti, commesse e dati operativi sui clienti assegnati. Avvia elaborazioni AI. Export singoli e massivi. |
| `viewer` | Visualizzatore | Solo i clienti **assegnati** | Sola lettura. Export della singola commessa sì, export aggregati di dashboard **no**. |
| `client` | Cliente | Solo la **propria** azienda | Soltanto l'Area Cliente (`/area-cliente`). Non entra in nessuna pagina interna. Non avvia mai elaborazioni AI. |
| *(nessun ruolo)* | — | Nessuna | Niente: resta sulla pagina "Account in attesa di abilitazione". |

**I valori restano in inglese, i nomi visibili sono in italiano.** `editor` si
chiama «Operatore» in pagina da sempre. Rinominare anche il valore a database
avrebbe richiesto di riscrivere quaranta stringhe `role:...` nelle rotte, e una
stringa dimenticata in un gruppo di scrittura non dà errore: apre una rotta a
chi non deve scriverci.

### Perché esiste il supervisore

È il ruolo che **vede tutto senza amministrare niente**. Un operatore vede solo
i clienti che gli sono stati assegnati, e un controllo che vede solo quello che
gli è stato dato non è un controllo: non sa di quello che non gli è arrivato.
Per questo `visibleClientIds()` gli restituisce `null` — nessun limite — ma
`Gate::before` **non** lo abilita: le abilità gliele concedono le policy una
per una, così la gestione degli accessi resta all'amministratore.

Il supervisore **può scrivere**. Un ruolo che segnala l'errore senza poterlo
correggere costringe a passare da un'altra persona per ogni virgola, e il
controllo salta per stanchezza.

### Perché un admin non può nominare un superadmin

Il superadmin vede **tutti** gli studi. Se un amministratore di studio potesse
assegnarsi quel ruolo da una tendina, l'isolamento fra studi sarebbe una
cortesia e non una barriera. Due controlli, non uno:

- `UserRole::assignableValuesFor()` esclude `superadmin` dalla convalida di
  creazione, modifica e invito — non solo dalla tendina, perché la tendina si
  aggira con una richiesta scritta a mano;
- `Gate::before` **si tira indietro** quando l'oggetto dell'azione è un utente
  superadmin e chi agisce non lo è: senza, l'admin non potrebbe darsi il ruolo
  ma potrebbe modificare il superadmin che già esiste — cambiargli l'email,
  reimpostargli la password — ed entrare da lì. In quel caso risponde
  `UserPolicy`, che nega.

Con quella regola sola, però, il **primo** superadmin non esisterebbe mai: una
porta chiusa dall'interno e senza chiave fuori. La chiave è
`php artisan fianca:promote-superadmin <email>` (e `--revoke` per tornare
indietro), che richiede l'accesso al server — la barriera giusta per
un'operazione che dà visibilità su tutti gli studi. Il comando **rifiuta di
revocare l'ultimo superadmin**: senza nessuno, nominarne un altro
dall'interfaccia diventa impossibile, e chi se ne accorge potrebbe non avere
accesso alla macchina. Ogni nomina finisce nel registro azioni.

Il default di `users.role` è **NULL**: un utente creato senza ruolo esplicito
non accede a nulla finché un admin non lo abilita. Non è una svista, è il
comportamento voluto (`App\Http\Middleware\EnsureUserIsActivated`).

### Sotto-ruolo cliente (predisposizione)

`users.client_sub_role` può valere `client_owner` o `client_member`. La
colonna esiste e le policy la prevedono, ma **in questa fase tutti gli utenti
cliente sono equivalenti**: l'Area Cliente della Fase 4 non distingue i due
sotto-ruoli.

**[CHIEDERE]** Un `client_owner` può invitare i propri colleghi da sé, oppure
gli utenti cliente li crea sempre lo studio? Oggi li crea lo studio. La prima
ipotesi sposta fuori una decisione su chi vede i dati di un'azienda, quindi
richiede almeno un limite sul numero di inviti e una notifica allo studio: non
è il solo riuso della colonna.

## Come si decide la visibilità

Un solo punto, usato da liste, dashboard, export e select dei form:

```php
Project::query()->visibleTo($request->user())
Client::query()->visibleTo($request->user())
```

| Ruolo | Risultato di `visibleClientIds()` |
|---|---|
| `superadmin`, `admin`, `supervisor` | `null` = nessun limite |
| `editor`, `viewer` | gli ID in `client_user_assignments` |
| `client` | `[users.client_id]` |
| senza ruolo | `[]` = nessuno |

## Matrice ruolo × azione

Legenda: ● consentito · ○ solo sui clienti assegnati · ✗ negato

| Azione | admin | supervisore | operatore | visualizz. | cliente |
|---|:--:|:--:|:--:|:--:|:--:|
| **Dashboard** |  |  |  |  |  |
| Vedere la dashboard | ● | ● | ○ | ○ | ✗ |
| Salvare preset filtri | ● | ● | ● | ● | ✗ |
| Export CSV/XLSX dashboard | ● | ● | ● | ✗ | ✗ |
| **Clienti** |  |  |  |  |  |
| Elenco clienti | ● | ● | ○ | ○ | ✗ |
| Scheda cliente | ● | ● | ○ | ○ | ✗ |
| Creare cliente | ● | ● | ● | ✗ | ✗ |
| Modificare / eliminare cliente | ● | ● | ○ | ✗ | ✗ |
| Registrare il consenso AI | ● | ● | ○ | ✗ | ✗ |
| **Commesse** |  |  |  |  |  |
| Elenco e scheda commessa | ● | ● | ○ | ○ | ✗ |
| Creare / modificare / eliminare | ● | ● | ○ | ✗ | ✗ |
| Board azioni (lettura) | ● | ● | ○ | ○ | ✗ |
| Board azioni (modifica) | ● | ● | ○ | ✗ | ✗ |
| Ascolto, censimento, processi, interventi, compliance (lettura) | ● | ● | ○ | ○ | ✗ |
| Gli stessi in scrittura | ● | ● | ○ | ✗ | ✗ |
| Export PDF/Word di una commessa | ● | ● | ○ | ○ | ✗ |
| Inviare email al cliente | ● | ● | ○ | ✗ | ✗ |
| Avviare elaborazioni AI | ● | ● | ○ | ✗ | ✗ |
| **Assistente AI** |  |  |  |  |  |
| «Chiedi a FIANCA Growth» | ● | ● | ○ | ○ | ✗ |
| Leggere le conversazioni di un altro utente | ✗ | ✗ | ✗ | ✗ | ✗ |
| **Ore lavorate** |  |  |  |  |  |
| Registrare, modificare, eliminare ore | ● | ● | ○ | ✗ | ✗ |
| **Cruscotto finanza agevolata** |  |  |  |  |  |
| Cruscotto `/cruscotto` | ● | ● | ○ | ○ | ✗ |
| Carico per operatore | ● | ● | ✗ | ✗ | ✗ |
| Salvare i filtri dell'elenco pratiche | ● | ● | ● | ● | ✗ |
| **Avvisi** |  |  |  |  |  |
| Pagina interna `/avvisi` | ● | ● | ○ | ○ | ✗ |
| **Area Cliente** |  |  |  |  |  |
| Home `/area-cliente` | ✗ | ✗ | ✗ | ✗ | ● |
| Centro notifiche, guida, privacy | ✗ | ✗ | ✗ | ✗ | ● |
| Richiesta di approfondimento | ✗ | ✗ | ✗ | ✗ | ● |
| Prestare o revocare il consenso AI | ✗ | ✗ | ○ | ✗ | ● (per la propria azienda) |
| Testi dell'Area Cliente (guida, informativa, consenso) | ● | ✗ | ✗ | ✗ | ✗ |
| Dettaglio pratica | ✗ | ✗ | ✗ | ✗ | ● (solo le proprie) |
| Archivio documenti, caricamento e download | ✗ | ✗ | ✗ | ✗ | ● (solo i propri) |
| Caricare fatture su una pratica ammessa | ✗ | ✗ | ✗ | ✗ | ● (solo le proprie) |
| Rispondere a un'opportunità inviata | ✗ | ✗ | ✗ | ✗ | ● (solo le proprie) |
| **Verificare** un documento | ● | ● | ○ | ✗ | ✗ |
| **Amministrazione** |  |  |  |  |  |
| Gestione utenti e ruoli | ● | ✗ | ✗ | ✗ | ✗ |
| Assegnare clienti a operatore/visualizzatore | ● | ✗ | ✗ | ✗ | ✗ |
| Inviti (invio, rinvio, annullamento) | ● | ✗ | ✗ | ✗ | ✗ |
| Area Configurazioni | ● | ✗ | ✗ | ✗ | ✗ |
| Registro azioni | ● | ✗ | ✗ | ✗ | ✗ |
| **Secondo fattore (2FA)** |  |  |  |  |  |
| Obbligatorio | ● | ● | ● | ✗ | ✗ |
| Configurarlo e rigenerare i codici di recupero | ● | ● | ● | ● | ● |
| Disattivarlo sul proprio account | ✗ | ✗ | ✗ | ● | ● |
| Sbloccare un altro utente | ● | ✗ | ✗ | ✗ | ✗ |
| **Profilo** |  |  |  |  |  |
| Modificare il proprio profilo e password | ● | ● | ● | ● | ● |

Nota sul viewer: l'export della singola commessa è ammesso, quello aggregato
di dashboard no. È una scelta del committente, codificata nelle due abilità
distinte `export` e `exportBulk` di `ProjectPolicy` e `ClientPolicy`.

## Dove sono scritti i permessi

| Livello | File | Ruolo |
|---|---|---|
| Ruoli, **gruppi** e capacità | `app/Enums/UserRole.php` | Unica fonte di etichette, gruppi (`staff`, `write`, `admin`, `client`), `canWrite()`, `isScopedToAssignments()`, `seesFullPortfolio()` |
| Visibilità | `Project::visibleTo()`, `Client::visibleTo()` | Filtro delle query |
| Autorizzazione | `app/Policies/*` | Negazione di default; l'admin passa da `Gate::before` |
| Accesso alla risorsa nell'URL | `app/Http/Middleware/EnsureProjectAccess.php` (alias `resource.access`) | Su **tutte** le rotte con `{project}` o `{client}` |
| Lettura vs scrittura | `app/Http/Middleware/EnsureUserRole.php` (alias `role`) | Gruppi di rotte in `routes/web.php` |
| Validazione degli ID | `app/Http/Requests/Concerns/AuthorizesProjectWrite.php` | Un ID di cliente non visibile viene rifiutato in validazione |
| Utente non abilitato | `EnsureUserIsActivated` | Senza ruolo non si naviga |
| Cambio password obbligatorio | `ForcePasswordChange` | `must_change_password` |

Le policy **negano per default**: un'abilità non prevista è vietata, non
permessa. L'admin è abilitato in un unico punto (`Gate::before`).

## I permessi della rendicontazione (26/11/2026)

Il brief sui flussi documentali di rendicontazione chiede tre permessi nuovi.
Due esistono come comportamento, uno **non esiste di proposito**.

### Gestione del catalogo delle spese

Il **censimento delle spese** (tassonomia e ammissibilità per bando) lo
**scrive l'amministrazione** e lo consulta tutto il personale. È la stessa
scelta già fatta per il catalogo dei bandi, e per lo stesso motivo: una
sottocategoria classificata male, o un'ammissibilità sbagliata, non si vede
subito — si vede in rendicontazione, su tutte le pratiche collegate insieme.
Allargare il permesso dopo è una riga; riparare un catalogo corrotto no.

Nel codice è l'abilità `manageCatalog` della policy dei bandi: un'abilità
senza modello, perché riguarda il catalogo nel suo insieme. Fino al 27/11/2026
quei punti chiamavano `update` con la sola classe, che vuole un bando preciso:
per chi non era admin la risposta era un errore del server (500) invece di un
«non hai il permesso» (403). Copre censimento e tolleranze.

**[CHIEDERE]** Il brief prevede un permesso dedicato «gestione catalogo» per
chi non è amministratore. Serve una decisione su **chi lo riceve**: oggi i ruoli
sono admin / supervisor / editor / viewer, e assegnarlo da sé significherebbe
dare a qualcuno la scrittura su un catalogo che regge la rendicontazione di
tutte le pratiche.

### Verifica degli estratti conto

Gli estratti conto sono **documenti sensibili**: contengono i movimenti di un
conto aziendale. Oggi valgono le regole generali dei documenti del cliente —
accesso a chi vede la pratica, download registrato in `audit_logs` — e c'è un
controllo in più al caricamento: un estratto conto che contiene ancora un
**livello di testo** viene rifiutato, perché i movimenti coperti con rettangoli
neri si possono selezionare e copiare (vedi `RedactionGuard`).

**[CHIEDERE]** se la verifica degli estratti conto debba essere un permesso a
sé, più stretto della visibilità sulla pratica.

### `signature.use` — il permesso dedicato (dal 27/11/2026)

Dopo il parere legale il committente ha autorizzato due usi di timbro e firma
grafica del cliente: conservarli e apporli a moduli generati dalla piattaforma.
Il permesso è un flag sull'utente (`can_use_client_signatures`), concesso
dall'amministrazione dalla scheda dell'utente con un atto a sé, registrato
nell'audit, e solo a personale interno. `Gate::before` lo **esclude**: nemmeno
l'admin lo ha per ruolo. Senza il permesso si vede che timbro e firma ci sono,
non com'è fatta l'immagine, e non si applicano.

Oltre al permesso, ogni uso pretende una delega in vigore che lo autorizzi
esplicitamente e nomini l'operatore, e la sua conferma. Vedi
`docs/RENDICONTAZIONE.md`.

## Aggiungere una rotta su una commessa

Va dentro il gruppo `resource.access` di `routes/web.php`, nel sotto-gruppo
giusto:

```php
Route::middleware('resource.access')->scopeBindings()->group(function () {
    Route::middleware('role:staff')->group(function () {
        // lettura
    });

    Route::middleware('role:write')->group(function () {
        // scrittura
    });
});
```

**Si dichiara il gruppo, non l'elenco dei ruoli.** I quattro gruppi ammessi
sono `staff`, `write`, `admin` e `client`; quali ruoli ne fanno parte lo decide
`UserRole`, che è l'unico posto da cambiare quando se ne aggiunge uno. Un nome
di gruppo inesistente **solleva** invece di negare in silenzio — una rotta
protetta da un gruppo che non esiste sarebbe inaccessibile a tutti senza che il
motivo compaia da nessuna parte — e il test
`Security/RoleGroupsTest::test_nessuna_rotta_elenca_i_ruoli_a_mano` enumera le
rotte e fallisce se qualcuno torna a scrivere `role:admin,editor`.

Se la si mette fuori, **il test
`Tests\Feature\Security\RouteCoverageTest` fallisce**: enumera
`Route::getRoutes()` e verifica che ogni rotta con `{project}` o `{client}`
passi da `resource.access`.

`scopeBindings()` garantisce inoltre che i modelli figli appartengano davvero
alla commessa indicata nell'URL: un ID di un'altra commessa dà 404 prima di
entrare nel controller.

## Assegnare i clienti

Pagina **Utenti → Modifica**: per operatore e visualizzatore compare l'elenco
dei clienti con le caselle di assegnazione. Quali ruoli lo prevedano lo dice il
server (`needs_assignments` su ogni ruolo) e non un elenco ricopiato nel
componente Vue: ricopiato, resterebbe indietro al primo ruolo nuovo e il campo
sparirebbe per un ruolo che ne ha bisogno. Senza nessuna selezione l'utente non
vede alcun dato (ed è così che si disabilita di fatto un operatore senza
eliminarlo).

Due comportamenti da conoscere:

- **Un cliente creato da un editor gli viene assegnato subito**, altrimenti
  perderebbe l'accesso a quello che ha appena creato.
- **Cambiando ruolo le assegnazioni vengono rimosse** se il nuovo ruolo non
  le prevede (superadmin, admin, supervisore o cliente), per non lasciarle
  appese.

## Area Cliente: perche' e' un perimetro separato

L'Area Cliente non e' l'interfaccia interna con meno voci di menu. E' un
perimetro a se', e le tre scelte che lo rendono tale sono queste.

**Rotte, controller e layout separati.** Tutto sta sotto `/area-cliente/*`, in
`App\Http\Controllers\ClientArea\*`, con `ClientLayout.vue`. Il cliente non
apre mai una pagina interna: nessuna rotta interna lo ammette, e un test
automatico lo verifica su tutte.

**Nessun id di cliente negli URL.** Non c'e' `/area-cliente/clienti/{client}`:
ogni query filtra su `auth()->user()->client_id`. E il filtro sta **nella
query**, non in un controllo successivo:

```php
// Cosi':
$model = GrantApplication::query()
    ->where('client_id', $user->client_id)
    ->whereKey($application)
    ->firstOrFail();

// E non cosi':
$model = GrantApplication::findOrFail($application);
abort_unless($model->client_id === $user->client_id, 403);
```

Le due versioni si comportano identicamente **oggi**. La differenza e' che la
seconda ha il controllo su una riga separata, che si puo' dimenticare
aggiungendo un metodo nuovo. Nella prima, la pratica di un'altra azienda
semplicemente non esiste: la risposta e' 404, che fra l'altro non conferma
nemmeno che quell'id esista.

**Allowlist dei campi, non denylist.** Ogni risposta passa da una API Resource
che estende `App\Http\Resources\ClientArea\ClientAreaResource` e costruisce
il payload da un elenco esplicito.

Con una denylist, ogni colonna aggiunta in futuro a `grant_applications` o a
`expenses` finirebbe automaticamente sotto gli occhi del cliente, e nessuno se
ne accorgerebbe: il giorno in cui si aggiunge `internal_margin`, quel dato
esce. Con un'allowlist, una colonna nuova non esce finche' qualcuno non la
nomina.

`ClientAreaResource::forbiddenKeys()` e' la seconda rete: elenca cio' che non
deve comparire in **nessuna** risposta dell'Area Cliente, e il controllo gira
anche in produzione, non solo nei test. Una resource che esponesse una di
quelle chiavi solleva un'eccezione invece di rispondere: in produzione una
risposta mancante si nota subito, un dato uscito di troppo no.

### Cosa non arriva al cliente, e perche'

| Dato | Perche' resta dentro |
|---|---|
| Note interne (`internal_notes`, `notes`, `discard_reason`) | Sono il ragionamento dello studio, scritto per lo studio |
| `staff_message` degli avvisi | «Pratica ferma da 50 giorni» produce ansia senza dare niente da fare, e spesso la causa e' l'ente |
| Ore lavorate e importo dell'intervento | Il cliente ha un contratto, non un tariffario a consuntivo |
| Analisi AI e stato delle elaborazioni | E' materiale di lavoro non rivisto da una persona |
| `score` e `reasons` del matcher | «Compatibilita' 7,5» non significa niente per un imprenditore; arriva il messaggio scritto da un operatore |
| Percorsi su disco, `disk`, `file_hash`, id di Google Drive | Servono solo a chi volesse aggirare il controllo di accesso |
| Opportunita' non approvate e inviate | Il cliente non vede nulla che una persona non abbia letto e scritto per lui |
| Avvisi senza `client_message` | Idem: un avviso interno non e' una comunicazione |
| Distinzione confermato / in verifica nella bussola | E' lavoro dello studio; mostrarla porta a domande sul nostro processo, non sul suo progetto |

### Cosa il cliente puo' fare, e cosa resta allo studio

Il cliente **carica**; lo studio **verifica**. Un documento caricato
dall'Area Cliente passa a `provided`, non a `verified`: la verifica e' l'atto
con cui lo studio si assume la responsabilita' che il documento sia quello
giusto, e non puo' essere un'autocertificazione. Vale anche per le fatture: la
classificazione nel capitolo di spesa e la conferma sono atti dello studio,
perche' una spesa classificata male non si nota fino alla rendicontazione.

«Mi interessa» su un'opportunita' **non apre una pratica**: segnala che si
puo' procedere. Aprirla richiede di scegliere fra bandi simili, controllare le
scadenze e decidere da dove partire, e sono decisioni che il cliente non ha
gli elementi per prendere.

### Secondo fattore: obbligatorio per chi scrive

`UserRole::requiringTwoFactor()` coincide con `writers()` — **superadmin,
admin, supervisore e operatore**: chiunque possa scrivere. La ragione sta nella
differenza fra i gruppi: un visualizzatore compromesso espone dati, chi scrive
li **modifica**, e una modifica sbagliata su una pratica si scopre in sede di
controllo. Per visualizzatori e clienti resta facoltativo.

È definito come «lo stesso elenco di chi scrive» e non come una lista a parte:
due liste da tenere allineate finiscono disallineate, e il ruolo nuovo che
scrive senza secondo fattore obbligatorio non si nota.

Il codice si chiede **a ogni nuovo accesso**: la conferma vive nella sessione,
non in un cookie «ricordami». Un cookie che salta il secondo fattore per
trenta giorni lo riduce a una formalita' — chi lo rubasse non avrebbe bisogno
del telefono.

`EnsureTwoFactor` distingue due casi, e la distinzione conta:

- **da configurare**: il ruolo lo richiede e l'utente non l'ha attivato →
  dirottato sulla configurazione. Non si blocca l'accesso, si blocca il
  *lavoro*;
- **da verificare**: attivato e sessione non confermata → si chiede il codice.

Gira **dopo** `ForcePasswordChange`: intervenendo prima, chi deve fare
entrambe le cose rimbalzerebbe fra due pagine.

#### Come si esce dai vicoli ciechi

Un 2FA che si aggira e' teatro; un 2FA che blocca chi ha diritto di entrare e'
un guasto, e si scopre il sabato con un cliente che aspetta. Quindi:

- `EnsureTwoFactor::ALWAYS_ALLOWED` elenca le rotte sempre raggiungibili,
  **logout compreso**, e un test verifica che esistano tutte: un'omissione li'
  produce un giro infinito di redirect;
- un segreto generato e **non confermato** non attiva niente: chi chiude la
  pagina a meta' configurazione non resta chiuso fuori;
- otto **codici di recupero** monouso, conservati **hashati** — un codice di
  recupero vale una password, e cifrato con una chiave che sta sullo stesso
  server in un database rubato e' utilizzabile. Si vedono una volta sola, alla
  generazione;
- l'**admin sblocca i colleghi** dal pannello Utenti (registrato come azione
  sensibile, con l'indicazione che l'ha fatto qualcun altro);
- per l'**admin stesso** c'e' `php artisan fianca:disable-2fa <email>`.
  Esiste perche' senza di esso il 2FA obbligatorio ha un modo concreto di
  chiudere fuori l'unico admin: perso il telefono e finiti i codici, non puo'
  sbloccarsi dall'interfaccia, perche' per entrare serve il secondo fattore.

Un **codice TOTP non si puo' riusare** entro i suoi 30 secondi
(`two_factor_last_window`): senza, un codice intercettato resta valido fino
alla scadenza. Limite di cinque tentativi al minuto **per utente** e non per
IP — l'attacco che conta e' su un account preciso, e un limite per IP si
aggira con una rete di uscita diversa.

### L'assistente AI non legge il database

Dice il nome di uno strumento e dei parametri; a eseguire la query e' PHP, che
applica `visibleTo($user)`. Il catalogo (`ToolRegistry::CLASSES`) **e'** il
limite di cio' che l'assistente sa fare: un nome che non e' li' non fa niente,
qualunque cosa il prompt chieda.

L'utente con cui le query vengono filtrate arriva dalla **sessione**, mai dal
prompt: un messaggio che chiede di ignorare le istruzioni non ha niente su cui
agire. `BaseTool::execute()` attraversa poi il risultato e solleva se ne esce
un `client_id` non visibile — perche' uno strumento senza filtro produce una
risposta plausibile, e quella non si nota.

Il ruolo `client` e' escluso a tre livelli: rotta, gateway AI e strumenti.

Le **conversazioni sono di chi le ha fatte**: nessuna rotta legge quelle di un
altro utente, nemmeno per l'admin. Non e' una questione di permessi — le
domande di un operatore sono il suo modo di lavorare, e renderle visibili ai
colleghi trasformerebbe uno strumento in un registro di cosa chiede chi.
L'audit delle chiamate resta in `ai_interactions`, dove l'admin lo vede.

Dettagli in `docs/ASSISTENTE_AI.md`.

### Un numero aggregato e' comunque un dato

Il cruscotto di finanza agevolata (`/cruscotto`) e' una pagina separata dalla
dashboard del Metodo 4A, non una scheda in piu' dentro quella: la 4A risponde
a «come vanno le commesse e chi ci sta lavorando», il cruscotto a «cosa devo
sbloccare oggi sulle pratiche». Metterle insieme avrebbe prodotto una pagina
che non risponde bene a nessuna delle due.

**Tutti i conteggi passano da `visibleTo($user)`**, e il motivo e' che un
totale e' un dato quanto una riga: la somma dei contributi concessi su tutti i
clienti direbbe a un operatore quanto vale il portafoglio dello studio, e
«12 pratiche aperte» gli dice quante ne ha lo studio quando le sue sono tre.

Per questo i conteggi stanno in `GrantDashboardService` e non nel controller:
un elenco di query in un controller e' il posto dove prima o poi ne compare
una senza filtro, e **un numero sbagliato per eccesso non sembra sbagliato**.

L'errore specifico da cui ci si difende: `visibleClientIds()` restituisce
`null` per l'admin («nessun limite») e `[]` per chi non ha assegnazioni
(«nessun cliente»). Trattare `[]` come `null` mostra tutto a chi non deve
vedere niente; trattare `null` come `[]` nasconde tutto all'admin. C'e' un
solo metodo privato che applica il filtro, e un test con un operatore senza
clienti assegnati.

Il **carico per operatore** lo vedono solo i ruoli che vedono tutto il
portafoglio - superadmin, admin e supervisore: e' un dato sulle persone, e a un
operatore non serve sapere quante pratiche ha in mano un collega. Al
supervisore serve, perche' e' il ruolo che distribuisce e verifica il lavoro. Non conta
ore lavorate — la domanda e' chi e' sommerso, non quanto ha lavorato.

Il **viewer** apre il cruscotto (sono i suoi clienti) ma non vede i comandi di
scrittura. `can.manage` nei props serve a nasconderli; il controllo
vincolante resta sulle policy delle rotte, e un test verifica che la rotta di
creazione lo respinga comunque.

### Preset dei filtri: stesso meccanismo, colonne diverse

`users.dashboard_filters_preset` (Metodo 4A), `actions_board_filters_preset` e
`grant_filters_preset` (elenco pratiche) sono tre colonne distinte di
proposito: i filtri sono diversi, e condividere la colonna significherebbe che
salvare il preset di una pagina cancella quello dell'altra.

I filtri si normalizzano in un punto solo (`normalizeFilters`), usato sia in
lettura dalla pagina sia in scrittura dal preset: cosi' un preset salvato
prima che esistesse un filtro nuovo continua a funzionare, e un valore
assurdo arrivato dalla query string non raggiunge la query.

Il filtro **responsabile** distingue «qualsiasi» da «senza responsabile»
(valore `nessuno`): la seconda e' la domanda piu' utile delle due, perche' e'
quella che fa assegnare una pratica a qualcuno.

### La richiesta del cliente diventa un avviso

Il form «Chiedete a noi» non manda una email: crea un avviso di tipo
`client_request`. Un avviso si assegna, si prende in carico e si chiude; una
richiesta arrivata per email la legge chi c'è, e se quel giorno non c'è
nessuno non la legge nessuno.

Il testo del cliente va in `staff_message`, in `client_message` va la
conferma: così il cliente la vede nella sua campanella finché qualcuno non
chiude l'avviso, ed è la risposta a «l'avete letta?» senza telefonata.

`ClientRequest` è **a evento** e non deve mai diventare schedulato:
`AlertEngine::closeResolved()` chiude gli avvisi schedulati che non ricalcola,
e una richiesta sparirebbe la mattina dopo senza che nessuno l'abbia letta. Un
test lo presidia.

### Notifiche, guida e privacy

**Le notifiche non sono un secondo motore di regole.** Scadenze, documenti
mancanti e violazioni delle regole le calcola `AlertEngine`;
`ClientNotifier::syncFromAlerts()` le proietta sui clienti, e diventano
notifiche solo gli avvisi che hanno un `client_message`. Due motori
produrrebbero col tempo due verita' diverse, e il cliente vedrebbe quella
sbagliata.

Tabella propria (`client_notifications`) e non la `notifications` di Laravel:
quella conserva un blob JSON serializzato da un modello, che e' il modo in cui
un campo interno finisce sotto gli occhi del cliente. Qui le colonne sono
esplicite e il testo e' gia' scritto per il cliente quando viene salvato.

**Una sola email al giorno**, per scelta del committente
(`fianca:send-client-digest`, 08:45 nei giorni lavorativi). Nessuna email per
evento. Chi non ha niente non riceve niente: una mail «nessun
aggiornamento» ogni mattina insegna a ignorare il mittente proprio nei giorni
in cui conta.

**I testi li scrive l'amministratore**, non sono nel codice. Guida,
informativa privacy e consenso AI vivono in `client_area_texts`, versionati.
Le ragioni sono due e diverse: le spiegazioni della guida cambiano dopo un
mese di telefonate coi clienti, e l'informativa la scrive il titolare del
trattamento, non chi scrive il software.

Una versione pubblicata **non si modifica**: si pubblica una versione nuova.
Fra due anni la domanda non sara' «il cliente ha accettato», sara'
«cosa aveva accettato».

**Il gate blocca solo l'informativa.** `EnsurePrivacyAcknowledged` reindirizza
alla pagina privacy finche' l'utente non ha preso atto dell'informativa
pubblicata; non esiste alcun gate sul consenso AI, perche' un consenso
necessario per usare il servizio non e' liberamente prestato e quindi non e'
valido.

Il middleware e' scritto per **non bloccare quando non deve**:

- senza informativa pubblicata non fa nulla (ed e' il caso normale finche' il
  titolare non ha scritto la sua: nessun testo segnaposto viene mai mostrato
  come informativa);
- `EnsurePrivacyAcknowledged::ALWAYS_ALLOWED` elenca le rotte sempre
  raggiungibili — pagina privacy, presa d'atto, profilo e **logout** — e un
  test verifica che esistano tutte: un'omissione li' produce un giro infinito
  di redirect, e restare chiusi dentro senza poter uscire non e' accettabile.

## Multi-tenant

`fianca.tenancy_enforced` e' **acceso per default**: ogni query sui modelli che
usano `BelongsToTenant` (ventisette tabelle) e' filtrata per studio. Con un
solo studio il comportamento e' identico a prima, ed e' il motivo per cui
conviene tenerlo acceso da subito: un isolamento che si accende il giorno in
cui arriva il secondo studio e' un isolamento mai provato in produzione.

Il tenant dell'utente e' una **colonna su `users`**. Prima si dedueva
dall'azienda collegata, che per un operatore e' vuota: tutti finivano su
`default`, e accendendo il filtro lo staff del secondo studio non avrebbe
visto niente.

Dettagli, timbro in scrittura, `runAs()`, sospensione di uno studio e cosa non
e' ancora per studio: `docs/MULTI_TENANT.md`.

## Come si verifica che tutto questo tenga

| Test | Cosa presidia |
|---|---|
| `Security/RouteCoverageTest` | Enumera tutte le rotte; isolamento fra due aziende per editor, viewer, utente cliente e utente senza ruolo; fallisce su una rotta nuova non protetta |
| `Security/RoleModelTest` | Enum dei ruoli, visibilità, utente senza ruolo, token Google non esposto, multi-tenant on/off |
| `Security/TenantIsolationTest` | **Isolamento fra studi**: lettura filtrata, 404 sull'azienda di un altro studio, superadmin che attraversa, timbro dal genitore nei job, studio sospeso, e il test che fallisce se una tabella nuova ha `tenant_id` senza il trait |
| `Security/RoleGroupsTest` | I quattro gruppi, il gruppo inesistente che solleva, **nessuna rotta che elenca i ruoli a mano**, perimetro e doveri del supervisore, superadmin non assegnabile da un admin ne' per creazione ne' per invito, utente superadmin non modificabile da un admin |
| `Security/DashboardVisibilityTest` | Dashboard, export CSV, elenchi e select filtrati |
| `Security/UserProvisioningTest` | Assegnazioni, cambio ruolo, password forzata |
| `Security/UserInvitationTest` | Inviti monouso, scadenza, revoca, manomissione del link |
| `RoleAuthorizationTest` | Matrice ruolo × azione sui casi principali |
| `Security/TwoFactorTest` | Secondo fattore: obbligatorieta' per ruolo, segreto non confermato che non blocca, riuso del codice rifiutato, codici di recupero monouso e hashati, sblocco dal pannello e da riga di comando, nessuna pagina interna raggiungibile senza codice |
| `Security/SecurityHeadersTest` | Header sempre attivi, HSTS solo su HTTPS, CSP spenta per default e in sola segnalazione quando accesa, nonce coerente fra policy e pagina, pagine di errore senza dettagli tecnici |
| `Ai/AssistantToolIsolationTest` | **Assistente**: tutti gli strumenti provati senza parametri e con gli id di un'altra azienda, uno strumento scritto volutamente senza filtro, SQL e prompt injection negli argomenti |
| `Ai/AssistantConversationTest` | Orchestrazione con provider finto: strumenti inventati scartati, dati filtrati in uscita dal server, conversazioni private, feedback, export |
| `Monitoring/PlanVarianceTest` | Previsto contro effettivo su dati noti; registrazione ore e isolamento dell'azione |
| `Grants/GrantDashboardTest` | Cruscotto: ogni contatore confrontato fra admin ed editor assegnato a una sola azienda, operatore senza clienti, carico solo all'admin, filtri e preset dell'elenco pratiche |
| `ClientArea/ClientRequestTest` | Richieste del cliente: avviso per lo studio, isolamento della pratica indicata, limite alle richieste aperte, sopravvivenza al ricalcolo notturno |
| `ClientArea/ClientNotificationTest` | Notifiche: deduplica, chiusura all'avviso rientrato, solo gli avvisi con messaggio cliente, digest giornaliero una volta sola, giro completo documento → notifica → caricamento → esito |
| `ClientArea/ClientAreaTextTest` | Gate dell'informativa (compreso il caso «nessuna pubblicata»), versioni non modificabili, logout sempre raggiungibile, consenso AI che non blocca e che registra l'utente cliente |
| `ClientArea/ClientAreaIsolationTest` | **Area Cliente**: attraversa ricorsivamente ogni payload cercando le chiavi vietate e sentinelle piantate nel database; isolamento fra due aziende su pratiche, documenti, fatture e opportunità; il cliente fuori da tutte le pagine interne |
