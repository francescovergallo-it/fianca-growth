# Il censimento delle spese

> Prima fase del brief sulla rendicontazione (26/11/2026, §1). È il
> prerequisito di tutto il resto: senza un linguaggio comune per dire *che cosa*
> è stato comprato, ogni classificazione ricomincia da zero su ogni pratica.

## Due domande, e solo la seconda è una regola

| Domanda | Dove sta la risposta | Che tipo di dato è |
|---|---|---|
| «Che cosa è questo bene?» | **tassonomia** — categoria → sottocategoria → bene tipo | catalogo: stessa risposta su ogni bando |
| «È ammissibile?» | **mappatura** bando ↔ tassonomia, con nota e articolo | regola normativa: cambia da avviso ad avviso |

Tenerle separate è il punto di questa fase. Mescolate, la prima risposta
eredita l'autorevolezza della seconda: una voce «classificata» sembra anche
verificata ammissibile, e **nessuno rilegge l'Avviso**.

## I tre livelli

**Categoria** (Macchinari e attrezzature, Opere murarie, Arredi, Hardware,
Software, Consulenze, Comunicazione, Leasing…) → **sottocategoria**
(Scaffalature, Vetrate divisorie, Tettoie, Computer, Periferiche di stampa…) →
**bene o servizio tipo**, opzionale.

Il terzo livello serve alla **classificazione assistita**, non alla
rendicontazione: una pratica vive benissimo con i primi due. Qui stanno i
sinonimi e le parole chiave con cui una riga di fattura — «scaffalatura
metallica 5 ripiani» — si riconosce.

Il riconoscimento per parole chiave esiste accanto all'AI perché è **ripetibile
e spiegabile**: a una classificazione sbagliata si può rispondere «ha trovato
la parola *scaffalatura*», e si corregge togliendo una parola. Dove basta,
costa zero e non manda niente a un provider esterno.

Il confronto è su **parola intera**: «arredo» dentro «riarredo» non è una
corrispondenza. Una corrispondenza falsa costa più di una mancata — la prima
passa inosservata, la seconda finisce nella coda da abbinare.

## I tre dati che fanno lavorare il resto

### La natura

`bene_fisico` | `servizio` | `software` | `opera` | `leasing`. Decide **quali
documenti chiede il ciclo documentale**: il DDT si pretende per un bene fisico
e non per un software.

Pretendere gli stessi documenti per tutto insegnerebbe a marcare «non
applicabile» senza guardare, che è il modo in cui una checklist smette di
servire: a quel punto segnala solo il fastidio di chiuderla.

### I titoli tecnici possibili

Una tettoia **può** richiedere una SCIA. È un elenco di *possibilità* che
genera un **suggerimento da confermare**, non un requisito: le stesse vetrate
divisorie possono stare in edilizia libera, e un requisito aperto da sé
aprirebbe pratiche edilizie su interventi che non le richiedono.

### La tolleranza predefinita

**Vuota significa qualcosa**: nessuno ha deciso una soglia, quindi ogni
scostamento è rilevante. È il verso prudente, e il seeder non la riempie di
proposito.

«Entro 100 euro è irrilevante» è l'esempio citato nella riunione, non una
norma. Scriverlo nel seeder lo trasformerebbe in una soglia attiva su tutte le
pratiche senza che nessuno l'abbia decisa, e gli scostamenti sotto soglia
passerebbero in silenzio.

Si può dichiarare in euro, in percentuale, o entrambe: basta che **una** delle
due sia rispettata.

## L'ammissibilità: dove vive e perché lì

Nella **mappatura**, non sulla sottocategoria. Un flag «ammissibile» sulla
sottocategoria avrebbe significato «ammissibile sempre», che è falso e,
soprattutto, invisibile: nessuno va a rileggere un campo che sembra già deciso.

**La riga specifica vince su quella generica.** Senza sottocategoria la riga
vale per tutta la categoria; con sottocategoria vale per quella sola e vince.
Serve per il caso «la categoria sì, ma questa voce no», che è il caso che fa
cadere le domande.

### I tre esiti, e il terzo è il più importante

| Esito | Significato |
|---|---|
| `eligible` | c'è una riga che lo dice, con capitolo e fonte |
| `not_eligible` | c'è una riga che lo nega, con la nota |
| **`unknown`** | **nessuno l'ha ancora deciso** |

`unknown` non è un «sì» e non è un «no»: è la risposta che manda a leggere
l'Avviso, e l'unica onesta su un censimento in corso. Restituire «ammissibile»
per assenza di divieto farebbe entrare spese che il bando non copre, **con la
faccia di un dato verificato**.

## Il foglio: come si compila

```bash
php artisan fianca:taxonomy-sheet export --file=censimento.xlsx
php artisan fianca:taxonomy-sheet check  --file=censimento.xlsx   # prova a vuoto
php artisan fianca:taxonomy-sheet import --file=censimento.xlsx
```

Oppure dalla pagina **Censimento delle spese**: scarica, compila, ricarica.

Quattro fogli: **Istruzioni**, **Tassonomia**, **Ammissibilità**, **Valori
ammessi** (le nature con il loro significato).

### Le tre regole dell'andata e ritorno

1. **il codice è la chiave.** Reimportare lo stesso foglio aggiorna, non
   duplica. Il codice si può lasciare vuoto: lo genera il sistema dal nome,
   normalizzato — «Macchinari e attrezzature», «macchinari-attrezzature» e
   «Macchinari  e  Attrezzature» finiscono sulla stessa riga, altrimenti il
   primo import creerebbe tre categorie identiche;
2. **si legge per intestazione, non per posizione.** Si possono spostare le
   colonne e aggiungerne di proprie. Leggere «la terza colonna» perché è la
   terza produce dati sbagliati che sembrano giusti;
