# Checklist di go-live

> **Questa fase non è stata eseguita.** Sono stati preparati file,
> configurazione e codice perché il passaggio in produzione sia una
> configurazione e non un rifacimento. L'infrastruttura dell'hub FIANCA va
> analizzata a parte.

Legenda: **[pronto]** c'è, va solo configurato · **[da fare]** richiede
lavoro · **[da decidere]** serve una decisione del committente.

---

## 1. `.env` di produzione — [pronto]

`.env.production.example` contiene tutte le chiavi con i valori di
produzione e i segreti come `<da-impostare>`. Le righe marcate `[CHECK]` sono
verificate da `scripts/deploy-check.sh --production`, che **fallisce** se non
sono rispettate.

Lo script controlla:

| Cosa | Perché fallisce il deploy |
| --- | --- |
| `APP_ENV=production` | — |
| `APP_DEBUG=false` | Uno stack trace mostra query, percorsi e valori |
| `APP_URL` in https | Senza, i link assoluti nelle email escono in http |
| Nessuna `*_SSL_VERIFY=false` | La verifica del certificato è sempre attiva |
| `FIANCA_REGISTRATION_ENABLED=false` | Gli utenti nascono da un admin o da un invito |
| `FIANCA_ADMIN_PASSWORD` vuota | La default era in codice: è nella storia di git |
| `SESSION_SECURE_COOKIE=true` | Il cookie non deve partire in chiaro |
| `SESSION_ENCRYPT=true` | — |
| `SESSION_SAME_SITE` ≠ `strict` | `strict` rompe il ritorno dall'OAuth Google |
| `LOG_LEVEL` ≠ `debug`/`info` | A quei livelli i log contengono dati dei clienti |
| `SECURITY_TRUSTED_PROXIES` ≠ `*` | `*` permette a chiunque di falsificare il proprio IP |
| `DB_CONNECTION` non SQLite | — |
| `QUEUE_CONNECTION` ≠ `sync` | Con `sync` i job AI e Drive girano nella richiesta web e vanno in timeout |
| Pagine di errore presenti | — |

### MariaDB — [fatto il 18/11/2026]

Verificato su **MariaDB 11.4**: migrazioni in salita, in discesa e di nuovo in
salita, seeder completi, e al 26/11/2026 **1425 test su 1425** (numero
verificato con `phpunit --list-tests`, non sommato a occhio). La procedura per
rifarlo sta in
**[MARIADB.md](MARIADB.md)** e dura circa tre minuti.

Sono emersi **sei** problemi che SQLite non puo' rivelare, perche' non applica
gli enum, non controlla i tipi, non valida il JSON e non limita la lunghezza
dei nomi degli indici. Quattro erano di schema; **due erano bug di
comportamento coperti da un test verde**:

- la migrazione dati delle vecchie commesse confrontava `projects.status` con
  valori che l'enum non ammette: ogni commessa migrata diventava «in
  preparazione», comprese quelle chiuse;
- il riepilogo degli interventi per priorita' confrontava una colonna intera
  con delle stringhe: tutti i contatori valevano zero, e uno zero si legge come
  «nessun intervento critico aperto».

Requisito: **MariaDB >= 10.2** con row format `DYNAMIC`. Sotto quella versione
il limite di 767 byte sulla chiave InnoDB fa fallire gli indici unici su
`VARCHAR(255)` (`users.email`, `app_settings.key`, `document_types.code`,
`client_notifications.dedupe_key`).

La prova conviene rifarla a ogni migrazione nuova o modifica di un enum: lo
schema che regge non garantisce che le query lo facciano, e i due bug peggiori
erano nel codice applicativo.

---

## 2. Token Google fuori dal frontend — [pronto]

`HandleInertiaRequests::share()` usa un'**allowlist** esplicita: `id`, `name`,
`email`, `role`, `role_label`, `client_id`, `client_sub_role`,
`must_change_password`, `email_digest_enabled`, più il booleano
`google_workspace_connected`. Il modello `User` intero non arriva mai al
frontend.

