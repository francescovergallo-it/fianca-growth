# MariaDB in produzione

> In sviluppo si usa SQLite, in produzione MariaDB. Non sono equivalenti, e le
> differenze non si vedono finché non si prova: **SQLite non applica gli enum,
> non controlla i tipi delle colonne, non valida il JSON e non ha un limite
> alla lunghezza dei nomi degli indici.** Tutto ciò che qui sotto è elencato
> passava in sviluppo e sarebbe fallito al primo rilascio.

In produzione gira **MariaDB 10.11.14** (letto da HUB il 23/12/2026), non la 11.4
delle prove qui sotto: per una prova fedele si usa la 10.11.

Verificato il 18/11/2026 su **MariaDB 11.4** con `innodb_default_row_format =
dynamic`: 70 migrazioni in salita, 70 in discesa, seeder completi, **937 test
su 937**.

Riverificato il 20/11/2026: **81 migrazioni in salita, in discesa e di nuovo
in salita**, seeder completi e rieseguibili, e **tutte e 75 le classi di test
eseguite su MariaDB, tutte verdi**.

Riverificato il **26/11/2026** dopo la validazione normativa: schema ricreato
da zero con i seeder completi e **1425 test su 1425**, zero fallimenti, in 24
blocchi sequenziali.

Il numero e' stato **verificato e non sommato a occhio**: `phpunit
--list-tests` conta 1425 casi in totale, e la somma dei blocchi fa 1425. E' il
controllo che distingue «tutta la base di test e' passata» da «sono passati i
blocchi che mi sono ricordato di lanciare» - e la differenza non si vede
guardando i risultati, perche' un blocco dimenticato non lascia traccia.

Resta **una** cosa, e va detta: non e' mai stata fatta **una sola corsa
ininterrotta** di `php artisan test` contro MariaDB. In questo ambiente la
finestra di esecuzione e' di 10 minuti e la suite dura di piu'; i blocchi piu'
pesanti ne prendono 4-7 da soli. Prima del rilascio va fatta su una macchina
che la possa portare a termine: una corsa unica verifica anche cio' che i
blocchi non vedono, cioe' le interferenze fra test di aree diverse.

### Un fallimento che non era del codice

Durante la verifica `GrantReportTest` e' fallito su 2 test, e poi e' passato
28 su 28 due volte di fila. La corsa fallita era stata lanciata **subito dopo
aver interrotto** un'altra corsa che usava gli stessi file: il processo ucciso
teneva ancora la directory condivisa di `Storage::fake('local')`.

Regola che ne esce, piu' stretta di «una suite alla volta»: **dopo aver
interrotto una corsa, verificare che il processo sia uscito** prima di
lanciarne un'altra. Un fallimento del genere non assomiglia a un problema di
ambiente - assomiglia a un bug negli export - e si inseguirebbe nel posto
sbagliato.

### Perche' a blocchi, e perche' lenta

Su MariaDB la suite intera dura **ore**, non minuti, e un singolo test puo'
costare 50 secondi. Non e' lentezza del codice di produzione: e' il costo dei
**fixture**. Le classi piu' pesanti costruiscono due aziende complete - pratiche,
piano, spese, documenti, avvisi - prima di *ogni* test, passando dai service
veri; su SQLite in memoria quegli insert sono gratis, su MariaDB ognuno paga il
giro TCP verso il contenitore.

Conseguenza pratica: la verifica va fatta a blocchi, **uno per volta**, e
dopo aver interrotto un blocco si aspetta che il processo esca. Due suite che
si sovrappongono condividono la directory di `Storage::fake('local')` e
producono fallimenti falsi in file che non si stanno nemmeno toccando - vedi
il caso di `GrantReportTest` qui sopra.

---

## 1. Come si prova

Serve Docker. Il database di prova vive in un contenitore e non tocca niente.

```bash
# 1. il contenitore
docker run -d --name fianca-mariadb-test \
  -e MARIADB_ROOT_PASSWORD=prova \
  -e MARIADB_DATABASE=fianca_test \
  -p 3399:3306 mariadb:11.4

