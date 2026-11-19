# Istruttoria, carico di lavoro, incassi (P5)

Come una pratica si rompe in attività, chi le fa, quando scadono, e come il
denaro entra — o non entra.

Tre cose che la fase tiene insieme di proposito:

1. **Le attività** di una pratica, con un peso e una scadenza calcolata a
   ritroso.
2. **Il carico** delle persone, misurato in peso e non in numero di righe.
3. **Gli incassi**, confermati dal supervisore, che sbloccano il lavoro.

---

## 1. Le attività (`work_items`)

Una pratica assegnata a una persona sola è una scatola chiusa: chi la segue sa
cosa resta da fare e nessun altro lo sa. Se si blocca, il blocco è visibile
solo a chi lo subisce, e il carico dello studio resta una sensazione.

### I modelli

`work_item_templates` descrive **cosa si fa di solito**:

| Colonna | Significato |
|---|---|
| `grant_program_id` | il bando; `null` = modello generico dello studio |
| `title`, `description`, `category` | cosa va fatto |
| `weight` | quanto pesa (punti, non ore) |
| `days_before_reference` | quanti giorni prima della data di riferimento scade |
| `sort_order`, `is_active` | ordine e disattivazione |

`WorkItemService::templatesFor()` prende **i modelli del bando se ce ne sono**,
altrimenti quelli generici. Non li mischia: un bando con attività proprie
descrive un processo suo, e aggiungerci i generici produrrebbe un elenco che
nessuno ha pensato.

I modelli di partenza stanno in `WorkItemTemplateSeeder` (sei attività, dalla
raccolta documenti al protocollo) e **sono nel seed di default**, al contrario
del bando di esempio: non contengono niente di normativo, e senza di loro la
generazione delle attività non parte affatto. Il seeder è idempotente e
riconosce i modelli dal titolo, quindi rieseguirlo non duplica e non
sovrascrive i pesi corretti a mano.

**Non è il processo dello studio**: è lo scheletro comune a quasi ogni pratica,
da calibrare. Pesi e giorni sbagliati non producono conseguenze normative,
producono scadenze che non tornano con la realtà.

### Dove si modificano

| Cosa | Dove |
|---|---|
| I modelli **di un bando** | la pagina del bando, sezione «Attività dell'istruttoria» |
| I modelli **generici** dello studio | `/modelli-attivita`, raggiungibile dalla Supervisione |

Li scrive **chi vede l'intero portafoglio** (supervisore e amministratore), non
chi tiene il catalogo: il catalogo del bando è dato normativo e resta
all'admin, qui si descrive *come lavora lo studio*, e lo sa chi distribuisce e
verifica il lavoro.

La pagina del bando mostra i generici **solo quando valgono davvero** — cioè
quando il bando non ha attività proprie — e in sola lettura. Elencarli accanto
ai propri farebbe credere che si sommino, e qualcuno li duplicherebbe su ogni
bando «per sicurezza»; modificarli da lì cambierebbe il processo di *ogni*
bando senza che la pagina lo dica.

Due cose che il servizio impone, e che valgono più di qualunque avviso:

- **un modello già usato non si cancella, si disattiva.**
  `work_items.work_item_template_id` è `nullOnDelete`: cancellando il modello
  il legame si spezza, e da quel momento `recalculateDueDates()` non sa più di
  quanti giorni anticipare quelle attività — le scadenze smettono di seguire la
  data di riferimento **senza che niente lo segnali**. Disattivato, il modello
  non genera più niente di nuovo e le pratiche in corso continuano a
  funzionare. L'interfaccia dice «Disattiva» invece di «Elimina» quando il
  modello è in uso, e dice quante attività lo usano prima che si prema;
- **correggere un modello non sposta le attività già generate.** Un'attività in
  corso è lavoro di qualcuno, con una scadenza su cui si è organizzato:
  riscriverla da sotto sposterebbe le date di tutti senza avvisare nessuno. Il
  peso e i giorni nuovi valgono dalle pratiche successive, e il messaggio di
  conferma lo dice.

