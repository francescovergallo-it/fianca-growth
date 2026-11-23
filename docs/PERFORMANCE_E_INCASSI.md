# Performance commerciali, obiettivi e riconciliazione bancaria

Chi ha venduto cosa, a chi conta il fatturato, dove siamo rispetto agli
obiettivi, e come l'estratto conto settimanale diventa «incassato».

Si innesta su quello che esiste: le voci da fatturare (`billable_items`) e gli
incassi (`billable_payments`) sono quelli della fase 13, e **l'incasso continua
a passare da `CollectionService`** — questa fase non apre una seconda strada
per far entrare il denaro.

---

## 1. Chi ha venduto, e a chi conta

**Due colonne, non una**: `sold_by` è chi ha portato l'affare, `credited_to` è
la persona al cui obiettivo quel fatturato va in conto. Spesso coincidono — e
quando `credited_to` non è indicato segue `sold_by` — ma restano distinte,
perché chi porta il cliente può essere diverso da chi fattura. Con un campo
solo una delle due domande resta senza risposta.

Stanno su **tre livelli**: `clients`, `mandates`, `billable_items`.

### L'eredità avviene alla creazione

`AttributionService::resolveFor()` si chiama quando una voce nasce
(`BillingLedger`), e l'attribuzione resta scritta su quella riga.

Non si risolve in lettura, e il motivo è il numero di un anno chiuso: se la
catena si risolvesse ogni volta, il giorno in cui un cliente passa a un altro
collega **il fatturato dell'anno scorso cambierebbe**. Le performance di un
anno concluso non si muovono.

Conseguenza pratica: impostare chi ha venduto sulla scheda di un cliente vale
per quello che nascerà dopo. Per le voci già emesse c'è la correzione una per
una.

### Chi decide

L'attribuzione la cambia **chi vede l'intero portafoglio** (supervisore,
amministratore). È la stessa ragione per cui gli incassi li conferma il
supervisore: l'attribuzione decide di chi è il fatturato, e lasciarla a chi ne
beneficia è la situazione del pagamento confermato da chi ha fatto il lavoro.

Non si attribuisce a un **utente cliente** né a un **visualizzatore**: il primo
non è dello studio, il secondo non vende e non ha obiettivi. Offrirli
nell'elenco produrrebbe attribuzioni che non si possono interpretare.

### Il fatturato senza padrone

Le voci senza `credited_to` non spariscono: hanno una riga loro nella pagina
performance. È la differenza fra la somma delle performance e il conto
economico — taciuta, fa sembrare che manchino dei soldi.

---

## 2. Obiettivi: annuali, con tappe trimestrali

`sales_targets`: una riga per persona, anno e misura. `user_id` nullo è
l'obiettivo **dello studio**, che non è la somma di quelli delle persone —
quella somma di solito è più bassa, di proposito.

### Su cosa si misura

| Misura | Cosa conta | Premia |
|---|---|---|
| `accrued` | le voci nate nell'anno, attribuite a quella persona | chi vende |
| `collected` | il denaro ricevuto nell'anno sulle sue voci | chi fa rientrare i soldi |

La pagina mostra **sempre entrambi** i numeri; l'obiettivo si confronta con
quello dichiarato nella sua `measure`. Scegliere un bersaglio unico per tutti
avrebbe deciso una cosa commerciale dentro una migrazione.

