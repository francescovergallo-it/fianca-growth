# Da dove viene la scadenza di un documento

Validato il 26/11/2026. Registro delle risposte in
[VALIDAZIONE_NORMATIVA.md](VALIDAZIONE_NORMATIVA.md) § 5.

## Il difetto che c'era

Un tipo di documento aveva **un solo modo di scadere**: `N` giorni dalla data
del documento. Per la visura e il DURC funziona.

Quattro documenti non ci stavano dentro, e tutti e quattro avevano
`default_validity_days = null` — che il sistema leggeva come «non scade mai».
Il documento risultava valido, il requisito soddisfatto, la pratica partiva con
una carta scaduta. **Nessun errore a video**, e il problema emergeva in
istruttoria.

| Documento | Prima | Da dove viene la scadenza |
|---|---|---|
| Titolo di disponibilità della sede | non scadeva | **fine del contratto** (locazione, comodato…). Nessuna scadenza solo per la proprietà |
| Documento d'identità del legale rappresentante | non scadeva | **la data stampata sopra** |
| Dichiarazione di dimensione d'impresa | non scadeva | vale per la **singola domanda** |
| Dichiarazione de minimis | non scadeva | vale per la **singola domanda** |

## I quattro modi, ora

`document_types.expiry_source` dice quale:

- **`fixed_days`** — `N` giorni dalla data del documento. Visura (180,
  prudenziale), DURC (120, di legge);
- **`on_document`** — la data è scritta sul documento e **va trascritta**.
  Nessuna formula la conosce: una carta d'identità emessa nel 2020 può scadere
  nel 2030. Il caricamento la **chiede**, e senza quella il file non entra in
  archivio;
- **`per_application`** — vale per una domanda sola. Non scade nel tempo e
  **non si riusa**;
- **`none`** — non scade. Statuto, atto costitutivo.

Una riga nata prima della colonna resta leggibile: con i giorni valorizzati
vale `fixed_days`, senza vale `none`. È il comportamento di prima, non un
default che cambia di nascosto il senso del dato.

## Le dichiarazioni per domanda: due porte, due controlli

La dichiarazione di dimensione d'impresa e quella de minimis sono documenti
aziendali a tutti gli effetti — stesso cliente, stesso contenuto — e per questo
finivano **riusate dall'archivio e marcate «verificato»**. Ma si riferiscono a
**una** domanda: riusare quella dell'anno scorso non è allegare un documento
vecchio, è allegare una dichiarazione che **dice il falso**. E nessuno se ne
accorge, perché il requisito risulta soddisfatto e quindi nessuno la rifà.

Il rifiuto sta in **due** punti, perché le porte sono due:

1. `GrantDocumentRequirement::isReusableFromArchive()` — il collegamento
   automatico alla creazione della pratica;
2. `GrantApplicationService::linkFromArchive()` — il collegamento **manuale**,
   che un operatore può chiedere in qualunque momento.

Il riuso normale resta: la correzione riguarda le dichiarazioni per domanda,
non l'archivio aziendale.

## La via d'uscita dichiarata

Per i tipi `on_document` la data è **obbligatoria**, ma esistono casi veri senza
scadenza: la sede in **proprietà** non ha una fine del contratto, e un comodato
può essere a tempo indeterminato.

Per quelli c'è una casella: «questo documento non ha scadenza». **Dichiarata e
non predefinita**, perché la svista deve fermarsi al campo vuoto. Senza quella
casella l'operatore era bloccato — o, peggio, inventava una data per far
passare il modulo, che è il modo più rapido per avere in archivio una scadenza
falsa.

---

## Due controlli che nessuna verifica di scadenza poteva fare

Hanno in comune il difetto: il documento, **alla data della verifica, è in
regola**. Il problema sta altrove, e per questo passava in silenzio.

### La sede deve coprire il vincolo del bando

Il titolo di disponibilità è valido alla domanda e **insufficiente per la
misura**, perché la locazione scade prima della fine del vincolo. Il buco si
scopre al controllo dopo l'erogazione, su un'azienda che non ha più titolo sulla
sede finanziata — e cambiare contratto allora non sana il passato.

Il confronto ha bisogno di tre dati: scadenza del titolo, **fine
dell'investimento**, **durata del vincolo** (`grant_programs.retention_months`,
36 mesi per MiniPIA dall'art. 16 dell'Avviso). Se ne manca uno il confronto
**non si fa**, e non per dimenticanza: un avviso calcolato su una durata
inventata sarebbe peggio del controllo che non c'era, perché sembrerebbe
verificato.

L'avviso è un **avviso e non un blocco**: il titolo c'è, la domanda si presenta,
e quello che manca si risolve con una proroga. Bloccare fermerebbe un lavoro che
si può fare.

### Le carte d'identità cartacee

