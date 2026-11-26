# Rendicontazione: il ciclo documentale di una spesa

> Seconda fase del brief sulla rendicontazione (26/11/2026, §2). La prima è il
> [censimento delle spese](TASSONOMIA_SPESE.md), che resta il prerequisito.

## Il livello che mancava

Il modello ragionava per **fatture**. Ma un acquisto da 500.000 euro con un
acconto da 30.000 è *una* spesa con due fatture, un DDT, due bonifici e una
liberatoria.

Guardando le fatture una per una non si può rispondere alla domanda che conta —
**«questa spesa è completa?»**. Si vede una fattura pagata e si conclude di sì,
mentre restano 470.000 da fatturare.

Il **procurement** è quella domanda fatta diventare una riga. Non sostituisce
`expenses`: le fatture restano dove sono, con le loro righe e i loro pagamenti,
e puntano all'acquisto.

## Due numeri che non si confondono

| Domanda | Risposta nel caso dell'acconto |
|---|---|
| quanto resta da **fatturare**? | 470.000 (contrattuale − fatturato) |
| quanto resta da **pagare**? | 0 (fatturato − pagato) |

Confonderli è il modo in cui un ciclo aperto sembra chiuso. Per questo
l'acquisto con l'acconto pagato **non** è «pagato integralmente»: è
«documentazione in corso», e la checklist scrive *restano 470.000,00 € da
fatturare*.

Dirlo con i numeri evita anche l'errore opposto: che qualcuno «sistemi» un
dossier che sta andando come deve.

## La checklist si genera

Dipende dalla **natura** della spesa e dalla **modalità di fatturazione**:

