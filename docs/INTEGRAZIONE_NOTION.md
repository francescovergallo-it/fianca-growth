# Integrazione Notion

> FIANCA Growth resta la fonte di verità. Notion è una comodità di lettura e
> di raccolta, non un secondo archivio.

Questa pagina spiega cosa l'integrazione fa, cosa **non** fa, e perché.

---

## 1. In sintesi

| | In uscita (FIANCA → Notion) | In entrata (Notion → FIANCA) |
|---|---|---|
| **Cosa** | Pratiche, scadenze/avvisi, azioni del piano, anagrafica essenziale | Note di riunione, anagrafiche (CRM) |
| **Quando** | Appena qualcosa cambia (coda) + riallineamento notturno 02:30 | Import notturno 02:50, oppure a mano |
| **Cosa scrive** | Metadati operativi e un **link** a FIANCA | Note interne sul cliente; schede azienda **nuove** |
| **Cosa non fa** | Non manda documenti, importi di bilancio, dati personali, analisi AI | Non modifica **mai** una scheda esistente |
| **Consenso** | Per singola azienda, **spento per default** | Nessun consenso richiesto: entra, non esce |

---

## 2. Cosa NON va su Notion

Mai, e non è una dimenticanza da colmare:

- file e documenti dei clienti;
- fatture, importi di bilancio, dati finanziari;
- dati personali di soci o dipendenti;
- analisi e output dell'AI;
- note interne della pratica (`internal_notes`);
- partita IVA, indirizzi e contatti nell'anagrafica in uscita.

**Perché.** Notion è un servizio di terze parti su cui non abbiamo controllo di
accesso per cliente: chiunque veda il database vede tutte le righe. Il consenso
che i clienti hanno dato riguarda il trattamento nello studio. Quello che esce
sono metadati e un link — chi vuole il dato apre FIANCA, dove l'accesso è
registrato.

---

## 3. Configurazione

### 3.1 L'integrazione in Notion

1. vai su `notion.so/my-integrations` → **New integration** (interna);
2. copia il token (`ntn_…`);
3. **condividi ogni database con l'integrazione**: apri il database in Notion,
   menu `…` → **Connections** → aggiungi l'integrazione.

> Il punto 3 è l'errore più comune in assoluto. In Notion un'integrazione vede
> solo le pagine che le sono state condivise **esplicitamente**: un database
> creato dopo non lo è, e la prova di connessione risponde «non trovato».

### 3.2 In FIANCA

**Configurazioni → Notion**: interruttore generale, token (conservato cifrato,
mai mostrato per intero) e gli ID dei database. L'ID è la stringa di 32
caratteri nell'URL della pagina.

**Un ID vuoto non è un errore**: è il modo di sincronizzare solo ciò che serve.
Chi usa Notion per l'agenda e non per il CRM imposta solo scadenze e azioni.

**Configurazioni → Integrazioni** mostra lo stato, prova la connessione e ogni
singolo database, elenca gli errori e le righe da decidere.

### 3.3 I nomi delle colonne

Sono configurabili in `config/notion.php` (`properties`). I nomi delle colonne
di un database Notion li decide chi lo ha creato, e imporre i nostri
obbligherebbe a rifare un database esistente.

Due vincoli da conoscere:

- la chiave `title` indica **quale proprietà è il titolo** della pagina. In
  Notion ogni database ne ha esattamente una, e scrivere su una proprietà di
  testo normale produce pagine senza nome;
- una proprietà **non mappata non si manda**. Notion rifiuta l'intera richiesta
  se una proprietà non esiste nel database, quindi un campo in più farebbe
  fallire la sincronizzazione di tutto il resto.

---

## 4. In uscita

### 4.1 Il consenso è per azienda

`clients.notion_sync_enabled`, **spento per default**, si attiva dalla scheda
dell'azienda. I dati di un'azienda non escono verso un servizio esterno perché
qualcuno ha attivato un'integrazione, ma perché per quell'azienda si è deciso
di farlo.

**Spegnendolo, le pagine già create vengono archiviate** su Notion. Lasciarle
là significherebbe che spegnere il consenso non fa niente di visibile, e chi lo
spegne crede che i dati siano stati ritirati. Si **archiviano** e non si
eliminano: una pagina cancellata porta via i commenti e i collegamenti che
qualcuno ci ha messo dentro, e quelli non sono nostri.

### 4.2 Quando parte

| Evento | Cosa si aggiorna |
|---|---|
| Cambio di stato di una pratica | la pagina della pratica |
| Nuovo avviso | la pagina della scadenza |
| Consenso attivato su un'azienda | anagrafica + tutte le sue pratiche |
| Ogni notte alle 02:30 | tutto ciò che è cambiato |