# 2. le variabili (hanno la precedenza sul .env e su phpunit.xml)
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3399 \
       DB_DATABASE=fianca_test DB_USERNAME=root DB_PASSWORD=prova

# 3. schema in salita, in discesa, e con i seeder
php artisan migrate --force
php artisan migrate:reset --force
php artisan migrate:fresh --seed --force

# 4. la prova che conta: la suite contro MariaDB
php artisan test
```

Il punto 4 non è un extra. Lo schema che regge **non** garantisce che le query
lo facciano: i due problemi più gravi trovati erano nel codice applicativo, non
nelle migrazioni.

---

## 2. Versione minima

**MariaDB ≥ 10.2** con row format `DYNAMIC` (il default da 10.2). Il motivo:
alcuni indici unici sono su `VARCHAR(255)`, cioè ~1020 byte in `utf8mb4`.

| Versione | Limite chiave InnoDB | Esito |
| --- | --- | --- |
| MariaDB 10.2+ (DYNAMIC) | 3072 byte | funziona |
| MariaDB 10.1, MySQL 5.6 | 767 byte | **le migrazioni falliscono** |

Le colonne interessate: `users.email`, `app_settings.key`,
`document_types.code`, `client_notifications.dedupe_key`. La via alternativa
sarebbe `Schema::defaultStringLength(191)`, che però accorcia colonne già
popolate: visto che qualunque MariaDB installato oggi è ≥ 10.6, si è scelto di
**dichiarare il requisito** invece di modificare lo schema.

---

## 3. Cosa è stato corretto, e perché SQLite non lo vedeva

### 3.1 Due migrazioni con lo stesso timestamp — *schema*

`add_grant_reference_id_to_projects` e `create_grant_references_table` avevano
lo stesso timestamp. A parità di timestamp Laravel ordina per **nome**, e
`add_…` viene prima di `create_…`: la chiave esterna si creava su una tabella
che non esisteva ancora. Stessa cosa per
`add_contract_columns_to_action_plans` / `create_project_contract_uploads`.

SQLite accetta un riferimento a una tabella assente; MariaDB risponde
«errno 150, Foreign key constraint is incorrectly formed».

Correzione: le due migrazioni `add_…` sono state **rinominate** a un timestamp
successivo, e il loro `up()` è ora idempotente — il rinomino le fa risultare
nuove sui database in cui erano già state eseguite col vecchio nome.

### 3.2 Tre nomi di indice oltre i 64 caratteri — *schema*

MySQL e MariaDB si fermano a 64 caratteri per un identificatore; SQLite non ha
limite. I nomi generati automaticamente da Laravel li superavano in tre punti,
ora hanno un nome esplicito:

| Tabella | Generato (troppo lungo) | Nome assegnato |
| --- | --- | --- |
| `grant_application_status_history` | 70 caratteri | `gash_application_changed_index` |
| `grant_application_documents` | 65 caratteri | `gad_requirement_foreign` |
| `investment_plan_versions` | 67 caratteri | `ipv_application_version_unique` |

### 3.3 Due `down()` che eliminavano l'indice di una chiave esterna — *schema*

Su MySQL e MariaDB una chiave esterna **pretende** un indice sulla propria
colonna. In due rollback l'indice veniva eliminato prima del vincolo che lo
usava: «Cannot drop index: needed in a foreign key constraint». SQLite non ha
quel legame.

- `time_entries`: l'indice `(action_plan_id, activity_date)` non va eliminato a
  parte — `dropConstrainedForeignId` porta via vincolo, colonna e indice nel
  giusto ordine;
- `processes`: l'indice unico `(project_id, code)` era **l'unico** a soddisfare
  la chiave esterna su `project_id`. Il `down()` ora rimuove il vincolo,
  elimina l'unico e **rimette** il vincolo con lo stesso `cascadeOnDelete`, così
  la tabella torna esattamente nella forma precedente.

### 3.4 Una colonna `json` che conteneva testo cifrato — *schema*

`users.google_workspace_token` era dichiarata `json`, ma il cast del modello è
`encrypted:array`: dentro c'è una stringa cifrata, non un oggetto JSON.

MariaDB implementa `JSON` come `LONGTEXT` più un vincolo
`CHECK (json_valid(colonna))`, e rifiutava il salvataggio del token. Si sarebbe
visto **al primo collegamento a Google Workspace in produzione** — un'azione
che si fa una volta e che, fallendo, sembra un problema di Google.

Corretta con una migrazione nuova (`2026_11_18_090000`) che porta la colonna a
`text` e rimuove **esplicitamente** il vincolo: cambiare il tipo non porta via
il `CHECK`, che per MariaDB è un oggetto a sé con un nome proprio.

Le altre 29 colonne `json` contengono JSON vero e non sono state toccate.

### 3.5 La migrazione dati delle commesse non riconosceva nessuno stato — **bug di produzione**

`projects.status` è un enum: `draft|active|paused|completed|archived`. La
migrazione che converte le vecchie commesse in pratiche confrontava quel valore
con `chiuso`, `completato`, `closed`, `sospeso`, `annullato` — **nessuno dei
quali può esistere**. Risultato: *ogni* commessa migrata diventava «in
preparazione», comprese quelle chiuse, facendo ripartire i controlli di
rendicontazione su pratiche già finite.

Il test non lo vedeva perché inseriva i valori italiani in SQLite, che non
applica gli enum: la mappatura sembrava corretta su dati che in produzione non
possono esistere.

Ora confronta i valori reali (`completed` → Chiusa, `archived` → Archiviata,
tutto il resto → In preparazione), tollerando le varianti testuali per un
database restaurato da un backup più vecchio. `paused` resta «in preparazione»
e non «archiviata»: una commessa sospesa non è chiusa, e archiviarla la farebbe
sparire dagli elenchi.

### 3.6 Gli interventi per priorità erano sempre zero — **bug di produzione**

`PlanVarianceService::interventions()` raggruppava confrontando
`priority_level` — una colonna **intera** da 1 a 4 — con le stringhe
`critical|high|medium|low`, che non esistono da nessuna parte. Tutti i
contatori valevano zero.

**Uno zero non si nota**: si legge come «nessun intervento critico aperto».
Questo è il motivo per cui il bug è sopravvissuto a un test che lo copriva: il
test scriveva la stringa nella colonna intera, e SQLite la accettava.

Ora i livelli arrivano da `Intervention::PRIORITY_LABELS` (1 = Immediato … 4 =
Strutturale), che è l'unica fonte, e il risultato porta il numero **e**
l'etichetta.

---

## 4. Cosa non ha dato problemi

Verificato e portabile senza modifiche: nessun default su colonne `TEXT`,
nessun indice `FULLTEXT`, nessuna colonna generata, nessuna query dentro i
JSON (`whereJsonContains` non è mai usato), nessun `PRAGMA` o costrutto
specifico di SQLite, nessun `GROUP BY` che dipenda da `ONLY_FULL_GROUP_BY`
(disattivo per default su MariaDB).

---

## 5. Perché conviene rifarlo prima di ogni rilascio

Quattro dei sei problemi sopra erano invisibili in sviluppo **per costruzione**:
SQLite non ha il controllo che li rivela. Due erano bug di comportamento che un
test verde copriva.

La prova dura circa tre minuti:

```bash
docker start fianca-mariadb-test
export DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3399 \
       DB_DATABASE=fianca_suite DB_USERNAME=root DB_PASSWORD=prova
php artisan migrate:fresh --force && php artisan test
```

Vale la pena metterla nello script di rilascio, o almeno eseguirla ogni volta
che si aggiunge una migrazione o si tocca un enum.