| Passo | Quando si pretende |
|---|---|
| **avvio** (contratto, preventivo *accettato*, conferma d'ordine) | sempre, almeno uno |
| **fatture** | coerenti con la modalità; la somma si confronta con il contrattuale |
| **consegna** (DDT *o* fattura accompagnatoria) | solo per i **beni fisici** |
| **pagamento eseguito** | per ogni fattura |
| **estratto conto** con il movimento evidenziato | sempre |
| **liberatoria del fornitore** | consigliata, non blocca |
| **piano rate** | solo per il leasing |

Una checklist uguale per tutti insegnerebbe a marcare «non applicabile» senza
guardare — e a quel punto segnala solo il fastidio di chiuderla.

### Cinque stati per passo, e due vanno distinti

`mancante` · `caricato` · `da_verificare` · `verificato` ·
**`non_applicabile`**.

`non_applicabile` è una **risposta motivata** («la spesa è di natura software,
e non c'è nessuna consegna da provare»); `mancante` è una **cosa da fare**.
Fonderli trasformerebbe la checklist in un elenco di caselle da spuntare.

### Tre dettagli che cambiano l'esito

**Il preventivo da solo non apre la spesa.** È il documento che *può* essere
datato prima della domanda, e per questo non dimostra nessun impegno: l'impegno
è l'**accettazione**. Contarlo come avvio farebbe risultare avviata una spesa
che nessuno ha ancora ordinato. La checklist lo dice: *c'è il preventivo ma non
la sua accettazione*.

**La fattura accompagnatoria sostituisce il DDT**, non si aggiunge:
pretenderli entrambi farebbe risultare incompleto un acquisto in regola.

**Il leasing corregge la propria modalità.** Un acquisto di natura «leasing»
fatturato «unica» sarebbe una contraddizione che nessun controllo successivo
riprenderebbe: la checklist chiederebbe una fattura di saldo che non esisterà
mai, e il ciclo resterebbe aperto per sempre.

## Lo stato si calcola

`aperto` → `documentazione_in_corso` → `pagamenti_parziali` →
`pagato_integralmente` → `completo` → `rendicontato`

La verità sono i documenti e i pagamenti presenti. Uno stato scritto a mano
diverge dai fatti al primo documento caricato da qualcun altro, e poi nessuno
si fida più della colonna: si riapre ogni dossier per guardare, che è il lavoro
che quel campo doveva togliere.

Anche il **riepilogo ricalcola** invece di leggere la colonna: una fattura
inserita da un'altra parte del sistema non passa dal servizio, e un dossier che
si apre dicendo «aperto» mentre le fatture ci sono insegna a non guardare quella
riga.

### «Completo» pretende due cose insieme

Tutto fatturato e pagato per intero, **e** tutti i documenti obbligatori
presenti. Nessuna delle due basta:

- pagato al 90% con le carte a posto → si rendiconterebbe una cifra che non è
  stata spesa;
- pagato al 100% senza il DDT → non si dimostra.

**Senza importo contrattuale non si può dichiarare completo**: non si conosce
la misura dell'acquisto, quindi «tutto fatturato» non è verificabile.

### `rendicontato` non si ricalcola

Dipende da un atto esterno — il riepilogo è stato inviato all'ente — e
ricalcolarlo lo cancellerebbe al primo documento aggiunto dopo l'invio.

## Quanto è rendicontabile

`grant_programs.partial_payment_reporting`:

- **`none`** → zero finché la spesa non è pagata per intero;
- **`pro_quota`** → la quota pagata.

Il default è `none`, che è il verso prudente: rendicontare una quota che il
bando non ammette si scopre al controllo, con la revoca di quella voce.

**[CHIEDERE]** con quale valore partire per MiniPIA.

## I confini

**Un documento di un'altra azienda non si allega.** Senza il controllo il
dossier sembrerebbe completo, e il riepilogo per l'ente porterebbe una spesa
che non è di questa impresa.

**Lo stesso documento non si allega due volte con lo stesso ruolo.** Un doppio
clic farebbe comparire due fatture di saldo: la somma supererebbe il
contrattuale e il ciclo risulterebbe fuori tolleranza per un errore di
interfaccia.

## Il ruolo non è il tipo di documento

Il **tipo** dice *che cos'è* il file (una fattura); il **ruolo** dice *a che
serve qui* (è l'acconto, o il saldo). Lo stesso tipo cambia ruolo da un
acquisto all'altro, e il ciclo ragiona sui ruoli: «manca il saldo» non si può
dedurre da «ci sono due fatture».

Nove tipi nuovi nel catalogo per questa fase: accettazione del preventivo,
conferma d'ordine, DDT, fattura accompagnatoria, contabile del bonifico,
estratto conto, liberatoria del fornitore, contratto di leasing, piano rate.
Nessuno di questi ha una scadenza: sono prove di fatti avvenuti in una data, e
una «scadenza» su una contabile di bonifico non vorrebbe dire niente — il
bonifico è stato eseguito, e quello resta vero.

## Due difetti trovati dai test di questa fase

**`procurement_id` non era fra i campi assegnabili di `Expense`**: il
collegamento veniva scartato in silenzio e ogni acquisto risultava senza
fatture, quindi senza importi e senza stato. Lo stesso su
`partial_payment_reporting` del bando: l'aggiornamento si perdeva e la regola
restava sul default.

Sono difetti che non danno errore: danno **numeri**, e i numeri si leggono
senza sospetto.

---

## Cosa resta di questa fase

**L'interfaccia del dossier** (vista affiancata progetto ↔ contratto ↔ fatture
↔ pagamenti, §5.2) arriva con la fase 4, dove c'è l'abbinamento.

**La verifica dei documenti** (`da_verificare` → `verificato`) usa oggi lo stato
di verifica del documento in archivio. Una verifica per *ruolo* — lo stesso file
verificato come DDT ma non come prova di consegna — non è richiesta dal brief e
non si è inventata.

**La configurabilità della checklist per bando** (§2.2) non c'è: oggi la
checklist dipende da natura e modalità, che sono dati della spesa. Aggiungere
una configurazione per bando senza sapere *quale* bando chiede cosa avrebbe
prodotto una tabella vuota con l'aria di una funzione.

---

## Come si verifica

`tests/Feature/Grants/ProcurementTest.php` (25 test).

| Proprietà | Perché è lei a essere difesa |
|---|---|
| **l'acconto lascia il ciclo aperto** con i due numeri distinti | è il caso della riunione, e il motivo per cui questo livello esiste |
| «pagato integralmente» non si dice su un acconto | farebbe sembrare chiusa una spesa a cui mancano 470.000 |
| il DDT si pretende per un bene e **non** per un software, con il motivo | pretenderlo per tutto insegna a ignorare il passo |
| la fattura accompagnatoria sostituisce il DDT | pretenderli entrambi blocca un acquisto in regola |
| il preventivo da solo non apre la spesa | l'impegno è l'accettazione |
| la natura si eredita dalla sottocategoria | chiederla due volte è il modo di averla diversa nei due posti |
| il leasing corregge la propria modalità | altrimenti attende per sempre un saldo che non arriverà |
| «completo» pretende pagamento **e** documenti | nessuna delle due basta |
| senza contrattuale non si dichiara completo | «tutto fatturato» non sarebbe verificabile |
| la liberatoria non blocca | la sua obbligatorietà è un dato da bando |
| `rendicontato` non si ricalcola | si cancellerebbe al primo documento aggiunto dopo l'invio |
| togliere un documento **riporta indietro** lo stato | se seguisse solo in avanti, un documento tolto per errore lascerebbe «completo» un dossier che non lo è |
| il sovrafatturato viene segnalato | 12.000 su 10.000 contrattuali non è un dettaglio |
| `none` dà zero, `pro_quota` dà il pagato | la differenza è tutta sulle spese pagate a metà |
| un documento di un'altra azienda non si allega | il riepilogo porterebbe una spesa non sua |
| lo stesso documento non si allega due volte con lo stesso ruolo | un doppio clic sfonderebbe il contrattuale |