### Il peso, non le ore

`weight` è in punti. Stimare le ore di un'istruttoria produce numeri che
nessuno rispetta; stimare che «il piano degli investimenti pesa quattro volte
il protocollo» è una cosa che in studio si sa dire. Il carico e l'avanzamento
sono quindi **somme di peso**:

- una pratica con due attività da 1 e 9 punti, con la leggera chiusa, è al
  **10%** — non al 50%.

### Le scadenze vanno a ritroso

La cascata parte dalla **data di riferimento** e sottrae
`days_before_reference`. È l'unico verso in cui le date di un'istruttoria hanno
senso: nessuno decide quando iniziare, si decide entro quando bisogna aver
finito.

`GrantProgramDates::referenceFor()` sceglie, in ordine:

1. `submitted_at` della pratica — se è già stata presentata, è lei il perno;
2. `window_closes_at` del bando — la chiusura dello sportello;
3. **`null`**, e allora le attività nascono senza scadenza.

Il terzo caso è deliberato: inventare una data su un bando senza finestra
dichiarata riempirebbe l'agenda di scadenze finte, e una scadenza finta
insegna a ignorare quelle vere.

`due_source` distingue `derived` da `manual`. `recalculateDueDates()` tocca
**solo** le derivate: chi ha forzato una data l'ha fatto sapendo qualcosa che
il calcolo non sa.

### Stati e passaggi di mano

Stati: `todo` → `in_progress` → `done` → (verificata), più `blocked` e
`cancelled`.

Regole che il servizio impone, non la UI:

- **bloccare richiede un motivo.** Un'attività ferma senza motivo e una lenta
  si somigliano, e il supervisore se ne accorge solo alla scadenza.
- **chi esegue non verifica il proprio lavoro** — `verify()` rifiuta se
  `completed_by` è l'attore. Una verifica che si può fare da sé non è una
  verifica, è un secondo clic.
- **si assegna solo a chi può scrivere.** Assegnare a un visualizzatore
  produrrebbe un'attività che il destinatario non può nemmeno aprire.
- **i passaggi di consegna si registrano** in `work_item_handovers` — ma solo
  se cambia davvero qualcosa. Riassegnare alla stessa persona non è un
  passaggio, e scriverlo riempirebbe lo storico di righe che non raccontano
  niente, rendendo invisibili quelle che contano.

### Il carico (`WorkloadService`)

| Metodo | Risposta |
|---|---|
| `overview()` | il carico di tutti, in punti |
| `dayFor()` | la giornata di una persona: in ritardo / oggi / prossime |
| `suggestFor()` | a chi assegnare, con carico ed esperienza sul bando |
| `supervision()` | pratiche senza lavoro, attività bloccate, da verificare |
| `forApplication()` | avanzamento in peso, con lo spaccato per stato |
| `performance()` | concluse, puntualità, tempo medio per persona |

Due scelte che vale la pena conoscere prima di leggere i numeri:

- **la percentuale di carico appare solo se la capacità è dichiarata**
  (`users.weekly_capacity`). Con un denominatore inventato, «al 140%» e «al
  40%» sarebbero la stessa informazione: nessuna.
- **il tempo medio esiste solo se qualcuno ha segnato l'inizio.** Senza
  `started_at` la media non si può calcolare, e misurarla dalla creazione
  farebbe sembrare lento chi ha solo aspettato il proprio turno.

`performance()` dichiara in fondo **cosa non misura**: non la difficoltà delle
pratiche, non il tempo passato ad aspettare il cliente. Serve a non far
diventare la pagina una classifica.

---

## 2. Gli incassi (`CollectionService`)

### Conferma il supervisore

Richiesta esplicita del committente, e la ragione è strutturale: chi lavora una
pratica ha un interesse a dichiararla pagata — sblocca l'istruttoria, chiude
una riga che dà fastidio. Il modo più semplice per non mettere nessuno in
quella posizione è non dargli il bottone.