`google_workspace_token` è fra gli attributi `#[Hidden]` del modello, insieme
a `password` e `remember_token`.

---

## 3. Autenticazione a due fattori — [pronto]

**Implementata il 17/11/2026**, con le tre decisioni prese dal committente:
obbligatoria per **admin ed editor**, codice **a ogni nuovo accesso**, sblocco
dal **pannello Utenti piu' comando artisan**.

38 test in `Security/TwoFactorTest`. Dettagli in `RUOLI_E_PERMESSI.md`.

Quello che segue e' la proposta originale, lasciata perche' spiega perche' non
si e' usato Fortify.

### Proposta: implementazione leggera, non Fortify

**Perché non Laravel Fortify.** Fortify porta il proprio scaffolding di
autenticazione: rotte di login, registrazione, reset password, conferma
password. La piattaforma usa già Breeze con rotte personalizzate, la
registrazione pubblica è disattivata, e c'è `ForcePasswordChange` che
intercetta la navigazione. Installare Fortify significherebbe disattivare
metà delle sue funzioni e riconciliare due sistemi di autenticazione che si
sovrappongono: più codice da capire, non meno.

**Cosa serve davvero**, in concreto:

1. tre colonne su `users`: `two_factor_secret` (cifrata),
   `two_factor_confirmed_at`, `two_factor_recovery_codes` (cifrati);
2. `pragmarx/google2fa` (o `spomky-labs/otphp`) per generare e verificare il
   TOTP — è l'unica dipendenza nuova, ~200 righe di libreria;
3. un middleware `EnsureTwoFactor`, gemello di `ForcePasswordChange`: se
   l'utente ha il 2FA attivo e la sessione non è stata confermata, dirotta
   sulla pagina del codice;
4. una pagina di attivazione (QR + codice di conferma) e una di verifica al
   login;
5. **codici di recupero**, monouso, scaricabili una volta sola.

**Stima:** 1-2 giorni, test compresi.

### Tre decisioni che spettano al committente

- **Obbligatorio per admin ed editor?** La specifica dice sì. Conseguenza
  pratica: se chi ha l'unico account admin perde il telefono e i codici di
  recupero, l'unico modo di rientrare è un comando artisan sul server. Va
  previsto `php artisan fianca:disable-2fa <email>`, e va sapere che esiste.
- **Facoltativo per i clienti.** Un cliente che si blocca fuori dall'Area
  Cliente telefona allo studio, e lo studio deve poterlo sbloccare: serve un
  comando o un pulsante nel pannello utenti.
- **Durata della conferma.** Chiedere il codice a ogni accesso è sicuro e
  fastidioso; ricordarlo per 30 giorni con un cookie è comodo e riduce il
  2FA a una formalità. Proposta: **per sessione** — cioè a ogni nuovo login,
  senza cookie "ricordami".

---

## 4. Header di sicurezza — [pronto]

`App\Http\Middleware\SecurityHeaders`, configurato in `config/security.php`.
Venti test in `Security/SecurityHeadersTest`.

**Sempre attivi**, anche in sviluppo: `X-Content-Type-Options: nosniff`,
`X-Frame-Options: DENY`, `Referrer-Policy`, `Permissions-Policy`. Non possono
rompere niente: non dicono al browser cosa caricare, gli dicono cosa non fare
con quello che ha già.

**HSTS**: solo su HTTPS, un anno, `includeSubDomains`. `preload` **spento**:
mette il dominio in un elenco compilato dentro i browser e togliersi richiede
mesi — si attiva dopo settimane di HTTPS stabile, non al primo deploy.

**CSP**: spenta per default, e il percorso è in **due passi**.

```
1. SECURITY_CSP_ENABLED=true   SECURITY_CSP_REPORT_ONLY=true
   → il browser segnala le violazioni e non blocca niente
2. SECURITY_CSP_REPORT_ONLY=false
   → la policy entra in vigore
```

