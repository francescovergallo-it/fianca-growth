# Scheda di validazione normativa

> Per **Serena**. Nessuno dei valori qui sotto è stato verificato su fonte
> normativa: sono stati messi per far funzionare il sistema e sono **dichiarati
> come non validati** anche nell'interfaccia, che mostra un avviso «Regola da
> validare» accanto a ogni numero che viene da qui.
>
> Non serve leggere codice. Per ogni riga: **confermi / correggi / non si
> applica**, e dove possibile la fonte (norma, articolo, bando).

Compilata la scheda, i valori si cambiano **da interfaccia o da
configurazione**, senza rilasci: nessuna di queste cifre è scritta dentro la
logica del programma.

---

## 1. Plafond de minimis — priorità **alta**

È il blocco che pesa più di tutti: se un massimale è sbagliato, il sistema
dice a un cliente che ha capienza quando non l'ha, e l'errore si scopre al
diniego.

Periodo mobile su cui si sommano gli aiuti ricevuti (non anni di calendario,
ma gli ultimi N mesi a partire da oggi):

| Voce | Valore nel sistema | Confermi? | Fonte |
|---|---|---|---|
| Durata del periodo | **36 mesi** | | |

Massimali per settore:

| Settore | Valore nel sistema | Confermi? | Fonte |
|---|---|---|---|
| Generale | **300.000 €** | | |
| Agricoltura | **50.000 €** | | |
| Pesca e acquacoltura | **40.000 €** | | |
| SIEG (servizi di interesse economico generale) | **750.000 €** | | |

**Domande aperte**

1. il periodo di 36 mesi si conta sull'**impresa unica** (comprese
   collegate/controllate) o sulla singola partita IVA? Oggi il registro è per
   singolo cliente: se la risposta è «impresa unica», serve un collegamento
   fra le anagrafiche;
2. quali settori mancano all'elenco?

   Collegata: ogni **bando** ora dichiara in quale settore de minimis ricade
   (`grant_programs.de_minimis_sector`). Dove non e' dichiarato il calcolo
   assume il **generale** e lo scrive in pagina. I bandi che seguiamo in quale
   settore ricadono? I massimali differiscono di un ordine di grandezza, quindi
   un contributo agricolo scalato dal plafond generale fa risultare capiente
   un'azienda che non lo e'.
3. l'aiuto si imputa alla data di **concessione** o di **erogazione**? Oggi il
   registro usa la data di concessione (`granted_at`), ed e' la data da cui
   decorre il periodo mobile di 36 mesi. Dal 18/11/2026 la registrazione e'
   **automatica** alla concessione di una pratica, quindi questa risposta
   decide quando un aiuto entra ed esce dal plafond per tutte le pratiche: se
   l'imputazione corretta fosse l'erogazione, il punto da cambiare e'
   `StateAidLedger::syncFromApplication()`.

> La soglia di avviso all'**80%** del plafond non è normativa, è una scelta
> operativa: serve a sapere che il plafond si sta chiudendo *prima* di
> presentare una domanda. Dimmi solo se 80% ti va bene.

---

## 2. Soglie di dimensione d'impresa — priorità **alta**

Determinano l'intensità di aiuto e l'ammissibilità: una media impresa
classificata come piccola si presenta con la percentuale sbagliata.

Regola applicata: una classe vale se gli **ULA sono sotto il limite** *e*
almeno uno fra fatturato e attivo di bilancio è sotto il proprio limite. Si
valuta dalla più piccola alla più grande, e vince la prima che rientra.

| Classe | ULA massimi | Fatturato massimo | Attivo di bilancio massimo | Confermi? |
|---|---|---|---|---|
| Micro | **10** | **2.000.000 €** | **2.000.000 €** | |
| Piccola | **50** | **10.000.000 €** | **10.000.000 €** | |
| Media | **250** | **50.000.000 €** | **43.000.000 €** | |
| Grande | oltre | oltre | oltre | |

**Domande aperte**

1. la regola «ULA *e* (fatturato *o* attivo)» è corretta così?
2. imprese **associate e collegate**. Dal 18/11/2026 la piattaforma **registra**
   le partecipazioni (società A → società B, con percentuale e documento di
   origine) ma **non le aggrega**: il risultato resta marcato come «calcolato
   sui dati della singola impresa». Mancano le regole, e sono queste:

   | Serve | Oggi |
   |---|---|
   | soglie autonoma / associata / collegata | nessuna: la classificazione la scrive una persona |
   | come si sommano le associate (pro quota?) | non implementato |
   | come si sommano le collegate (al 100%?) | non implementato |
   | se contano i soli rapporti diretti o anche quelli indiretti | non implementato |
   | se il controllo di fatto conta oltre alla percentuale | registrato come campo, non usato in nessun calcolo |

   Nel brief del 18/11 le soglie sono indicate come «<25% autonoma, 25-50%
   associata, >50% collegata» ma **espresse in modo confuso in riunione**:
   non sono state implementate. Serve il foglio di calcolo di riferimento.

   Conseguenza pratica: finché manca, una micro impresa collegata a una grande
   risulta micro, si presenta con l'intensità di aiuto della micro e in
   istruttoria la domanda cade.
3. quanti esercizi servono per consolidare un cambio di classe (il principio
   dei due esercizi consecutivi)? Oggi il sistema guarda l'ultimo bilancio
   inserito.