Il riallineamento notturno non è ridondante: copre i job persi quando il worker
era giù, le pagine modificate a mano su Notion, e i **campi calcolati**, che
cambiano senza che nessuno tocchi il record — la quota di spesa cambia quando
si conferma una fattura, e «giorni alla scadenza» cambia da solo ogni notte.

### 4.3 Perché non duplica

`notion_sync_links` tiene, per ogni record e destinazione, l'id della pagina
Notion e un `content_hash` del contenuto inviato. Se l'hash non cambia non si
riscrive; se la pagina esiste si aggiorna. Il vincolo unico su
(tipo, id, destinazione) lo garantisce a livello di database, non solo nel
codice: due job in parallelo sulla stessa pratica non possono creare due pagine.

Senza, dopo una settimana di riallineamenti notturni il database Notion
conterrebbe sette copie di ogni pratica, e nessuno saprebbe quale guardare.

---

## 5. In entrata

In entrata non ci sono eventi — Notion non avvisa quando qualcuno scrive —
quindi l'import notturno (02:50) è l'unico modo in cui i dati arrivano.
Il pulsante **Importa adesso** lo anticipa.

### 5.1 Note di riunione

Le note scritte in Notion diventano **note interne** sulla scheda dell'azienda
(tabella `client_notes`), visibili in *Cliente → Note interne*.

Una nota importata **non si modifica in FIANCA**: il prossimo import la
sovrascriverebbe, e un testo che scompare senza spiegazione fa smettere di
fidarsi dello strumento. Il link «Apri in Notion» porta dove si modifica.

**A quale azienda appartiene una nota.** Due strade, in ordine di affidabilità:

1. una **relazione** verso il database dei clienti. Se quel cliente è già
   uscito da FIANCA, la pagina collegata è la nostra e il riconoscimento è
   esatto;
2. il **testo** (titolo, `select`, testo semplice), confrontato sulla ragione
   sociale normalizzata: «Rossi S.r.l.» e «ROSSI SRL» sono la stessa azienda.

Se non si riesce ad attribuirla — azienda assente, o due aziende che si
chiamano allo stesso modo — **la nota non si importa** e il motivo finisce nel
registro. Appenderla al cliente sbagliato è peggio che non importarla: il
verbale di una riunione finirebbe nella scheda di un'altra azienda e chi lo
legge lo prende per buono.

### 5.2 Anagrafiche (CRM)

> **L'import crea i clienti che non esistono e non modifica mai quelli
> esistenti.**

Dove i dati divergono, le differenze si **segnalano** in *Integrazioni → Da
decidere* e si recepiscono a mano se vanno recepite. Un import che sostituisce
una partita IVA corretta con una sbagliata scritta di fretta in Notion fa un
danno che nessuno nota per mesi.

Il riconoscimento di un'azienda già presente usa prima la **partita IVA** (la
ragione sociale si scrive in dieci modi, la partita IVA in uno), poi la ragione
sociale normalizzata.

Si leggono solo campi **anagrafici**: ragione sociale, partita IVA, provincia,
città, ATECO, dimensione, referente, email, telefono. Mai stati, importi o date
— non esiste nemmeno la mappatura per leggerli.

**La dimensione è obbligatoria.** Una riga senza `Dimensione` (o con un valore
non riconosciuto) **non crea la scheda**: `company_size` decide l'intensità di
aiuto e l'ammissibilità al bando, e scegliere «micro» per difetto
significherebbe che una media impresa si presenta con l'intensità sbagliata, e
nessuno lo nota finché non arriva il diniego. Si accettano sia i valori tecnici
(`micro`, `piccola`, `media`, `startup`) sia le etichette per esteso
(«Piccola impresa»).

**Una scheda creata dall'import** ha, per scelta:

- `notion_sync_enabled` **spento**: averla importata da Notion non è il consenso
  a mandarle i dati verso Notion. Sono due decisioni diverse;
- **nessun collaboratore assegnato**: l'import non sa chi segue l'azienda, e
  assegnare a caso darebbe accesso a chi non deve averlo. Finché non si
  assegna, la scheda la vedono gli amministratori;
- **nessun consenso AI**: si raccoglie dal cliente, non si importa.

La creazione resta nel **registro degli accessi** (`client.imported_from_notion`):
una scheda che compare dal nulla non si deve poter spiegare solo con «l'avrà
creata qualcuno».

### 5.3 Il registro degli import

`notion_import_logs` conserva cosa è stato fatto e, soprattutto, cosa **non**
è stato fatto: righe non importate con il motivo, e differenze non applicate.
È l'unico posto in cui quelle segnalazioni esistono, quindi la pulizia
automatica (60 giorni) **non le rimuove** — butta solo le righe «già
allineato», che sono rumore.