Saltare il primo passo significa scoprire in produzione quale risorsa
mancava, con la pagina bianca davanti a un cliente. Una CSP sbagliata non
degrada: rompe.

`script-src` usa un **nonce per richiesta** invece di `'unsafe-inline'`,
perché `@routes` di Ziggy emette uno script inline. C'è un test che verifica
che il nonce nella policy sia lo stesso della pagina: se divergessero, con la
policy vincolante ogni link della piattaforma smetterebbe di funzionare.

`style-src` mantiene `'unsafe-inline'`: i componenti Vue impostano `style`
inline sugli elementi (le barre di avanzamento del cruscotto e della
bussola). Togliere l'eccezione richiederebbe di riscriverle con classi
calcolate, e lo stile inline non esegue codice.

---

## 5. HTTPS e proxy — [pronto]

`AppServiceProvider::configureProxiesAndHttps()`:

- `URL::forceScheme('https')` quando `APP_URL` è https, o forzato da
  `SECURITY_FORCE_HTTPS` (in staging dietro proxy `APP_URL` può differire da
  quello che vede il browser);
- `TrustProxies::at()` da `SECURITY_TRUSTED_PROXIES`, **vuoto per default**.

Il codice sta nel provider e non in `bootstrap/app.php` perché dentro
`withMiddleware()` la configurazione non è ancora caricata: `config()`
solleva, e `env()` a quel punto sembrerebbe funzionare per poi restituire
null con la config in cache — cioè esattamente in produzione.

Il redirect da http a https lo fa il reverse proxy, non l'applicazione.

---

## 6. Dipendenze — [pronto]

**Fatto il 17/11/2026.** Prima dell'aggiornamento: 69 advisory PHP (1
critica, 23 alte) su 14 pacchetti, e 15 npm (2 critiche, 10 alte).

```bash
composer audit   # No security vulnerability advisories found.
npm audit        # found 0 vulnerabilities
```

Aggiornati: `league/commonmark`, `phpoffice/phpspreadsheet`,
`guzzlehttp/guzzle`, `guzzlehttp/psr7`, `laravel/framework`, `dompdf/dompdf`,
`phpseclib/phpseclib`, `league/flysystem` e le loro dipendenze; lato npm
`vite` e `launch-editor`.

Suite verde dopo l'aggiornamento (774 test). PHPStan è **sceso** da 86 a 80
errori: gli stub di tipo aggiornati hanno risolto i 6 errori che restavano in
`AdminUserSeeder`.

Da rifare prima di ogni deploy: gli advisory escono continuamente.

---

## 7. Backup — [pronto il codice, prova parziale il 26/11/2026]

`scripts/backup.sh` fa il dump del database e l'archivio dello storage
privato, ruota a 30 giorni e sincronizza offsite se `BACKUP_OFFSITE_TARGET` è
impostato.

Sul VPS (dal 29/11/2026) gira di notte come utente `fianca-growth`, da
`/etc/cron.d/fianca-growth`, e scrive in `/var/backups/fianca-growth`. La
copia fuori sede la fa root con rclone, che spedisce solo i file `.age`:
l'utente del modulo non vede le credenziali dell'Object Storage.

**Cifratura.** Con `BACKUP_AGE_RECIPIENT` nel `.env` (chiave *pubblica* age)
ogni file esce cifrato mentre si scrive: il dump in chiaro non tocca il disco.
In produzione senza chiave lo script **si ferma**. La chiave privata sta fuori
dalla macchina; negli archivi cifrati entra anche il `.env`, perché senza la
stessa `APP_KEY` i segreti ripristinati non si aprono. La prova di ripristino
sul server riceve la privata da stdin e non la scrive mai su disco:

```bash
ssh fianca "sudo -u fianca-growth bash -c 'cd /var/www/fianca-growth && \
  BACKUP_DIR=/var/backups/fianca-growth ./scripts/restore-drill.sh --identity-stdin'" \
  < chiave-backup-growth.key
```