---

## 3. Validità dei documenti — priorità **media**

Giorni oltre i quali il sistema considera un documento **scaduto** e genera un
avviso. È il valore di default: ogni bando può sovrascriverlo.

| Documento | Validità nel sistema | Confermi? | Fonte |
|---|---|---|---|
| Visura camerale | **180 giorni** | | |
| Centrale dei Rischi | **nessuna scadenza** | | |
| Titolo di disponibilità della sede | **nessuna scadenza** | | |
| DURC | **120 giorni** | | |
| Bilancio d'esercizio | per anno, nessuna scadenza | | |
| Dichiarazione dei redditi | per anno, nessuna scadenza | | |
| Documento d'identità del legale rappresentante | nessuna scadenza | | |
| Statuto | nessuna scadenza | | |
| Atto costitutivo | nessuna scadenza | | |
| Dichiarazione di dimensione d'impresa | nessuna scadenza | | |
| Dichiarazione de minimis | nessuna scadenza | | |

Sulla **visura** il dubbio è esplicito: molti bandi chiedono «non anteriore a
6 mesi», altri «90 giorni». Oggi c'è 180. Se la pratica più restrittiva è 90,
conviene mettere 90 come default e alzarlo per i bandi che lo consentono — il
contrario produce avvisi che arrivano troppo tardi.

**Documenti che mancano all'elenco?** Oggi ci sono anche: preventivo, fattura,
quietanza di pagamento, domanda presentata, provvedimento di concessione,
«altro».

Sulla **Centrale dei Rischi**: la segnalazione è mensile, ma quanto si possa
considerare attuale è una valutazione di merito. Oggi non ha scadenza: se un
rapporto di tre mesi fa non è più utilizzabile per validare i finanziamenti in
essere, dimmi entro quanti giorni.

Sui **documenti d'identità di amministratori e soci**: la scadenza ora è
registrata sulla persona, e il sistema avvisa **60 giorni prima**. È un valore
operativo, non normativo: ti va bene 60?

---

## 4. Bando di esempio (MiniPIA) — priorità **bassa**

> **Tutto il contenuto di questo bando è segnaposto.** Serve a mostrare *come*
> si configura un bando, non a rappresentarne uno vero. Se è più comodo, lo
> cancelliamo e configuriamo direttamente il primo bando reale: la scheda qui
> sotto serve solo se vuoi che l'esempio sia corretto.

### 4.1 Intensità di aiuto per capitolo e dimensione

| Capitolo | Dimensione | % nel sistema | Confermi? |
|---|---|---|---|
| Attivi produttivi (PROD) | Micro | **45%** | |
| Attivi produttivi (PROD) | Piccola | **45%** | |
| Attivi produttivi (PROD) | Media | **35%** | |
| Innovazione tecnologica (INN) | tutte | **50%** | |
| Comunicazione e marketing (MKT) | tutte | **50%** | |
| Consulenze (CONS) | tutte | **50%** | |

Nessuna **quota minima o massima per capitolo** è stata impostata, di
proposito: non ne è stata inventata nessuna. Se un capitolo ha un tetto (per
esempio «le consulenze non oltre il 20% dell'investimento»), va qui.

### 4.2 Regole parametriche

| Regola | Parametro nel sistema | Gravità | Confermi? |
|---|---|---|---|
| Innovazione + marketing devono pesare almeno una quota dell'investimento | **10%** | bloccante | |
| L'investimento va concluso entro N mesi dalla concessione | **18 mesi** | avviso | |
| La visura non deve essere anteriore a N giorni | **180 giorni** | avviso | |

«Bloccante» significa che il sistema **impedisce** l'avanzamento della pratica;
«avviso» che lo segnala e lascia decidere. Dimmi se la gravità è giusta: una
regola bloccante sbagliata ferma una pratica legittima, una regola che doveva
bloccare e avvisa soltanto la lascia passare.

### 4.3 Documenti richiesti per fase

L'abbinamento documento/fase del bando di esempio è **plausibile ma non
verificato**. Se validiamo un bando reale, questa tabella si compila da lì.

---

## 5. Cosa succede dopo

1. le voci confermate perdono l'etichetta «da validare» e l'interfaccia smette
   di mostrare l'avviso accanto ai numeri che ne derivano;
2. le voci corrette si cambiano da **Configurazioni** (plafond e soglie
   dimensionali) o dalla **scheda del bando** (intensità, regole, documenti);
3. le voci «non si applica» si disattivano invece di essere cancellate, così
   resta la traccia della decisione.

**Finché una voce resta da validare, il numero che ne deriva viene mostrato con
l'avviso.** È voluto: un massimale non verificato che appare come un dato
certo è peggio di un dato mancante, perché nessuno lo va a controllare.

---

## 6. Dove stanno i valori (per chi sviluppa)

| Blocco | File |
|---|---|
| Plafond de minimis, soglie dimensionali | `config/finanza.php` |
| Tipi di documento e validità | `database/seeders/DocumentTypeSeeder.php` |
| Bando di esempio: capitoli, intensità, regole, documenti | `database/seeders/MiniPiaExampleSeeder.php` |

Ogni riga non validata porta `validation_state = 'da_validare'` a database, ed
è quel campo — non un commento nel codice — che fa comparire l'avviso
nell'interfaccia.
