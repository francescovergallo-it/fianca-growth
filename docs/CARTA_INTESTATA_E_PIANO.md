# Carta intestata, piano investimenti: dentro da Excel, fuori in PDF

## La carta intestata è un servizio, non un pezzo di HTML

`LetterheadService` è l'unico posto che sa com'è fatta l'intestazione. La
usano l'export del piano investimenti, e la useranno il mandato professionale
(P4) e il report di profilazione (P3): tre documenti che vanno al cliente con
la stessa intestazione. Scritta tre volte, diventa diversa tre volte — e la
differenza si nota quando il cliente li mette uno accanto all'altro.

### Segue lo studio, non la piattaforma

Legge `config('owner_company.*')`, che dalla configurazione per studio contiene
i dati dello studio **corrente**. Un documento generato per lo studio B porta
l'intestazione dello studio B senza che il codice che lo genera ne sappia
niente.

**Il sottotitolo era scritto nel codice.** «Direzione Aziendale | Marketing |
Comunicazione | Sviluppo Etico e Umano» stava dentro il partial Blade: su una
piattaforma con più studi, i documenti di chiunque avrebbero portato le
diciture di P.A.N., e nessuno se ne sarebbe accorto prima di vederne uno
stampato. Ora arriva da `owner_company.subtitle`, che è un'impostazione di
studio.

### Il logo

Convenzione, non configurazione: `storage/app/branding/<studio>.png` (o `.jpg`,
`.svg`). Un campo con il percorso sarebbe una cosa in più da sbagliare, e il
giorno in cui il file si sposta resterebbe a puntare nel vuoto.

Chi amministra lo carica da **Configurazioni → Logo sui documenti** (PNG o JPG,
fino a 2 MB). Dal server resta il comando, che accetta anche un SVG:

```bash
php artisan fianca:studio-logo percorso/al/logo.png
php artisan fianca:studio-logo percorso/al/logo.png --tenant=studio-rossi
php artisan fianca:studio-logo --show
```

Caricando un PNG dopo un SVG, il vecchio viene rimosso: altrimenti
resterebbero entrambi e vincerebbe quello che viene prima nell'ordine di
ricerca — cioè il vecchio, con il nuovo lì accanto che non compare mai.

Il logo viene incorporato come **data URI**, non come percorso: dompdf scarica
le immagini remote solo se glielo si permette, e un documento che dipende da
una richiesta di rete esce senza logo quando la rete è lenta, in silenzio.

---

## Il piano investimenti in PDF

`GET /pratiche/{pratica}/piano/{versione}/pdf`

Raggruppato **per capitolo**, con il totale di ogni capitolo. È il modo in cui
il piano viene letto da chi istruisce la domanda: i tetti e le quote minime dei
bandi sono per capitolo, non per singola voce. Un elenco piatto costringerebbe
a sommare a mano proprio i numeri su cui si decide l'ammissibilità.

In lettura (`role:staff`) e non in scrittura: produrre un documento non cambia
niente, e il visualizzatore deve poterlo mandare al cliente senza chiedere.

Due dettagli che valgono la riga di codice che costano:

- **una voce il cui capitolo non si risolve finisce in «Senza capitolo»**
  invece di sparire. Se sparisse, il totale del documento non tornerebbe con la
  somma delle righe — e sarebbe il documento a essere sbagliato;
- **l'avviso «bozza» compare solo sulle bozze.** Un disclaimer fisso in fondo a
  ogni documento insegna a non leggerlo.

Il PDF è stato verificato aprendolo e rileggendone il testo: intestazione,
capitoli, totali e contributo richiesto, con la somma dei capitoli che torna
con il totale.

---

## L'import da Excel

`POST /pratiche/{pratica}/piano/importa`

I piani nascono quasi sempre in Excel: il cliente lo manda, il consulente lo
rimaneggia, e poi qualcuno lo ricopia a mano nella piattaforma. Ricopiare
trenta righe di importi è il punto del processo dove entrano gli errori che
nessuno rilegge.

### Tre regole, tutte della stessa famiglia