Fino al 29/11/2026 la prova puntava al database di prova con una variabile
d'ambiente, che con la configurazione in cache Laravel ignora: in produzione
controllava lo schema del database **vero** e dichiarava ok qualunque dump.
Ora quei comandi girano con `APP_CONFIG_CACHE` verso un file inesistente.

Tre scelte dentro lo script che vale la pena conoscere:

- **dump e non copia del file.** Copiare un database mentre il server scrive
  produce un file incoerente: sembra un backup, si ripristina senza errori, e
  dentro ha una transazione a metà. `--single-transaction` legge uno snapshot
  coerente senza bloccare le scritture;
- **lo storage va insieme al database.** Il database contiene i *percorsi* dei
  documenti, non i documenti. Ripristinare solo il database dà una
  piattaforma in cui ogni download restituisce «file non trovato»: è lo
  scenario peggiore, perché sembra funzionare;
- **le credenziali Google sono escluse.** Un archivio che contiene i dati dei
  clienti *e* la chiave per leggerli dal Drive è un singolo file che
  compromette tutto. Vanno conservate a parte, in un gestore di segreti.

### La prova di ripristino — [script pronto, parte eseguita il 26/11/2026]

**RPO 24 ore** (backup giornaliero: nel caso peggiore si perde una giornata).
**RTO: ancora ignoto**, e un RTO ignoto non è un RTO — vedi sotto perché.

La prova non è più una procedura a mano: è `scripts/restore-drill.sh`. Una
prova fatta una volta a mano scade al primo cambio di schema e **nessuno se ne
accorge**, perché il backup continua a girare e sembra tutto a posto.

```bash
./scripts/backup.sh                 # produce dump + archivio
./scripts/restore-drill.sh          # ripristina e verifica l'ultimo backup
```

Cosa verifica, e perché proprio queste cose:

| Verifica | Il guasto che intercetta |
|---|---|
| le **credenziali Google non sono nell'archivio** | un file con i dati dei clienti *e* la chiave per leggere il loro Drive compromette tutto |
| i **backup precedenti non sono nell'archivio** | altrimenti ogni backup contiene i precedenti e raddoppia ogni giorno, finché il disco finisce — di solito la notte prima che serva |
| il dump **si ripristina su un database vuoto** e `migrate --pretend` non ha niente da fare | un dump che si ripristina senza errori ma con uno schema vecchio: l'applicazione parte e cade al primo inserimento |
| **i file dei documenti ci sono tutti** (`fianca:verify-restore`) | il database contiene i *percorsi*, non i documenti: un ripristino del solo database dà una piattaforma dove ogni download risponde «file non trovato», e sembra funzionare |
| il **tempo** | senza misura l'RTO resta ignoto |

Il database di prova si chiama `<DB_DATABASE>_restore_drill` e viene ricreato a
ogni corsa: non è quello di produzione e non lo tocca.

#### Cosa è stato verificato davvero, il 26/11/2026

Su questa macchina, e vale la pena distinguerlo da quello che non è stato
provato:

- **l'esclusione delle credenziali funziona**, verificata sull'archivio vero e
  non fidandosi della riga `--exclude`: 157 percorsi archiviati, zero file
  sotto `storage/app/private/google`, zero backup precedenti. Nello storage di
  sviluppo ci sono **tre** file di service account, quindi se l'esclusione
  fosse rotta ogni archivio porterebbe le chiavi del Drive accanto ai dati;
- **la frase sull'`APP_KEY` è vera**, provata cifrando con una chiave e
  decifrando con un'altra: lancia `DecryptException — The MAC is invalid`.
  Dettaglio che vale: **fallisce con un'eccezione**, non restituisce un valore
  sbagliato. Il sintomo di un ripristino con la chiave errata è il pannello
  delle impostazioni che va in errore, non dei valori plausibili e falsi;