Conferma chi vede l'intero portafoglio (`UserRole::seesFullPortfolio()`:
supervisore, amministratore, superadmin). L'operatore riceve 403 sia sulla
rotta sia nel servizio.

### Atteso e ricevuto sono due date

`billable_payments` tiene **`due_at`** (scadenza di incasso) e
**`received_at`** separate. Con una colonna sola non si potrebbe rispondere a
«cosa doveva entrare questo mese e non è entrato» — che è esattamente la
domanda per cui esiste la pagina.

Confermare un pagamento significa registrare **quanto** ed **entro quando**;
l'incasso vero è un secondo atto (`markReceived()`).

Un incasso può arrivare in più volte: gli importi si sommano, e la voce passa a
`paid` solo quando coprono il maturato. **Non si registra più del residuo**: un
importo superiore non è un pagamento generoso, è un errore di digitazione o la
riga sbagliata, e lasciato passare falserebbe l'incassato di tutto lo studio.

### Il quadro contabile

`accounting()` restituisce cinque numeri che non vanno confusi:

| Voce | Cos'è |
|---|---|
| `accrued` | maturato dai mandati |
| `collected` | registrato come **ricevuto** |
| `expected` | confermato con una scadenza, non ancora ricevuto |
| `overdue` | fra gli attesi, quelli con la scadenza passata |
| `unscheduled` | maturato di cui **nessuno si è ancora occupato** |

`unscheduled` è la riga che si vede solo qui: una voce senza nessun incasso
registrato non è «da incassare fra poco», e confusa con l'atteso scomparirebbe.

Il risultato porta con sé una `note` che dice da dove vengono i numeri —
«importi registrati in piattaforma, non la contabilità ufficiale». Senza
dirlo, questa pagina verrebbe usata per quadrare la banca, e non quadrerebbe
mai.

### Il lavoro parte a pagamento ricevuto

`WorkItemService::readiness()` è la domanda «si può iniziare?». Guarda i soldi
**ricevuti**, non quelli attesi: fra la scadenza fissata e il bonifico passano
settimane, e sono settimane di lavoro fatto su una promessa.

Dietro un interruttore:

    FIANCA_WORK_REQUIRES_PAID_SETUP=false   # default

Spento per default perché le pratiche già in corso non hanno incassi
registrati in piattaforma: acceso su un archivio esistente bloccherebbe tutto
il lavoro in essere. Si accende quando gli incassi storici sono stati caricati.

Se manca un mandato firmato, `readiness()` lo dice con parole sue invece di
rispondere «non incassato»: senza mandato non c'è nemmeno un'istruttoria da
incassare.

---

## 3. La fattura la emette FIANCA Hub

**Qui non si emettono fatture.** L'hub ha già il suo sistema fino
all'emissione: la piattaforma decide *cosa* va fatturato — il mandato, le
condizioni congelate, l'importo maturato, la spiegazione del calcolo — e lo
consegna.

La cucitura è già in piedi:

| Pezzo | Dove |
|---|---|
| Contratto | `App\Services\Invoicing\Contracts\InvoicingGateway` |
| Esito di una consegna | `App\Services\Invoicing\Contracts\InvoiceHandoff` |
| Implementazione attuale | `Gateways\NullInvoicingGateway` (dichiara `isConfigured() === false`) |
| Comando | `php artisan fianca:billing-handoff [--json] [--limit=100]` |

Finché l'hub non è collegato **il comando non fallisce**: avvisa che
l'integrazione manca e lascia le voci nell'elenco di ciò che va fatturato a
mano. Un comando che va in errore ogni notte per un'integrazione non ancora
attiva insegna a ignorare gli errori di quel comando.

`--json` stampa il contenuto che verrebbe consegnato. Serve a due cose: a
concordare il formato con l'hub prima di collegarlo, e a fatturare a mano nel
frattempo.