Dal 03/08/2026 hanno perso validità (Reg. UE 2025/1208) e il DL 108/2026 art. 11
le lascia utilizzabili, se non scadute, **fino al 31/01/2027** per i rapporti
con la PA. Non è una scadenza del documento — la carta può essere valida per
anni — è una data oltre la quale quel **formato** non vale. Una domanda
presentata dopo è una domanda da rifare.

Il formato non si deduce dal numero né dalla scadenza, quindi è una voce a sé
fra i tipi di documento della persona, e l'avviso parte **90 giorni prima**: il
tempo di ottenere una CIE in Comune. La data sta in configurazione
(`finanza.documents.paper_identity_card_deadline`) perché su queste finestre le
proroghe sono frequenti, e svuotandola l'avviso tace — un avviso che continua a
comparire dopo una proroga insegna a ignorare gli avvisi.

Serena segnala come **non verificata su fonte ufficiale** la notizia della CIE
senza scadenza per gli over 70. Resta inoltre che un documento scaduto può
essere esibito se l'interessato dichiara in calce che i dati non sono variati
(DPR 445/2000 art. 45 c. 3): è una possibilità, non un automatismo, e il sistema
non la assume.

---

## I quindici tipi aggiunti

Dal registro di validazione § 5: Visura de minimis RNA, dichiarazione
sostitutiva sui requisiti, dichiarazione DNSH, matrice ambientale, check list e
relazione sulla verifica climatica, relazione tecnico-estimativa asseverata,
computo metrico, perizia giurata per forniture da collegate, CV del consulente,
delibera del finanziamento bancario, libro soci, bilancio di associata o
collegata, rating di legalità, certificazione per la parità di genere, qualifica
di società benefit.

Due scelte dentro questo elenco:

**Dove la validità non è nota NON si inventa un numero di giorni**: resta
`none`, con il motivo nella descrizione. Un «180 giorni» messo a caso diventa un
avviso di scadenza che non esiste, e dopo il terzo avviso falso nessuno guarda
più gli avvisi. Vale per la Visura de minimis RNA: quanto debba essere recente è
una scelta dello studio, ancora da fare.

**Il bilancio di un'associata o collegata è un tipo a sé** e non «bilancio»: i
dati di gruppo si aggregano per esercizio, e il bilancio di un'altra società
archiviato come bilancio del cliente falserebbe il calcolo dimensionale invece
di alimentarlo.

## Quello che resta da fare

**La soglia DNSH** (250.000 € di investimenti produttivi, oltre i quali servono
matrice ambientale e verifica climatica) è scritta nella **descrizione** del
tipo e non applicata: è una regola dell'Avviso, quindi un dato da bando, e oggi
non c'è un campo dove metterla.

**La perizia giurata per forniture da collegate** si potrebbe pretendere da
sola, ora che le collegate sono classificate: il riconoscimento c'è, l'obbligo
automatico no.

**L'elenco dei tipi è dichiarato non esaustivo** dal registro: la modulistica
completa non è stata letta.

---

## Come si verifica

`tests/Feature/Documents/DocumentValidityTest.php` (10 test):

| Proprietà | Perché è lei a essere difesa |
|---|---|
| la scadenza sul documento si trascrive e vale | senza, il documento d'identità è eterno |
| ed è **obbligatoria** al caricamento | è il controllo che trasforma una svista in una domanda |
| il tipo `on_document` **non** calcola, anche con i giorni valorizzati | sommare 180 giorni alla firma di una locazione darebbe una scadenza inventata |
| i giorni continuano a funzionare | la correzione non doveva toccare visura e DURC |
| «non scade» resta distinto da «non si sa» | confonderli rende eterno un documento o perennemente in scadenza uno statuto |
| una riga senza fonte dichiarata si comporta come prima | nessun cambio di semantica di nascosto |
| la dichiarazione per domanda non si riusa, **da nessuna delle due porte** | il requisito risultava soddisfatto da una dichiarazione falsa |
| il documento aziendale normale si riusa ancora | la correzione non doveva spegnere l'archivio |

`tests/Feature/Grants/RetentionAndPaperIdAlertTest.php` (14 test):

| Proprietà | Perché è lei a essere difesa |
|---|---|
| la sede che scade prima del vincolo viene segnalata | è valida oggi e insufficiente per la misura |
| ed è un avviso, non un blocco | si risolve con una proroga: bloccare fermerebbe un lavoro che si può fare |
| la sede in proprietà copre qualunque vincolo | la via d'uscita dichiarata non deve diventare un falso allarme |
| senza vincolo, senza fine investimento o senza titolo il confronto **non si fa** | un avviso su una durata inventata sembrerebbe verificato |
| la carta cartacea si segnala 90 giorni prima, e dopo la data il messaggio cambia | prima c'è tempo per la CIE, dopo la domanda è da rifare |
| al cliente si scrive | in Comune ci va lui |
| la CIE non genera avvisi | un avviso su tutti i documenti d'identità si impara a ignorare |
| svuotando o spostando la data in configurazione l'avviso segue | le proroghe su queste finestre sono frequenti |