- **`fianca:verify-restore` non mente su un archivio vuoto**: con zero
  documenti dichiara «non ha controllato nulla» invece di dire ok. Senza quella
  riga la prova risulterebbe superata senza aver verificato niente, ed è
  esattamente così che una prova di backup finisce per mentire.

#### Cosa NON è stato provato, e perché

**Il ripristino del database.** Su questa macchina non ci sono `mysqldump`,
`mysql` né `sqlite3`, e il contenitore MariaDB di prova richiede Docker in
esecuzione. Lo script si ferma dicendolo invece di proseguire: un backup
«verificato» a metà è peggio di uno non verificato.

**Il tempo**, che è il punto della prova: si misura solo quando il ripristino
del database gira per intero. Va fatto sul server, dove i client MySQL ci sono,
e il numero va scritto qui.

**L'`APP_KEY` di produzione.** Lo script non può confrontarla: non la conosce,
e non deve conoscerla. È il punto che fa fallire i ripristini e si scopre mesi
dopo, quando serve — va controllato a mano aprendo il pannello delle
impostazioni sul ripristino.

---

## 8. Pagine di errore — [pronto]

`resources/views/errors/`: 403, 404, 419, 429, 500, 503, su un layout comune.

Niente stack trace, niente nome di classe, niente percorso di file. HTML e CSS
**inline, senza Inertia e senza Vue**: una pagina di errore deve rendersi
anche quando il manifest degli asset non c'è o il server applicativo è in
difficoltà. C'è un test che verifica che non contengano `/build/`.

Il 403 dice «questa pagina non è per te» e **non nomina la risorsa**:
confermare che esiste è già un'informazione. Il 404 copre due casi che
l'utente non deve distinguere — la pagina non c'è, oppure c'è e riguarda
un'altra azienda.

---

## 9. Monitoraggio — [da fare]

Il codice registra già quello che serve; manca chi lo guarda.

**C'è già:**

- `storage/logs/laravel-*.log`, canale `daily`, livello `warning` in
  produzione;
- `audit_logs` — accessi, cambi di ruolo, download di documenti,
  pubblicazione di testi legali, con `isSecuritySensitive()` che marca le
  azioni da tenere d'occhio;
- `ai_interactions` — ogni chiamata AI con prompt mascherato, token, durata,
  esito;
- `/up` — health check di Laravel.

**Da configurare sul server:**

- alert su 5xx: il modo più semplice è un `Log::channel('slack')` o una mail
  sul canale `critical`;
- alert su login falliti ripetuti: `audit_logs` registra già
  `LoginFailed`; serve una query schedulata che conti per IP e avvisi;
- il **worker della coda** sotto Supervisor o systemd, con `autorestart=true`.
  È il punto più facile da dimenticare: senza worker i job restano in tabella
  e non succede niente — nessun errore, nessuna elaborazione AI, nessuna
  visura importata;
- rotazione dei log (il canale `daily` tiene 14 file per default);
- `php artisan schedule:run` ogni minuto da cron. Senza, i nove comandi
  schedulati non girano mai: avvisi, notifiche, riepiloghi, retention AI.

---

## 10. Cache e link — [pronto]