Le due date che contano sono diverse di proposito: il maturato si conta su
quando la voce è **nata** (una success fee maturata a dicembre con scadenza a
gennaio è fatturato dell'anno in cui è stata guadagnata), l'incassato su
`received_at`, che è l'unica data che la banca conferma.

### «Dove dovrei essere oggi»

È la domanda per cui le tappe esistono. Le tappe sono **cumulate** nella
lettura: con i valori per trimestre chi legge deve sommare a mente, e a metà
maggio sbaglia.

**Senza tappe la pagina non dice dove dovresti essere.** Non inventa una
proporzione sul tempo passato: «siamo a maggio quindi dovresti essere al 42%»
è un numero preciso che non significa niente su un anno in cui i bandi aprono
a settembre — e detto così verrebbe creduto.

Le tappe **non devono** sommare al totale: un anno stagionale ha trimestri
diversissimi. Quando non sommano si dichiara la differenza, perché chi legge
«obiettivo 100.000» e tappe che arrivano a 80.000 deve sapere che non è un
errore di battitura.

---

## 3. L'estratto conto: tre passaggi che restano tre

> Ogni venerdì si carica il PDF. La piattaforma propone, il supervisore
> conferma.

| Passaggio | Chi lo fa | Dove |
|---|---|---|
| **trascrizione** delle righe | il modello AI | `GeminiStatementExtractor` |
| **abbinamento** con le voci da incassare | PHP | `ReconciliationMatcher` |
| **conferma** dell'incasso | il supervisore | `StatementReconciliationService` → `CollectionService` |

### Perché l'abbinamento non lo fa l'AI

Tre ragioni, in ordine:

1. **è riproducibile**: lo stesso estratto dà sempre lo stesso suggerimento, e
   quando sbaglia si capisce perché guardando il punteggio invece di riprovare;
2. **non può inventare**: a un modello a cui si chiede «a quale fattura
   corrisponde questo bonifico» risponde sempre qualcosa, anche quando la
   risposta non c'è, e la risposta sembra buona;
3. **si prova senza il modello**: le regole di somiglianza hanno dei test, e
   questo è il punto in cui un errore costa più caro — un incasso attribuito
   alla fattura di un altro cliente si scopre quando quel cliente riceve un
   sollecito in meno, cioè mai.

Al modello si chiede soltanto di trascrivere, e gli si dice esplicitamente di
**non interpretare**: non dedurre a quale fattura si riferisce un bonifico, non
correggere nomi, non completare abbreviazioni — un nome «sistemato» fa fallire
l'abbinamento.

### Come abbina

Gli importi in banca sono **con IVA**; le voci della piattaforma sono il
compenso, cioè il netto. Il lordo si ricostruisce con `fianca.invoicing.vat_rate`.

| Controllo | Peso |
|---|---|
| importo uguale al **lordo intero** della voce, o al **lordo del residuo** | obbligatorio |
| la descrizione contiene o somiglia alla ragione sociale | fino a 55 punti |
| la data cade nella finestra attesa | 10 punti |

**Senza l'importo non si abbina**, nemmeno con il nome giusto: un bonifico
dello stesso cliente per un importo diverso è un'altra cosa — un acconto non
previsto, un rimborso, una fattura che non è nostra — e attribuirlo alla voce
aperta falserebbe l'incassato.

Il **lordo del residuo** serve agli acconti e ai saldi, che sono la norma: un
saldo da 610 su una voce da 1.000 + IVA non somiglia a niente se si guarda solo
il totale.

Le **forme societarie** si buttano prima di confrontare: SRL, S.R.L., SpA non
distinguono due aziende, e la banca le scrive in dieci modi.

La **data** è un indizio e non un requisito: si paga anche in ritardo di mesi,
e scartare per la data farebbe perdere proprio gli incassi vecchi, che sono
quelli che interessano. Però un bonifico arrivato *prima* che la voce esistesse
non può essere suo, e quello conta.

### Quando due voci combaciano allo stesso modo

**Non si scegle.** Il punteggio scende a 55 e si dicono entrambe. Scegliere la
prima darebbe un suggerimento sicuro su una base che non lo è, e due clienti
con lo stesso compenso sono la norma, non l'eccezione.

### La conferma

Il supervisore conferma, e **solo allora** nasce l'incasso. La conferma chiama
`CollectionService::confirm()`, che è l'unico posto in cui il denaro entra:
scrivere un `BillablePayment` da qui avrebbe prodotto due modi di incassare con
due controlli diversi — il residuo non superabile, lo stato della voce, chi può
farlo.

Si registra il **netto**: registrando il lordo la voce risulterebbe incassata
per più del suo valore, e il controllo del residuo la rifiuterebbe parlando di
un errore di digitazione che non c'è.

Si può confermare su una voce **diversa** da quella suggerita: correggere un
suggerimento sbagliato deve costare meno che inserire l'incasso a mano da
un'altra pagina, altrimenti si fa a mano e la riga resta lì a sembrare da fare.

### Il doppio incasso: due difese

1. **lo stesso file non si carica due volte** — indice unico sull'hash. Un
   secondo caricamento riporta all'estratto già presente;
2. **la stessa riga non si conferma due volte**.

### Le righe che non c'entrano

Commissioni, giroconti, stipendi: si mettono **da parte**. Senza un modo di
metterle via la pagina resta piena di cose da guardare, che è il modo più
sicuro di non guardarla più.

Le **uscite** si trascrivono e non si abbinano: una trascrizione che salta
delle righe sembra completa ed è sbagliata, e chi confronta con il PDF non si
fida più.

### I suggerimenti invecchiano

«Ricontrolla gli abbinamenti» ricalcola le righe aperte. Serve perché una voce
emessa dopo il caricamento rende abbinabile una riga rimasta senza
corrispondenza: senza rifare il giro, resterebbe «senza abbinamento» per
sempre.

---

## 4. Privacy: i nomi dei clienti escono

Va detto, non nascosto.

L'estratto conto è un documento **nostro**: il consenso AI delle aziende non
c'entra e non si applica — non esiste un cliente di cui questo documento sia.
Ma dentro ci sono le **ragioni sociali di chi ha pagato**, e sono esattamente
il dato con cui si abbina. Mandando il PDF al provider, quei nomi escono dal
perimetro, e **non c'è modo di mascherarli e abbinare allo stesso tempo**.

Per questo la lettura è spegnibile:

    FIANCA_STATEMENT_AI_ENABLED=false

Spenta, il PDF si conserva e i movimenti si inseriscono a mano: **abbinamento,
suggerimento e conferma funzionano identici**, perché non li fa l'AI.

---

## Configurazione

| Chiave | Default | Cosa fa |
|---|---|---|
| `FIANCA_VAT_RATE` | `22` | **[DA VALIDARE]** ricostruisce il lordo. Sbagliata, nessun bonifico combacia e la pagina sembra rotta |
| `FIANCA_MATCH_TOLERANCE` | `0.02` | centesimi di scarto ammessi sull'importo |
| `FIANCA_MATCH_WINDOW_DAYS` | `180` | finestra intorno alla scadenza entro cui la data conta come indizio |
| `FIANCA_STATEMENT_AI_ENABLED` | `true` | lettura automatica del PDF |

Un regime diverso — split payment, esenzione — cambia l'aliquota e va detto.

---

## Pagine

| Pagina | Rotta | Chi |
|---|---|---|
| Performance e conto economico | `sales.performance` | supervisore e oltre |
| Estratti conto | `statements.index` | supervisore e oltre |
| Un estratto conto | `statements.show` | supervisore e oltre |

La pagina performance **non è per gli operatori**, e non per prudenza: è una
pagina che confronta le persone fra loro, e aperta a tutti cambia il
significato dello strumento — da «dove siamo rispetto agli obiettivi» a «chi
vende meno di chi».

Il conto economico sta **accanto** alle performance perché le due cose si
leggono insieme: un fatturato in crescita con gli incassi fermi è un problema
che non si vede guardando un numero alla volta.

---

## Migrazioni

| File | Cosa aggiunge |
|---|---|
| `2026_11_23_090000_add_sales_attribution` | `sold_by` e `credited_to` su `clients`, `mandates`, `billable_items` |
| `2026_11_23_100000_create_sales_targets_table` | `sales_targets` |
| `2026_11_23_110000_create_bank_statements_tables` | `bank_statements`, `bank_statement_lines` |

### Una cosa trovata provando il giro su MariaDB

Il `down()` della prima migrazione lasciava cadere l'indice su `credited_to`
**prima** della chiave esterna, e MariaDB risponde *«1553 Cannot drop index:
needed in a foreign key constraint»*. Su SQLite passava senza lamentarsi.

Corretto togliendo del tutto il `dropIndex`: l'indice cade da sé con la
colonna. Senza il giro su MariaDB, al rilascio ci sarebbe stata una migrazione
non annullabile.

---

## Test

| File | Cosa copre |
|---|---|
| `tests/Feature/Sales/SalesAttributionTest.php` | 18 test: eredità cliente → mandato → voce, i due campi distinti, l'anno chiuso che non si muove, chi decide, obiettivi e tappe, il fatturato senza padrone |
| `tests/Feature/Sales/StatementReconciliationTest.php` | 18 test: lordo e IVA, saldo sul residuo, forme societarie, pari merito, uscite, il suggerimento che non incassa, netto registrato, doppio incasso, suggerimenti che invecchiano |
| `tests/Feature/Sales/SalesPagesTest.php` | 12 test: permessi, le due pagine, obiettivi dall'interfaccia, doppio caricamento, solo PDF |

Tutti e 48 verdi anche su MariaDB.

---

## Cosa resta

- **[CHIEDERE] l'aliquota IVA sui compensi.** È il numero su cui si regge
  l'abbinamento, e oggi c'è 22 per default. Un regime diverso lo cambia.
- **Estratti conto in formato dati** (CSV, MT940, CBI): l'abbinamento è già
  separato dalla trascrizione, quindi una sorgente strutturata si innesta dove
  oggi c'è l'AI, senza toccare il resto — e senza far uscire nessun nome.
- **Provvigioni**: l'attribuzione c'è, il calcolo di quanto spetta a chi ha
  venduto no. Serve una regola, e non si inventa.