---

## 6. Limiti di Notion che l'integrazione gestisce

**Frequenza.** Notion accetta circa 3 richieste al secondo; superarlo
restituisce 429 e, insistendo, blocca l'integrazione. La pausa è calcolata
sull'ultima chiamata e condivisa fra processi tramite cache, perché due worker
in parallelo non devono sommare le loro frequenze.

**Tentativi.** Solo 429 e 5xx si ritentano, con attesa crescente (1s, 2s, 4s).
Un 401 (token sbagliato), un 404 (database non condiviso) o un 400 (proprietà
inesistente) non migliorano riprovando, e ritentarli maschera l'errore vero
dietro tre tentativi.

**Tetto alle righe in entrata.** 200 per esecuzione (`NOTION_IMPORT_MAX_PAGES`):
un database con tremila righe farebbe trenta richieste di fila. Le righe oltre
il tetto **si dichiarano** nel registro — un troncamento silenzioso si legge
come «importato tutto».

**Versione dell'API fissa** (`2022-06-28`). Notion cambia il formato delle
proprietà fra versioni, e seguire «l'ultima» significa che una mattina la
sincronizzazione smette di funzionare per un cambio che nessuno ha chiesto.

**Virgole nei `select`.** Notion le rifiuta nei nomi delle opzioni, con un
`validation_error` che non nomina il campo: vengono sostituite in automatico.

---

## 7. Gli errori

Un errore si **scrive** in `notion_sync_links.last_error` e **non si propaga**:
un job che solleva viene ritentato dalla coda, e un errore di configurazione
verrebbe ritentato per sempre.

Dopo **cinque** fallimenti di fila la sincronizzazione automatica si ferma su
quel record. Serve a non ripartire ogni notte su un problema che non si risolve
da sé — un database rinominato, una proprietà cancellata. Risolto il motivo,
*Integrazioni → Riprova tutti* la riattiva.

Gli errori si vedono con il **nome del record** («Pratica PRA-012», non
«syncable_id 47»), perché una sincronizzazione che fallisce in silenzio è
peggio di una che non esiste: si continua a guardare un Notion fermo credendolo
aggiornato.

Messaggi tradotti in italiano, con cosa fare:

| Codice Notion | Significa |
|---|---|
| `unauthorized` | token non valido o revocato |
| `object_not_found` | database non condiviso con l'integrazione (Connections) |
| `validation_error` | una proprietà non esiste o ha un formato diverso |
| `rate_limited` | troppe richieste: si ritenta da solo |

---

## 8. Comandi

```bash
# Riallinea verso Notion (tutto, o una destinazione)
php artisan fianca:sync-notion
php artisan fianca:sync-notion --target=applications

# Riscrive tutto, ignorando gli hash: serve dopo un cambio nella mappatura
# delle proprietà, quando il contenuto in FIANCA non è cambiato ma quello
# che va scritto su Notion sì
php artisan fianca:sync-notion --force

# Importa da Notion (entrambe le direzioni, o una)
php artisan fianca:import-notion
php artisan fianca:import-notion --target=meeting_notes
php artisan fianca:import-notion --target=crm
```

Entrambi sono pianificati (`routes/console.php`) e richiedono che `schedule:run`
e un **queue worker** siano attivi in produzione: senza worker, gli
aggiornamenti immediati non partono e resta solo il riallineamento notturno.

---

## 9. Dove guardare nel codice

| File | Cosa |
|---|---|
| `config/notion.php` | database, mappatura delle proprietà, limiti |
| `app/Services/Integrations/Notion/NotionConnector.php` | unico punto che parla con l'API: frequenza, tentativi, errori leggibili |
| `app/Services/Integrations/Notion/NotionSyncService.php` | in uscita: cosa esce e cosa no, idempotenza |
| `app/Services/Integrations/Notion/NotionImportService.php` | in entrata: riconoscimento del cliente, regola «crea ma non sovrascrive» |
| `app/Models/NotionSyncLink.php` | il collegamento record ↔ pagina |
| `app/Models/NotionImportLog.php` | il registro di cosa non è stato fatto |
| `app/Jobs/SyncToNotion.php`, `app/Jobs/ImportFromNotionJob.php` | l'esecuzione in coda |
| `tests/Feature/Integrations/NotionSyncTest.php` | 36 test in uscita, client simulato |
| `tests/Feature/Integrations/NotionImportTest.php` | 39 test in entrata, client simulato |

I test non fanno **nessuna chiamata reale**: si intercetta il livello HTTP.