3. **l'import dice che cosa ha fatto, riga per riga.** Create, aggiornate,
   scartate, e il motivo di ognuna scartata. Un import che risponde «fatto»
   nasconde le righe con un problema — che sono le sole che contano.

### La prova a vuoto

`check` (o la casella «prova a vuoto» in pagina) conta che cosa entrerebbe
senza scrivere niente. Su un censimento di centinaia di righe compilato a
mano, scoprire i problemi **dopo** averli scritti significa correggerli nel
database invece che nel foglio — e il foglio resta la fonte.

### Una riga di ammissibilità non compilata viene scartata

Non diventa un «sì». È la riga che qualcuno non ha compilato: trattarla come
ammissibile farebbe entrare nel sistema un'ammissibilità che nessuno ha
dichiarato. L'import lo dice: *«Ammissibile» non compilata → la riga non entra.
Vuoto non vuol dire ammissibile.*

### Un import non è una validazione

Tutto quello che entra resta **`da validare`**, anche se il foglio arriva da
chi se ne occupa. Il foglio dice *cosa*, non dice «verificato su fonte»: quello
è un atto separato, con un nome e una data, e si compie dalla pagina.

## Niente si cancella

Le voci già usate nelle pratiche restano valide. Una sottocategoria cancellata
lascerebbe righe di fattura senza classificazione su pratiche già rendicontate,
e il danno si vedrebbe a un controllo, non subito.

- **in uso** → si disattiva: resta leggibile dove è citata, non si propone più;
- **mai usata** → si elimina.

### L'unione dei duplicati

Il censimento lo compila una persona su un foglio: i duplicati sono inevitabili
(«Scaffalature» e «Scaffalature metalliche»). L'unione sposta voci e mappature
sulla superstite e **disattiva** l'altra.

Una mappatura che esiste già sulla superstite **non si sovrascrive**: due righe
sullo stesso capitolo darebbero un'ammissibilità che dipende dall'ordine di
lettura — cambierebbe senza che nessuno abbia cambiato niente. Quella in
conflitto si scarta e **si conta**, così chi unisce sa che c'era qualcosa da
guardare.

## Chi può scriverlo

Lo **scrive l'amministrazione**, lo consulta tutto il personale. È la stessa
scelta già fatta per il catalogo dei bandi, e per lo stesso motivo: una
sottocategoria classificata male, o un'ammissibilità sbagliata, non si vede
subito — si vede in rendicontazione, su tutte le pratiche collegate insieme.
Allargare il permesso dopo è una riga; riparare un catalogo corrotto no.

**[CHIEDERE]** Il brief prevede un permesso dedicato «gestione catalogo» per
chi non è amministratore. Serve una decisione su chi lo riceve: oggi i ruoli
sono admin / supervisor / editor / viewer, e assegnarlo da sé significherebbe
dare a qualcuno la scrittura su un catalogo che regge la rendicontazione di
tutte le pratiche.

## Cosa c'è nel seeder, e cosa no

`ExpenseTaxonomySeeder` crea **solo la struttura** con le categorie citate nel
brief e una o due sottocategorie d'esempio per ognuna, tutte `da_validare`.

Un catalogo di duecento voci «ragionevoli» generate da lì sembrerebbe un
censimento fatto: nessuno riaprirebbe il foglio, e le voci inventate
entrerebbero nelle pratiche con l'aria di dati verificati. **Il censimento vero
lo compila la consulente.**

Il seeder è idempotente e **non sovrascrive** le tolleranze né gli stati di
validazione già impostati.

---

## Come si verifica

`tests/Feature/Grants/ExpenseTaxonomyTest.php` (27 test) e
`tests/Feature/Grants/TaxonomyPageTest.php` (10 test).

| Proprietà | Perché è lei a essere difesa |
|---|---|
| **l'ammissibilità non registrata non è un sì** | restituire «ammissibile» per assenza di divieto fa entrare spese che il bando non copre, con la faccia di un dato verificato |
| la riga specifica vince su quella generica | «la categoria sì, ma questa voce no» è il caso che fa cadere le domande |
| l'ammissibilità di un bando non vale per un altro | è la ragione per cui il flag non sta sulla sottocategoria |
| il codice è la chiave e non si duplica | senza, il primo import crea tre categorie identiche |
| le colonne si leggono per intestazione | chi compila sposta le colonne: leggerle per posizione dà dati sbagliati che sembrano giusti |
| una riga di ammissibilità vuota viene scartata **con il motivo** | non deve diventare un «sì» |
| la prova a vuoto non scrive niente | correggere il foglio, non il database |
| senza tolleranza dichiarata ogni scostamento è rilevante | «null» non deve diventare «va bene tutto» |
| una voce in uso si disattiva, una mai usata si elimina | cancellare lascerebbe pratiche rendicontate senza classificazione |
| l'unione non sovrascrive una mappatura in conflitto | l'ammissibilità non deve dipendere dall'ordine di lettura |
| la natura decide se serve la prova di consegna | pretendere il DDT per un software insegna a marcare «non applicabile» senza guardare |
| i titoli tecnici restano possibilità | un requisito aperto da sé apre pratiche edilizie su interventi in edilizia libera |
| la parola chiave si confronta su parola intera | una corrispondenza falsa passa inosservata |
| il personale consulta ma non scrive, e la rotta rifiuta | non è un pulsante nascosto |
| il cliente non vede il censimento | è un catalogo interno |
| la validazione è un atto separato, con nome e data | scrivere una voce non vuol dire averla verificata |
| il foglio esportato si **apre** e contiene le righe | un export verificato dal solo fatto che il file esiste non dice niente |