In `scripts/deploy.sh`:

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache
```

**`storage:link` NON serve** e non va fatto: i documenti dei clienti stanno su
`storage/app/private` e si scaricano da un controller che registra l'accesso.
Un symlink da `public/storage` li renderebbe scaricabili senza passare da
nessun controllo.

Da ricordare: con la configurazione in cache, `env()` fuori da `config/`
restituisce `null`. Il test di Larastan
`larastan.noEnvCallsOutsideOfConfig` lo presidia.

---

## 11. Multi-tenant — [acceso dal 18/11/2026]

`FIANCA_TENANCY_ENFORCED=true`, ed è il default. Con un solo studio il
comportamento è identico a prima — tutte le righe stanno sullo stesso tenant,
quindi il filtro non esclude niente — e questo è il motivo per tenerlo acceso:
un isolamento che si accende il giorno in cui arriva il secondo studio è un
isolamento mai provato in produzione.

Da fare in produzione, una volta sola:

```bash
php artisan migrate                   # crea `tenants` e `users.tenant_id`
php artisan fianca:tenants            # elenco: deve comparire uno studio
php artisan fianca:tenants --check    # nessun tenant orfano
```

Il `--check` è quello che conta nel tempo: la chiave esterna sta solo su
`users`, e sulle altre ventisei tabelle una riga con un `tenant_id`
inesistente **scompare senza errori** — il filtro non la trova e nessuno la
cerca. Vale la pena rilanciarlo dopo ogni import massivo.

Per vendere a un secondo studio: `fianca:tenants --create="Studio Rossi"`, poi
il primo utente dal pannello Utenti di un superamministratore. Dettagli in
[MULTI_TENANT.md](MULTI_TENANT.md).

### Il primo superamministratore

Il ruolo `superadmin` è assegnabile **solo da un altro superadmin**: senza
questo comando non esisterebbe mai nessuno.

```bash
php artisan fianca:promote-superadmin tua@email.it
```

Serve l'accesso al server, che è la barriera giusta per un ruolo che vede i
dati di tutti gli studi.

### Il logo sulla carta intestata

```bash
php artisan fianca:studio-logo percorso/al/logo.png
php artisan fianca:studio-logo --show
```

Senza, i documenti escono con il logo generale della piattaforma — o senza
logo, restando comunque leggibili. Ragione sociale, indirizzo, P.IVA e
sottotitolo si impostano invece dall'**Area Configurazioni → Studio**, e sono
dati di quello studio: su una piattaforma con più studi ognuno ha i propri.

---

## 12. Drive condiviso — [codice pronto il 18/11/2026 · passaggio da fare]

Il codice c'e'. Quello che resta sono **tre operazioni su Google**, perche' i
file non si spostano da soli e gli id cambiano spostandoli.

### Com'e' oggi

Il service account **impersona** un account personale
(`GOOGLE_DRIVE_IMPERSONATED_USER`): i documenti dei clienti stanno nel Drive di
una persona, e il giorno in cui quell'account cambia o viene disattivato la
piattaforma li perde tutti.

`php artisan fianca:drive-check` lo dice a ogni esecuzione, finche' e' vero.

### Prima di tutto: le API vanno accese nel progetto

**Nella console Google Cloud del progetto del service account, abilitare
`Google Drive API` e `Google Calendar API`.** Un progetto nuovo non ha nessuna
API accesa, e un service account perfettamente configurato su un progetto senza
API riceve **403** — lo stesso codice di «non hai i permessi».

Trovato il 19/11/2026: il service account era stato aggiunto correttamente al
Drive condiviso e `fianca:drive-check` rispondeva «non ha i permessi»,
mandando a ricontrollare una condivisione che era giusta. Ora i due casi hanno
messaggi diversi e quello dell'API spenta porta alla console, non a Drive
(`GoogleDriveAudit::readableError`, `GoogleCalendarService::readableError`, con
un test ciascuno).

Dopo l'accensione passa un paio di minuti prima che valga.

### La procedura, nell'ordine

```bash
# 1. fotografia di cosa c'e' adesso
php artisan fianca:drive-check --full
```

**2.** In Google Drive, aggiungi il **service account come membro** del Drive
condiviso: aprilo, «Gestisci membri», incolla l'indirizzo che sta nel campo
`client_email` del file delle credenziali, ruolo **Gestore** o **Autore di
contenuti**. Senza questo passaggio ogni file risponde «non trovato», e sembra
un errore del codice.

**3.** Sposta i file nel Drive condiviso (operazione manuale lato Google).

```bash
# 4. accendi la modalita' condivisa e togli l'impersonazione
#    GOOGLE_DRIVE_SHARED_DRIVE_ID=0A...
#    GOOGLE_DRIVE_IMPERSONATED_USER=        <- vuoto
php artisan config:cache

