# Sicurezza — stato al termine della Fase 1

Documento di riferimento su cosa è stato fatto, come verificarlo e cosa resta
per il go-live.

---

## 1. Cosa c'era prima

Problemi riscontrati nel codice all'inizio del lavoro, tutti verificati:

| # | Problema | Dove |
|---|---|---|
| 1 | Registrazione pubblica aperta: chiunque conoscesse l'indirizzo poteva creare un account | `routes/auth.php` |
| 2 | `canAccessProject()` restituiva `true` per ogni ruolo diverso da `client`: un operatore apriva la commessa di qualunque cliente | `ProjectController` |
| 3 | La dashboard caricava `Project::query()` senza filtri, e gli export CSV/XLSX ne ereditavano i dati | `DashboardController` |
| 4 | 20 rotte aperte al ruolo `client` senza verificare la proprietà della risorsa | `routes/web.php` |
| 5 | `actions-board` e i suoi preset senza alcun middleware di ruolo | `routes/web.php` |
| 6 | Password admin di default scritta nel codice e in `.env.example`; il seeder la riscriveva a ogni esecuzione | `AdminUserSeeder` |
| 7 | Verifica TLS disattivabile e disattivata anche in produzione | `config/services.php` + 7 punti |
| 8 | Il modello `User` intero condiviso col frontend, token Google OAuth incluso | `HandleInertiaRequests` |
| 9 | Le select dei form elencavano tutti i clienti e tutte le commesse del database | `ProjectController` |
| 10 | Dati personali inviati ai provider AI senza mascheratura né consenso | 4 service Gemini |
| 11 | Nessun registro degli accessi né delle azioni | — |
| 12 | Import mancante che rendeva inutilizzabile un endpoint AI (errore a runtime) | `ProjectController` |

---

## 2. Cosa è stato fatto

### 2.1 Modello di accesso

- Ruoli `admin` / `editor` / `viewer` / `client`, con default **NULL**: un
  utente senza ruolo non accede a nulla.
- `client_user_assignments`: editor e viewer vedono **solo** i clienti
  assegnati.
- `Project::visibleTo()` e `Client::visibleTo()` come unico punto di filtro,
  usato da liste, dashboard, export e select.
- Policy con **negazione di default**; l'admin abilitato in un solo punto
  (`Gate::before`).
- Middleware `resource.access` su **tutte** le 71 rotte che espongono una
  risorsa tramite ID nell'URL (67 con `{project}`, 4 con `{client}`).
- `scopeBindings()`: un modello figlio appartenente a un'altra commessa dà
  404 prima del controller.
- Ruolo `client` rimosso da tutte le pagine interne.
- Multi-tenant soft pronto (`fianca.tenancy_enforced`, default off).

Dettagli e matrice completa: **`docs/RUOLI_E_PERMESSI.md`**.

### 2.2 Ingressi

- Registrazione pubblica dietro `fianca.registration_enabled` (default
  `false`): le rotte non vengono dichiarate, `/register` risponde 404.
- Clienti **solo su invito**: link firmato, scadenza configurabile (72 ore),
  **monouso**. A database solo l'hash SHA-256 del token.
- `UserProvisioningService` come unico punto di creazione utenti, isolato per
  il futuro arrivo dell'hub FIANCA (`docs/TODO_HUB_FIANCA.md`).
- Cambio password obbligatorio al primo accesso quando serve
  (`must_change_password`).

### 2.3 Credenziali

- Seeder admin senza password nel codice: se non è configurata ne genera una
  casuale di 32 caratteri, la stampa **una volta** e obbliga al cambio. Un
  admin esistente non viene mai sovrascritto.
- Area Configurazioni: SMTP e chiavi API (Claude, Gemini) gestibili
  dall'interfaccia, **cifrate** con la `APP_KEY`, mai restituite in chiaro al
  frontend (`docs/CONFIGURAZIONI.md`).
- Il frontend riceve una allowlist di campi utente: il token Google OAuth non
  esce più dal server.

### 2.4 TLS

- Verifica attiva per default; un `false` esplicito è **ignorato in
  produzione** con warning nel log.
- `FIANCA_CA_BUNDLE` per la verifica su Windows **senza disattivarla**
  (`docs/WINDOWS_TLS.md`).
- Un unico punto di decisione (`App\Support\TlsVerification`) usato da tutti
  i client HTTP, compreso `google/apiclient`.

### 2.5 Dati personali e AI

- `AiGateway` come unico punto di uscita: ruolo, consenso, limite di
  frequenza, mascheratura, registrazione.
- `PiiRedactor`: codici fiscali, IBAN, email, telefoni, indirizzi, documenti
  e nomi indicati. Partita IVA e ragione sociale restano in chiaro per
  scelta.
- `clients.ai_processing_consent` con data e autore, richiesto per
  ogni uso dell'AI sui dati di un'azienda.
- Fatture elettroniche lette in locale, senza AI.
- Retention schedulata di interazioni e file intermedi.

Dettagli: **`docs/AI_E_DATI_PERSONALI.md`**.

### 2.6 Tracciabilità