Nel payload viaggia anche l'**`explanation`** del calcolo, di proposito: in
fattura ci finisce una cifra, e la domanda «da dove esce» arriva sempre.

Una voce passa a `invoiced` **solo con un riferimento di fattura**. Segnarla
fatturata senza il numero la toglierebbe dall'elenco senza lasciare il modo di
ritrovarla: sparirebbe da qui e non comparirebbe da nessun'altra parte.

### [CHIEDERE] Cosa serve dall'hub

Per scrivere l'adattatore vero servono, dal committente:

1. **l'interfaccia dell'hub** — endpoint HTTP, coda, tabella condivisa?
2. **chi è l'anagrafica buona**: il cliente esiste già nell'hub con un suo id,
   o va creato dalla piattaforma? Serve una `clients.external_ref`.
3. **cosa torna indietro**: numero di fattura e data, e cosa succede se
   l'emissione viene annullata lì.
4. **se l'incasso lo sa già l'hub**: se la riconciliazione bancaria è sua,
   `markReceived()` dovrebbe essere alimentato da lui e non a mano.

---

## Pagine e permessi

| Pagina | Rotta | Chi |
|---|---|---|
| Il mio lavoro | `work.mine` | chi può scrivere |
| Supervisione | `work.supervision` | supervisore e oltre |
| Contabilità | `work.accounting` | supervisore e oltre |
| Istruttoria della pratica | sezione in `Grants/Applications/Show` | chi vede la pratica |
| Modelli di attività dello studio | `work-item-templates.index` | supervisore e oltre |
| Modelli di attività di un bando | sezione in `Grants/Programs/Show` | lettura: staff · scrittura: supervisore e oltre |

«Il mio lavoro» non compare ai visualizzatori: non hanno attività da fare, e
una voce di menu che porta a una pagina sempre vuota si impara a ignorare.

Il permesso condiviso al frontend è `auth.can.supervise`, distinto da
`administer`: il supervisore non gestisce utenti né configurazioni, ma vede il
carico di tutti e conferma gli incassi.

---

## Configurazione

| Chiave | Default | Cosa fa |
|---|---|---|
| `FIANCA_WORK_REQUIRES_PAID_SETUP` | `false` | lega la generazione delle attività all'incasso dell'istruttoria |

---

## Migrazioni

| File | Cosa aggiunge |
|---|---|
| `2026_11_19_120000_create_work_items_tables` | `work_item_templates`, `work_items`, `work_item_handovers`, `users.weekly_capacity` |
| `2026_11_19_130000_create_billable_payments_table` | `billable_payments` |

Entrambe reversibili (`down()` verificato su MariaDB con un giro
up/down/up).

---

## Test

| File | Cosa copre |
|---|---|
| `tests/Feature/Work/WorkItemTest.php` | 20 test: cascata delle scadenze, nessuna data inventata, rigenerazione senza doppioni, passaggi di mano, «chi esegue non verifica», avanzamento in peso, carico in punti, permessi, isolamento fra pratiche |
| `tests/Feature/Mandates/CollectionTest.php` | 14 test: chi conferma, atteso ≠ ricevuto, incasso in più volte, residuo non superabile, il lavoro che parte solo a denaro entrato, quadro contabile, consegna all'hub |
| `tests/Feature/Work/WorkItemTemplateTest.php` | 16 test: chi scrive i modelli, peso zero e giorni negativi rifiutati, correggere senza spostare le attività in corso, il modello usato che si disattiva invece di sparire, il disattivato che non genera più, quale dei due elenchi vale |

---

## Cosa resta

- **Adattatore FIANCA Hub** — vedi `[CHIEDERE]` sopra.
- **Calibrazione di pesi e giorni** dei modelli generici su come lavora
  davvero lo studio: sbagliati non fanno danni normativi, fanno solo scadenze
  che non tornano con la realtà.