**Il capitolo non si indovina.** Una riga il cui capitolo non corrisponde a
nessuno di quelli del bando non viene importata e compare nell'elenco di ciò
che è stato lasciato fuori. «PRODUZIONE» somiglia a «PROD» e ad «Attivi
produttivi»: assegnarla al più simile metterebbe una spesa nel capitolo
sbagliato, e una spesa nel capitolo sbagliato non si scopre fino alla
rendicontazione — quando cambiarla non si può più.

**Un importo che non è un numero non diventa zero.** La riga si scarta e si
dichiara: uno zero silenzioso toglie soldi dal piano senza che nessuno veda
sparire niente.

**L'import crea una bozza.** Diventa il piano vigente solo quando una persona
la conferma: un foglio sbagliato non deve poter sostituire il piano su cui si
sta lavorando.

### Prima l'anteprima, poi tutto o niente

Scelto il foglio si vedono le colonne riconosciute, che si possono abbinare a
mano, e ogni riga con il suo esito. Finché una riga ha un errore non si salva
niente: si corregge il foglio, oppure si esclude quella riga con la spunta. Un
piano importato a metà non torna, e nessuno ricorda quali righe mancano.

### Cosa legge

| Colonna | Varianti riconosciute |
|---|---|
| Capitolo | capitolo, categoria, capitolo di spesa, voce di spesa, codice capitolo |
| Descrizione | descrizione, voce, bene, oggetto |
| Importo | importo, importo previsto, spesa, imponibile, costo |
| Fornitore | fornitore, ragione sociale fornitore |
| Preventivo | preventivo, rif. preventivo, numero preventivo |
| Data prevista | data prevista, data fattura prevista, data |
| Note | note, annotazioni |

Più varianti per campo perché i fogli arrivano da persone diverse: pretendere
un'intestazione esatta farebbe fallire l'import sul 90% dei file veri. Le tre
essenziali sono **Capitolo, Descrizione, Importo**: senza quelle, la riga non
viene nemmeno riconosciuta come intestazione e il file viene rifiutato con un
messaggio che lo dice.

**Gli importi italiani.** «1.234,56» vale 1234,56 e non 1,23. Il separatore
decimale si decide da quale fra virgola e punto compare **per ultimo**: è
l'unico criterio che funziona sia sui fogli italiani sia su quelli esportati da
gestionali che scrivono all'inglese.

**Il fornitore resta nelle note** e non crea un'anagrafica: da una stringa di
un foglio nascerebbero duplicati con il nome scritto in quattro modi, e
l'anagrafica fornitori serve proprio a non averli. Si collega a mano dopo.

### Il modello da far compilare

`GET /pratiche/{pratica}/piano/modello` scarica un xlsx con le intestazioni
giuste e, in una seconda scheda, **i capitoli ammessi dal bando** con il codice
da ricopiare.

Esiste perché l'alternativa è spiegare le colonne per telefono ogni volta, e un
foglio con le colonne sbagliate fa fallire l'import senza che chi l'ha scritto
capisca cosa manca.

---

## Come si verifica

`tests/Feature/Grants/InvestmentPlanDocumentTest.php`

| Test | Cosa presidia |
|---|---|
| PDF valido | magic bytes, `%%EOF`, almeno una pagina, dimensione plausibile: un PDF troncato risponde 200 identico a uno buono |
| raggruppa e quadra | la somma dei capitoli torna con il totale del documento |
| voce senza capitolo | non sparisce dal documento |
| intestazione dello studio | nome, P.IVA e **sottotitolo** dalla configurazione, e nessuna traccia delle diciture scritte nel codice |
| modello Excel | riaperto dopo la scrittura: un writer che fallisce a metà lascia un file che esiste e non si apre |
| import | bozza, non vigente; «1.234,56» → 1234.56; fornitore nelle note e nessun duplicato in anagrafica |
| righe sbagliate | nominate una per una; non si salva niente finché ci sono |
| capitolo sconosciuto | non viene indovinato |
| foglio senza intestazioni | rifiutato con un messaggio che dice cosa serve |
| visualizzatore | non importa |