- `audit_logs`: accessi riusciti e falliti, uscite, blocchi per troppi
  tentativi, cambi di ruolo, creazione/modifica/eliminazione utenti,
  assegnazioni, inviti, export, modifiche di configurazione, richieste AI.
- Righe **immutabili**: `AuditLog::save()` rifiuta gli aggiornamenti.
- Pagina admin con filtri; azioni sensibili evidenziate.
- In `meta` nessun contenuto sensibile: i test verificano che password
  tentate, chiavi API e token di invito non compaiano.

---

## 3. Come si verifica

```
php artisan test
```

198 test verdi. I più significativi dal punto di vista della sicurezza:

| Test | Cosa dimostra |
|---|---|
| `Security/RouteCoverageTest` | Enumera **tutte** le rotte registrate e verifica l'isolamento fra due aziende per ogni ruolo. Fallisce da solo se qualcuno aggiunge una rotta con `{project}` non protetta. |
| `Security/DashboardVisibilityTest` | Dashboard, export CSV, elenchi e select contengono solo i dati visibili |
| `Security/UserInvitationTest` | Invito monouso, scadenza nel token e nella firma, link manomesso, revoca, rinvio |
| `Security/AiGatewayTest` | Il prompt esce mascherato; un documento senza consenso non parte; nessun service aggira il gateway |
| `Security/PiiRedactorTest` | Mascheratura e, soprattutto, che la partita IVA **non** venga mascherata |
| `Security/AuditLogTest` | Password tentate, chiavi API e token non finiscono nel registro |
| `Security/TlsVerificationTest` | In produzione la verifica TLS non è disattivabile |
| `Security/SettingsTest` | I segreti non arrivano mai al frontend |
| `Auth/RegistrationTest` | `/register` risponde 404 e la rotta non esiste |
| `Auth/AdminSeedLoginTest` | Nessuna password di default nel codice; admin esistente non sovrascritto |

Analisi statica:

```
php vendor/bin/phpstan analyse --memory-limit=1G
```

89 errori, tutti preesistenti e di tipizzazione (erano 246 all'inizio: le
annotazioni aggiunte alle relazioni ne hanno risolti ~157). Nessuno nei file
toccati dalla Fase 1.

---

## 4. Azione richiesta subito

**La password dell'account amministratore va cambiata a mano.** Il valore di
default (`Pan4aAdmin!2026`) era scritto in chiaro nel codice e in
`.env.example`, quindi è presente nella cronologia git ed è da considerare
compromesso. Il seeder non la sovrascrive più, quindi il cambio non avviene
da sé: va fatto dal profilo utente.

---

## 5. Cosa resta per il go-live (Fase 6)

Non eseguito in questa fase, per scelta: l'infrastruttura verrà analizzata a
parte. Il codice è però già predisposto.

La checklist completa, con le ragioni di ogni scelta, sta in
**`docs/GO_LIVE.md`**. Qui il riepilogo aggiornato.

| # | Da fare | Stato |
|---|---|---|
| 1 | `.env` di produzione | **pronto**: `.env.production.example` + `deploy-check --production` che fallisce sui valori sbagliati |
| 2 | Verificare le migration su MariaDB (enum, json, indici) | **da fare**: non sono mai girate su MariaDB |
| 3 | Autenticazione a due fattori (TOTP) | **fatto** (17/11/2026): obbligatoria per admin ed editor, codice a ogni accesso, codici di recupero hashati e monouso, sblocco da pannello e da `fianca:disable-2fa` |
| 4 | Header di sicurezza e CSP | **pronto**: `SecurityHeaders` + `config/security.php`, 20 test. CSP spenta per default, percorso report-only → enforcing |
| 5 | HTTPS obbligatorio e trusted proxies | **pronto**: `AppServiceProvider::configureProxiesAndHttps()` |
| 6 | `composer audit` e `npm audit` puliti | **pronto** (17/11/2026): da 69 advisory PHP e 15 npm a zero |
| 7 | Backup giornaliero con ripristino provato | **script pronto** (`scripts/backup.sh`); la **prova di ripristino resta da fare** |
| 8 | Pagine di errore personalizzate | **pronto**: 403, 404, 419, 429, 500, 503 senza dettagli tecnici e senza dipendere dagli asset |
| 9 | Monitoraggio: alert su 5xx e login falliti | **da configurare sul server**: i dati ci sono, manca chi li guarda. Compreso il **worker della coda** e `schedule:run` |
| 10 | Documenti su disco privato con download tracciato | **fatto** in Fase 3.5 |
| 11 | Drive condiviso dedicato, rimozione dell'impersonazione | **da fare**: è il punto più grosso che resta (`GO_LIVE.md` §12) |
| 12 | Attivare `fianca.tenancy_enforced` se serve a più studi | pronto e coperto da test |

### Verifica pre-produzione

```bash
./scripts/deploy-check.sh --production
```