# 5. cosa e' rimasto indietro
php artisan fianca:drive-check --full
```

Il punto 5 e' il motivo per cui il comando esiste: **spostando i file su
Google, gli id cambiano**, e le colonne a database continuano a contenere
quelli vecchi. Il comando elenca azienda per azienda i riferimenti rotti, con
il motivo. Non li corregge da se': indovinare quale file corrisponda a quale
pratica e' esattamente il tipo di errore che nessuno verificherebbe.

### L'archivio dei documenti

La struttura delle cartelle in cui la piattaforma mette i documenti e' descritta
in **[ARCHIVIO_DRIVE.md](ARCHIVIO_DRIVE.md)**, e si crea con
`fianca:drive-provision` (prova a vuoto per default). Richiede il Drive
condiviso: costruirla nel Drive personale renderebbe questo passaggio piu'
costoso, perche' ci sarebbero anche le cartelle da spostare.

### Cosa cambia nel comportamento

| | Drive personale | Drive condiviso |
| --- | --- | --- |
| Accesso | impersona un utente | il service account come se' stesso |
| Radice del selettore | `root` del Drive personale | il Drive condiviso |
| Tab disponibili | Il mio Drive, Condivisi con me, Il mio computer, Drive condivisi | solo il Drive condiviso |
| Ricerche | su tutto | ristrette a `corpora=drive` + `driveId` |

Con `GOOGLE_DRIVE_SHARED_DRIVE_ID` **vuoto** il comportamento e' identico a
prima: le due modalita' convivono, e il passaggio si puo' annullare.

### Due cose trovate scrivendo questa fase

- i due `files->create` dell'uploader **non** avevano `supportsAllDrives`:
  nel Drive condiviso navigare e scaricare avrebbe funzionato e **caricare un
  documento no**. Si sarebbe visto dal primo cliente che allega una fattura;
- `impersonated_user` aveva come default un indirizzo concreto. Togliere la
  variabile dal `.env` non toglieva l'impersonazione, la riportava a quel
  valore: il passaggio sembrava fatto e non lo era. Ora il default e' vuoto.

---

## 13. Script di deploy — [pronto]

`scripts/deploy.sh` e `scripts/deploy-check.sh` (più le varianti `.ps1` per
Windows). `deploy-check --production` fallisce sui controlli del punto 1.

---

## Prima del primo accesso: le tre cose a carico del committente

1. **Cambiare la password admin.** La default (`Pan4aAdmin!2026`) era in
   codice e in `.env.example`: è nella **storia di git** e va considerata
   pubblica.
2. **Scrivere e pubblicare l'informativa privacy** da *Configurazioni → Testi
   dell'Area Cliente*. Finché non c'è, il gate della presa d'atto non si
   accende e nessun testo segnaposto viene mostrato come informativa — ma i
   clienti non hanno l'informativa in piattaforma.
3. **Validare il seeder MiniPIA con Serena.** Contiene percentuali non
   verificate ed è escluso dal seed di default: le righe sono marcate
   `// DA VALIDARE CON SERENA`.

---

## Riepilogo

