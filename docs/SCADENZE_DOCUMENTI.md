# Da dove viene la scadenza di un documento

Validato il 26/11/2026. Registro delle risposte in
[VALIDAZIONE_SERENA.md](VALIDAZIONE_SERENA.md) § 5.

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

## Quello che resta da fare, e perché non è qui

**La durata del vincolo del bando.** La scadenza del titolo di disponibilità va
confrontata con il vincolo della misura — per MiniPIA, fine investimento più
tre anni. Il confronto richiede il dato sul bando, che oggi non c'è: per ora la
descrizione del tipo lo dice all'operatore.

**La dichiarazione de minimis non è più l'autocertificazione degli aiuti
ricevuti.** Dal 01/07/2020 quella verifica si fa sul Registro Nazionale Aiuti.
Resta la dichiarazione sul perimetro di impresa unica e sugli aiuti non ancora
in RNA. La **Visura de minimis RNA** è più affidabile, e andrebbe aggiunta
all'elenco dei tipi.

**I documenti che mancano all'elenco** (dichiarazione DNSH, relazione
tecnico-estimativa asseverata, computo metrico, perizia giurata per forniture
da collegate, libro soci e bilanci di associate e collegate, attestazioni per
le premialità…) sono elencati nel registro di validazione § 5 e non sono ancora
tipi: ognuno ha una validità da stabilire, e inventarla sarebbe peggio che non
averlo.

**Le carte d'identità cartacee** hanno perso validità il 03/08/2026 (Reg. UE
2025/1208) e il DL 108/2026 art. 11 le lascia utilizzabili, se non scadute,
fino al 31/01/2027 per i rapporti con la PA. Non è una regola implementabile
come scadenza del tipo: è una data limite su un formato, e va come avviso
all'operatore quando quella finestra si avvicina. Da fare.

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