Fallisce se: `APP_ENV` non è `production`, `APP_DEBUG` è attivo, `APP_URL`
non è https, esiste una variabile `*_SSL_VERIFY` disattivata, la
registrazione pubblica è attiva, la password admin è rimasta nel `.env`, i
cookie di sessione non sono protetti, `SESSION_SAME_SITE` è `strict` (rompe
il ritorno dall'OAuth Google), `LOG_LEVEL` è `debug` o `info` (a quei livelli
i log contengono dati dei clienti), `SECURITY_TRUSTED_PROXIES` è `*`
(permetterebbe a chiunque di falsificare il proprio IP), il database è
SQLite, la coda è `sync` (i job AI andrebbero in timeout nella richiesta web)
o manca una pagina di errore.

Esiste anche la versione PowerShell (`deploy-check.ps1 -Production`).

---

## 6. Punti di attenzione noti

- **`APP_KEY`**: le chiavi salvate nell'Area Configurazioni sono cifrate con
  essa. Ruotarla le rende illeggibili (vengono ignorate con un warning e si
  torna al `.env`). Prima di ruotarla, riportare le chiavi nel `.env`.
- **Viewer e form di scrittura**: il viewer non ha i pulsanti di modifica
  dove `auth.can.manage` è usato, ma su alcune pagine (compliance,
  censimento) i form restano visibili e il rifiuto arriva dal server. È
  corretto dal punto di vista della sicurezza — il controllo vincolante è
  sempre lato server — e resta da sistemare nell'interfaccia di quelle due
  pagine. Le pagine della finanza agevolata e il cruscotto nascondono i
  comandi correttamente.
- **Consenso AI e visure**: l'estrazione automatica alla creazione di un
  cliente non parte senza consenso. È il comportamento voluto, e
  l'interfaccia lo segnala.
- **`vendor/` e `node_modules/`** erano corrotti all'inizio del lavoro (file
  mancanti): reinstallati da `composer.lock` e `package-lock.json`. Se
  ricapita, è il primo sospetto davanti a errori inspiegabili.

## Archivio documentale dei clienti

In archivio ci sono documenti d'identità di legali rappresentanti, bilanci e
dichiarazioni fiscali di aziende che non sono nostre. Le scelte qui sotto
seguono da quel fatto.

**I file stanno sul disco privato.** `storage/app/private/clients/{id}/`,
percorso configurabile in `config/finanza.php`. Non esiste nessuna rotta che
serva quella cartella come contenuto statico, e il percorso sul disco non
viene mai serializzato verso il frontend (`$hidden` sul modello, e un test lo
verifica sulla pagina dell'archivio). Un documento d'identità raggiungibile da
URL pubblico è un incidente, non un disservizio.

**Il download passa da un controller.** Verifica la policy e registra
l'accesso in `audit_logs` **prima** di inviare il contenuto: se la
registrazione avvenisse dopo, un errore in mezzo lascerebbe un download non
tracciato. Ogni download è attribuito a un utente, con data e nome del file.

**Il tipo MIME si verifica sul contenuto.** `getMimeType()` annusa il file,
non si fida dell'estensione né dell'header del browser: qui i file li carica
il cliente dal suo computer, e un eseguibile rinominato `.pdf` resta un
eseguibile. L'elenco dei tipi ammessi e la dimensione massima sono in
`config/finanza.php`, e il controllo sta nel **service** e non solo nella
validazione del form, perché gli import da Drive e i connettori futuri non
passano da un form.

**Il nome del file viene normalizzato.** Sul disco il nome è un ULID: quello
originale, che può contenere spazi, accenti e a volte frammenti di percorso,
resta in `original_filename` e si riusa solo al momento del download.

**Scansione antivirus: interfaccia pronta, nessuna implementazione attiva.**
`App\Services\Documents\Contracts\FileScanner` ha oggi una sola
implementazione, `NullFileScanner`, che non esamina niente e restituisce
**«non eseguita»**, non «pulito». La distinzione non è formale: l'interfaccia
dice all'operatore che il file non è stato controllato da nessuno, invece di
rassicurarlo. Un guasto dello scanner vale `failed`, anch'esso diverso da
`clean`. Un file segnalato come infetto non si può verificare, quindi non può
finire su una pratica. Attivare ClamAV significa registrare un'altra
implementazione in `AppServiceProvider`, senza toccare il flusso di
caricamento.

**Verifica e rifiuto sono atti con un responsabile.** Nessun documento nasce
verificato, nemmeno se lo carica lo staff: `verified_by` e `verified_at`
restano scritti. Il rifiuto pretende una motivazione, perché è il testo che il
cliente legge: senza, un documento rifiutato è un vicolo cieco e il cliente
ricarica lo stesso file.

**Niente si cancella davvero.** L'eliminazione è un soft delete e il file
resta sul disco: un documento potrebbe essere quello allegato a una domanda
già presentata, e cancellarlo renderebbe quella domanda non più
ricostruibile. Lo stesso vale per le versioni: caricare di nuovo un documento
crea una versione nuova e sposta la precedente a `is_current = false`.

**Il cliente non entra dalle rotte interne.** `/clients/{client}/documenti` è
riservata allo staff, come ogni pagina interna. `ClientDocumentPolicy`
riconosce già l'utente cliente sui propri documenti — carica e scarica, non
verifica né elimina — ma quei permessi serviranno all'Area Cliente, su rotte
proprie.