| # | Voce | Stato |
| --- | --- | --- |
| 1 | `.env` di produzione | pronto · MariaDB 11.4: migrazioni su-giu'-su e **1425 test su 1425 verdi** (26/11/2026), ma **a blocchi**: manca una corsa unica ininterrotta di `php artisan test`, che qui supera la finestra di 10 minuti — vedi [MARIADB.md](MARIADB.md) |
| 2 | Token Google fuori dal frontend | pronto |
| 3 | Autenticazione a due fattori | **pronto** (17/11/2026): admin+editor, a ogni accesso, sblocco da pannello e artisan |
| 4 | Header di sicurezza e CSP | pronto |
| 5 | HTTPS e proxy fidati | pronto |
| 6 | Dipendenze senza vulnerabilità | pronto (fatto il 17/11/2026) |
| 7 | Backup | script pronto · prova **parziale** (26/11/2026): esclusione delle credenziali verificata sull'archivio vero, `fianca:verify-restore` in opera, prova dell'`APP_KEY` superata. Resta il **ripristino del database** — su questa macchina mancano i client MySQL — e quindi **l'RTO resta ignoto**. Si riesegue con `./scripts/restore-drill.sh` |
| 8 | Pagine di errore | pronto |
| 9 | Monitoraggio e worker | **da configurare sul server** |
| 10 | Cache di config/rotte/viste | pronto |
| 11 | Multi-tenant | **acceso** (18/11/2026) · restano `fianca:tenants --check` in produzione e il primo superadmin con `fianca:promote-superadmin` |
| 12 | Drive condiviso | **codice pronto** (18/11/2026) · restano tre operazioni su Google: vedi §12 |
| 13 | Script di deploy | pronto |
| 16 | Richieste di documenti | **pronto** (19/11/2026) · il comando `fianca:send-document-reminders` gira alle 07:30 nei giorni lavorativi: va con il worker e `schedule:run` (voce 9) |
| 17 | Mandato professionale | **pronto** (19/11/2026) · da configurare il listino e da accendere `FIANCA_MANDATE_REQUIRED` **dopo** aver registrato i mandati in essere, altrimenti blocca tutte le pratiche in corso |
| 14 | Integrazione Notion | **pronta** (17/11/2026) · token e ID database da impostare, ogni database da condividere con l'integrazione — vedi [INTEGRAZIONE_NOTION.md](INTEGRAZIONE_NOTION.md) |
| 15 | Canale Telegram | **pronto** (17/11/2026) · da attivare: token del bot, segreto del webhook e `fianca:telegram --set-webhook` — vedi [CANALE_TELEGRAM.md](CANALE_TELEGRAM.md) |
| 18 | Istruttoria, carico e incassi | **pronto** (19/11/2026) · restano tre cose: calibrare i modelli di attività (`WorkItemTemplateSeeder`), dichiarare la capacità settimanale delle persone — senza, il carico resta in punti e la percentuale non compare — e accendere `FIANCA_WORK_REQUIRES_PAID_SETUP` **dopo** aver registrato gli incassi storici. Vedi [ISTRUTTORIA.md](ISTRUTTORIA.md) |
| 22 | Performance, obiettivi e riconciliazione bancaria | **pronto** (23/11/2026) · da fare due cose: **validare l'aliquota IVA** (`FIANCA_VAT_RATE`, oggi 22) perche' e' il numero su cui si regge l'abbinamento, e impostare chi ha venduto sulle schede dei clienti, perche' l'attribuzione vale per le voci che nascono dopo — vedi [PERFORMANCE_E_INCASSI.md](PERFORMANCE_E_INCASSI.md) |
| 21 | Conversazioni con il cliente | **pronto** (20/11/2026) · funziona senza configurare niente. L'ingresso delle **email** no: serve la decisione su come arrivano (casella IMAP dedicata o inoltro a un indirizzo della piattaforma) — vedi [CONVERSAZIONI.md](CONVERSAZIONI.md). Il comando `fianca:fetch-inbound-mail` nel frattempo avvisa e non fallisce |
| 20 | Assistente nell'Area Cliente | **pronto** (19/11/2026) · **spento**: si accende con `FIANCA_CLIENT_ASSISTANT_ENABLED` dopo che il committente ha deciso che i dati di un'azienda possono andare a un provider AI su iniziativa dell'azienda. Richiede anche il consenso AI della singola azienda dalla sua pagina privacy — vedi [ASSISTENTE_AI.md](ASSISTENTE_AI.md) |
| 19 | Fatturazione dei mandati | **cucitura pronta** (19/11/2026) · la fattura la emette FIANCA Hub: serve la sua interfaccia per scrivere l'adattatore. Nel frattempo `fianca:billing-handoff --json` elenca cosa va fatturato, e le voci restano in attesa senza che nulla vada in errore |
