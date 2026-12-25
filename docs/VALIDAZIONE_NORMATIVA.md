# Validazione normativa — esiti

> **Compilata da Serena il 26/11/2026.** Questo documento non contiene più
> domande: contiene le **risposte con le fonti**, cosa è stato corretto nel
> codice, e cosa resta aperto — distinguendo ciò che aspetta una fonte da ciò
> che aspetta una **decisione dello studio**.
>
> Il file originale compilato è l'allegato
> `Scheda-validazione-normativa-FIANCA-compilata.xlsx`.

Le risposte di Serena sono riportate con le loro avvertenze. Dove lei ha
scritto «non verificato su fonte ufficiale» o «da confermare», la riga resta
**non validata** anche qui: una fonte dichiarata incerta non diventa certa
perché è stata trascritta.

---

## Quadro sintetico

| Area | Esito | Nel codice |
|---|---|---|
| Massimali de minimis | **confermati** tutti e quattro | nessuna modifica necessaria |
| Periodo de minimis | **corretto**: non è uguale per tutti i settori | **implementato**: 36 mesi mobili, tre esercizi per la pesca |
| Cumulo fra plafond | **mancava**: agricoltura e pesca confluiscono nel generale | **corretto** |
| Soglie dimensionali | **confermate**; il confronto ULA era già giusto | test che lo fissano |
| Due esercizi consecutivi | **mancava** | **corretto** |
| Controllo pubblico ≥ 25% | **mancava** | **corretto** |
| Aggregazione associate/collegate | **regole ottenute** | **implementate** |
| Impresa unica nel plafond | **non contata**: si contava il singolo cliente | **corretto** |
| Validità documenti | 4 voci su 11 **corrette** | **applicate** |
| DSCR | **nessuna formula normativa**: è una scelta | **decisione dello studio** |
| Bando di esempio MiniPIA | più voci **errate** | da correggere |
| Scaglioni del compenso | non determinabile da fonti | **decisione dello studio** |

---

## 1. Plafond de minimis

### Massimali: confermati

| Settore | Valore | Fonte |
|---|---|---|
| Generale | **300.000 €** | Reg. (UE) 2023/2831 art. 3 par. 2, in vigore 01/01/2024 – 31/12/2030 |
| Agricoltura (produzione **primaria**) | **50.000 €** | Reg. (UE) 1408/2013 art. 3 par. 2, come modificato dal Reg. (UE) 2024/3118; proroga al 31/12/2032 |
| Pesca e acquacoltura (produzione **primaria**) | **40.000 €** | Reg. (UE) 717/2014 art. 3 par. 2 bis (introdotto dal Reg. 2023/2391) |
| SIEG | **750.000 €** | Reg. (UE) 2023/2832 art. 3 par. 2 |

Tre precisazioni che cambiano l'uso dei numeri:

- il massimale ridotto per l'**autotrasporto merci conto terzi** (100.000 €
  del vecchio Reg. 1407/2013) **non esiste più**;
- **trasformazione e commercializzazione** di prodotti agricoli e ittici
  ricadono nel **generale**, non nei massimali di settore: i 50.000 e i 40.000
  valgono solo per la produzione primaria;
- i 40.000 della pesca valgono **perché l'Italia ha un registro centrale
  nazionale**; il massimale base del regolamento è 30.000. Serena segnala che
  l'applicazione dei 40.000 in Italia l'ha riscontrata su bandi e schede, **non
  su un atto ministeriale**: resta da confermare con chi gestisce pratiche
  pesca. Esiste anche un limite nazionale cumulativo (38.524.000 €) con nulla
  osta MASAF.

### Periodo: corretto

Il sistema usava **36 mesi per tutti**. La risposta:

| Settori | Periodo |
|---|---|
| Generale, agricoltura, SIEG | **tre anni mobili**, contati a ritroso **in giorni** dalla data della nuova concessione |
| Pesca e acquacoltura | **tre esercizi finanziari** dell'impresa — non è un periodo mobile |

Per i tre regolamenti mobili «36 mesi» equivale a «tre anni» e il
comportamento attuale è corretto.

Per la **pesca** era sbagliato, ed è stato corretto il 26/11/2026: la finestra
si calcola sugli ultimi tre esercizi dell'impresa, con la data di chiusura
dichiarata in anagrafica (`clients.fiscal_year_end_month/day`). Quando non è
dichiarata si assume il 31/12 — il caso di quasi tutte le società italiane — e
**lo si dice** nella nota del plafond.

La differenza non è accademica, e il verso che fa danno è uno: un aiuto di 38
mesi fa, già dimenticato dal conteggio mobile, può essere ancora dentro il
terzo esercizio. Lì la capienza dichiarata non esiste.

### Imputazione: confermata la concessione

L'aiuto si imputa alla **data di concessione** — quando l'impresa acquisisce il
diritto a riceverlo — non all'erogazione. `granted_at` è il campo giusto e
`StateAidLedger::syncFromApplication()` **non va cambiato**.

Dettagli utili: gli aiuti erogabili in più quote si imputano **per intero**
alla concessione, attualizzati; per gli aiuti fiscali automatici il RNA usa la
data di registrazione dell'Agenzia delle Entrate.

*Fonte: Reg. (UE) 2023/2831 art. 3 par. 3 e 6; Reg. 2023/2832 art. 3 par. 3;
Reg. 717/2014 art. 3 par. 4.*

### Impresa unica: confermata, e non è la partita IVA

Il plafond si conta sull'**impresa unica**, non sulla singola partita IVA.
Formano impresa unica le imprese fra cui esiste una di queste relazioni:
maggioranza dei diritti di voto; potere di nominare o revocare la maggioranza
degli amministratori; influenza dominante per contratto o statuto; controllo
della maggioranza dei voti per accordo fra soci. Vale anche **attraverso altre
imprese**.

Tre precisazioni:

1. contano solo i rapporti di **controllo** (le «collegate»), **non** le
   associate al 25-50%;
2. il massimale è **per Stato membro**;
3. imprese legate solo perché controllate dallo **stesso ente pubblico** non
   formano impresa unica.

Il Registro Nazionale Aiuti calcola già la Visura de minimis a livello di
impresa unica — che è la via più affidabile.

**Conseguenza per noi**: il registro è per singolo cliente, quindi serve il
collegamento fra anagrafiche. Le partecipazioni sono già registrate
(`client_participations`); manca l'uso nel conteggio del plafond. **Da fare.**

*Fonte: Reg. (UE) 2023/2831 art. 2 par. 2, art. 3 par. 2; DM 115/2017 art. 1
lett. v) e art. 14 c. 2-3.*

### Cumulo fra plafond: era il buco, ora è chiuso

> Gli aiuti **agricoli e ittici si sommano a quelli generali** entro il tetto
> di 300.000 €. Il SIEG è cumulabile per intero.

Il sistema contava i settori **separatamente**. Conseguenza concreta:
un'azienda con 50.000 agricoli e 280.000 generali risultava capiente su
entrambi i contatori, **con il tetto comune sfondato di 30.000** — l'errore
che si scopre al diniego.

**Corretto** (`CompanyProfileService::withCumulation()` +
`finanza.de_minimis.cumulates_into`): il massimale di settore resta come
sotto-limite e si aggiunge il controllo sul tetto comune. Il controllo di
capienza prima di presentare verifica adesso **entrambi** i vincoli, e il caso
«ci sta nel settore e sfonda il comune» ha un messaggio suo.

*Fonte: Reg. (UE) 2023/2831 art. 5. Test:
`tests/Feature/Grants/DeMinimisCumulationTest.php`.*

### Il quinto valore: «non de minimis»

Serena segnala che molti bandi sono **aiuti in esenzione** (GBER, Reg.
651/2014) e non consumano alcun plafond — il MiniPIA è fra questi.

Nella piattaforma questo caso **esiste già**: `aid_scheme = exemption`, e
`StateAidLedger::consumesDeMinimis()` non registra nulla. Il settore de minimis
non viene nemmeno guardato. Quindi non serve un quinto valore nel campo
settore: serve che il bando abbia **lo schema di aiuto giusto**, ed è una voce
del catalogo.

**Da verificare in configurazione**: che i bandi in esenzione abbiano
`aid_scheme = exemption` e non `de_minimis`.

---

## 2. Dimensione d'impresa

### Soglie: confermate

Micro < 10 ULA e ≤ 2 mln; piccola < 50 e ≤ 10 mln; media < 250, ≤ 50 mln di
fatturato **o** ≤ 43 mln di attivo.

Due chiarimenti che il sistema **già rispettava**, e che ora hanno un test che
li fissa:

- gli ULA sono **«meno di»**, non «fino a»: con 10,00 ULA l'impresa è già
  piccola. Il confronto era già `<`; l'etichetta `max_employees_ula: 10` è
  ambigua e leggendola verrebbe naturale «correggerla» in `<=` — e sarebbe una
  classe sbagliata su ogni azienda da esattamente 10 ULA;
- fra fatturato e attivo basta rispettarne **uno**: si è grandi solo
  superandole **entrambe**.

*Fonte: Allegato I Reg. (UE) 651/2014 (= Racc. 2003/361/CE) art. 2; DM
18/04/2005 art. 2, con gli esempi applicativi (9 = micro, 10 = piccola).*

### Due esercizi consecutivi: corretto

> La qualifica si acquisisce o si perde **solo** se le soglie sono superate, o
> rientrate, per **due esercizi contabili consecutivi**.

Il sistema guardava il solo ultimo bilancio, e sbagliava in due direzioni:
un'azienda cresciuta in un anno risultava già di classe superiore e si
presentava con l'intensità più bassa (ci perdeva); una appena rientrata sotto
le soglie risultava PMI quando non lo era ancora (la domanda cade in
istruttoria).

**Corretto**: la classe resta quella dell'ultimo esercizio e si dichiara il
**consolidamento** — confermato, in attesa del secondo esercizio, o non
verificabile. Non decide al posto di una persona, perché l'**eccezione** conta:
per fusione, acquisizione o ingresso in un gruppo il cambio è **immediato**, e
il sistema non sa se c'è stata.

*Fonte: Allegato I art. 4 par. 2-3; Guida dell'utente p. 14. Avvertenza di
Serena: il DM 18/04/2005 non riproduce la regola, ma nei bandi in esenzione che
richiamano l'Allegato I si applica. Test:
`tests/Feature/Grants/CompanySizeConsolidationTest.php`.*

### Aggregazione di associate e collegate: implementata il 26/11/2026

**Classificazione** — si usa la percentuale **più alta** fra capitale e diritti
di voto:

| Tipo | Quando |
|---|---|
| **Autonoma** | nessuna partecipazione, in entrata o in uscita, ≥ 25% |
| **Associata** | ≥ 25% senza controllo |
| **Collegata** | maggioranza dei voti, **oppure** diritto di nominare/revocare la maggioranza degli amministratori, **oppure** influenza dominante per contratto o statuto, **oppure** controllo della maggioranza dei voti per accordo fra soci |

**Come si sommano:**

- **collegate: al 100%**, dirette e indirette, tutta la catena — salvo che
  siano già in un bilancio consolidato (e allora non si somma due volte);
- **associate: pro quota**, e **solo il primo livello** (immediatamente a monte
  o a valle dell'impresa e delle sue collegate). Le associate delle associate
  **non** si contano. Prima di applicare la quota, al dato dell'associata si
  somma il **100% delle sue collegate**;
- **persone fisiche**: due imprese controllate dalla stessa persona, o da un
  gruppo che agisce di concerto, sono **collegate** se operano sullo stesso
  mercato o su mercati contigui. Il DM rende il criterio operativo: stessa
  divisione ATECO, oppure una fattura all'altra ≥ 25% del proprio fatturato. La
  Guida considera i legami familiari sufficienti a presumere il concerto.

**Il controllo di fatto conta**, e decide: tre delle quattro relazioni di
collegamento **non dipendono dalla percentuale**. Il campo che già registriamo
deve poter portare a «collegata» un'impresa anche **sotto il 50%**, e va sempre
accompagnato dal documento che lo prova.

**Eccezioni** (fino al 50% non rendono associata): società pubbliche di
partecipazione, venture capital, business angel entro 1.250.000 €, università
e centri di ricerca senza scopo di lucro, investitori istituzionali, enti
locali con bilancio sotto 10 mln e meno di 5.000 abitanti.

**Fuori formula**: partecipazione pubblica ≥ 25% di capitale o voti → **non è
PMI**, qualunque siano i numeri. **Implementato** il 26/11/2026: il dato si
registra sulla partecipazione (`is_public_entity`), e le eccezioni — società
pubbliche di partecipazione, enti locali piccoli — non escludono.

Come è implementata, e le cinque cose che il calcolo di proposito NON fa, in
[STRUTTURA_SOCIETARIA.md](STRUTTURA_SOCIETARIA.md) § 6.

*Fonte: Allegato I artt. 3, 4, 6; DM 18/04/2005 artt. 2-3; Guida dell'utente
alla definizione di PMI (2020), pp. 7, 11, 16-23, 34-36. Serena non ha trovato
un foglio di calcolo ufficiale: la Guida contiene un modello di dichiarazione
con le schede di calcolo, il DM ha note esplicative in appendice.*

---

## 3. DSCR — nessuna formula normativa: è una decisione

> «Nessuna norma fissa la formula: è una convenzione e va scelta da voi.»

Le fonti concordano su un punto: **l'EBITDA da solo non è il numeratore**,
vanno tolte almeno imposte e investimenti.

### Le tre convenzioni documentate

| | Numeratore | Denominatore |
|---|---|---|
| **A** — CNDCEC, budget di tesoreria | cassa iniziale + entrate previste − tutte le uscite **tranne** i rimborsi di capitale (quindi al netto di imposte, investimenti e interessi) | **solo quota capitale** dei debiti finanziari in scadenza |
| **B** — CNDCEC, OIC 10 | flusso operativo (OIC 10 §§ 26-31) − ciclo investimenti (§§ 32-37) + liquidità iniziale + linee di credito utilizzabili | capitale + interessi, più debiti fiscali/contributivi scaduti o rateizzati, più fornitori oltre il fisiologico, più linee in scadenza salvo rinnovo |
| **C** — prassi bancaria (SACE) | flusso disponibile al servizio del debito, netto di tasse, investimenti e spese operative | quota capitale + interessi |

**Periodo**: sempre **prospettico**. CNDCEC sei mesi, estendibili alla durata
residua dell'esercizio; prassi bancaria dodici mesi. Nessuna fonte prescrive la
media di due o tre esercizi storici.

**Soglia**: l'unica documentata è **1,0** (sotto 1 il CNDCEC lo considera
indice di crisi). Non esiste una soglia di legge a 1,2 o 1,3: SACE indica 1,2
come valore «generalmente» considerato buono. È quindi una nostra regola, salvo
indicazione del bando o della banca.

**Leasing — da decidere, e nessuna fonte lo regola.** Nota tecnica di Serena,
dichiarata come sua e non tratta dalle fonti: nei bilanci OIC il canone è un
costo operativo (B8) **già sottratto dall'EBITDA**; mettendolo anche nel
denominatore **si conta due volte**. Le due strade coerenti: canone intero
lasciato come costo nel numeratore e fuori dal denominatore; oppure canone
riaggiunto al numeratore e messo nel denominatore, spezzato come un mutuo.
Danno due numeri diversi: **la convenzione va scritta accanto al risultato**.

**Su quali bandi**: solo su alcuni → parametro del catalogo, **spento per
default**. Nel MiniPIA il DSCR non compare. È una metrica della banca più che
del bando, e il MiniPIA richiede la delibera bancaria: la banca lo calcolerà
con la propria convenzione. Utile come controllo interno prima di andare in
banca, **dichiarando quale convenzione si è usata**.

**I dati del bilancio non bastano.** Servono: budget di tesoreria (A) o
rendiconto OIC 10 prospettico (B); piani di ammortamento con quota capitale e
interessi per scadenza; fidi accordati e utilizzati (Centrale dei Rischi);
debiti tributari e contributivi scaduti o rateizzati. Dal bilancio si ricavano
solo EBITDA, imposte, oneri finanziari e debiti entro/oltre l'esercizio:
abbastanza per una **stima storica indicativa**, non per il DSCR delle fonti.

> **Non implementato, e di proposito.** Finché non è scelta la convenzione, un
> DSCR calcolato darebbe un numero preciso con una convenzione diversa dalla
> vostra, e finirebbe in banca. Vedi «Decisioni aperte».

*Fonte: CNDCEC «Crisi d'impresa – Gli indici dell'allerta», bozza 20/10/2019,
§§ 3.1.2, 3.2.2 e 5.3, note 6-7; SACE Education; Orientamenti ABE/GL/2020/06
parr. 118-119, 128-134, 150; OIC 10.*

---

## 4. Settore de minimis dei bandi

| Bando | Regime | Note |
|---|---|---|
| **MiniPIA ordinario** (Regione Puglia) | **non de minimis**: aiuti in esenzione, Reg. 651/2014 artt. 14, 18, 19, 28, 29, 31, 38, 41 | nessun plafond consumato; valgono intensità e cumulo dell'Avviso |
| **MiniPIA Taranto (JTF)** | **da verificare**, verosimilmente come l'ordinario | l'articolo sui regimi non è stato letto: sito regionale non raggiungibile |
| **TecnoNidi** (Regione Puglia) | **da verificare** | controllare l'articolo «regimi di aiuto» dell'Avviso (BURP 23/11/2023) |

L'elenco completo dei bandi seguiti **è un dato nostro** e va completato.

*Fonte: Avviso MiniPIA, Det. Sez. Competitività n. 89 del 06/02/2024, BURP
n. 12 dell'08/02/2024, art. 1 c. 3 e art. 16.*

---

## 5. Validità dei documenti

### Confermati

Centrale dei Rischi (nessuna scadenza di legge), DURC **120 giorni** dalla
richiesta, bilancio e dichiarazione dei redditi per anno, statuto e atto
costitutivo senza scadenza.

Sulla **visura**: 180 giorni è una regola **prudenziale corretta, non un
obbligo**. Il DPR 445/2000 art. 41 riguarda i *certificati*; la visura in senso
stretto non è un certificato e non ha scadenza di legge. Va tenuta come
**avviso, non come blocco** — ed è così che è implementata.

Sulla **Centrale dei Rischi**: i dati cambiano ogni mese, e quanto debba essere
recente è una **nostra** regola operativa, ancora da decidere.

### Da correggere — quattro voci

| Documento | Oggi | Corretto |
|---|---|---|
| **Titolo di disponibilità della sede** | nessuna scadenza | **la data di fine del contratto** (locazione, comodato…); nessuna scadenza solo per la proprietà. Va confrontata con la durata del vincolo del bando — per MiniPIA: fine investimento + 3 anni |
| **Documento d'identità del legale rappresentante** | nessuna scadenza | **la data stampata sul documento** |
| **Dichiarazione di dimensione d'impresa** | nessuna scadenza | vale per la **singola domanda**; da rifare a ogni nuovo bilancio approvato e a ogni variazione delle partecipazioni |
| **Dichiarazione de minimis** | nessuna scadenza | vale per la **singola domanda** |

Sulle **carte d'identità cartacee**: dal 03/08/2026 hanno perso validità (Reg.
UE 2025/1208) e il DL 108/2026 art. 11 le lascia utilizzabili, se non scadute,
solo fino al **31/01/2027** per i rapporti con la PA. Un documento scaduto può
ancora essere esibito se l'interessato dichiara in calce che i dati non sono
variati (DPR 445/2000 art. 45 c. 3). Serena segnala come **non verificata su
fonte ufficiale** la notizia della CIE senza scadenza per gli over 70.

Sulla **dichiarazione de minimis**: dal 01/07/2020 la verifica degli importi
avviene sul **Registro Nazionale Aiuti** e l'autocertificazione degli aiuti
ricevuti non è più dovuta. Resta la dichiarazione sul perimetro di impresa
unica e sugli aiuti non ancora in RNA. **Sostituirla con la «Visura de minimis»
RNA è più affidabile.**

### Documenti che mancano all'elenco

Dichiarazione sostitutiva sui requisiti; dichiarazione **DNSH** (fino a
250.000 € di investimenti produttivi) o matrice ambientale, check list e
relazione sulla verifica climatica (oltre); relazione tecnico-estimativa
asseverata; computo metrico su Prezziario Regione Puglia; perizia giurata per
forniture da società collegate; CV dei consulenti; delibera del finanziamento
bancario; libro soci e bilanci di associate e collegate; bilanci degli ultimi
due o tre esercizi; **Visura de minimis RNA**; attestazioni per le premialità
(rating di legalità, certificazione parità di genere, società benefit).

*Elenco dichiarato non esaustivo: la modulistica completa non è stata letta.*

### Preavviso di 60 giorni sui documenti d'identità

Nessuna norma lo fissa: è una nostra scelta, e 60 giorni è compatibile con i
tempi di rinnovo. Per le carte **cartacee** conviene un avviso immediato.

---

## 6. Bando di esempio MiniPIA — più voci errate

> **Il 45% a sistema è il MiniPIA *Taranto*, non l'ordinario.** Va chiarito
> quale dei due vogliamo come esempio.

| Voce | A sistema | Corretto |
|---|---|---|
| PROD micro e piccola | 45% | **35%** sovvenzione diretta (ordinario), tetto 55% con le aggiuntive; **45%** diretta a Taranto (tetto 65%) |
| PROD media | 35% | le **medie non sono beneficiarie**. Esiste solo la «piccola che acquisisce la qualifica di media tramite partecipazioni»: 25% ordinario, 35% Taranto |
| Regola innovazione+marketing ≥ 10% | 10% bloccante | la regola è **investimenti produttivi ≤ 90%** del progetto integrato: nel 10% residuo contano anche formazione, tutela ambientale, consulenze e fiere |
| Conclusione investimento | 18 mesi dalla concessione | **24 mesi dalla comunicazione dell'esito positivo delle verifiche**, prorogabili su richiesta motivata |
| Visura entro N giorni | 180 | **non presente nell'Avviso**: tenerla come avviso generale, non come regola del bando |

**Una incoerenza nostra, segnalata**: nelle righe PROD il sistema usa la **sola
sovvenzione diretta**, mentre INN/MKT/CONS usano il **tetto complessivo**
(30% + fino a 20%). Non sono omogenei: così il contributo stimato per
l'innovazione è **sovrastimato di 20 punti** rispetto agli investimenti
produttivi. Va scelta una sola base.

Altre note: la voce «comunicazione e marketing» **non esiste** nell'Avviso —
esistono consulenze specialistiche/internazionalizzazione (tetto 500.000 €) e
partecipazione a fiere (tetto 500.000 €); le tariffe dei consulenti vanno da
300 a 600 €/giornata. Altri termini: delibera bancaria entro 6 mesi, richiesta
di erogazione entro 3 mesi dalla conclusione.

*Serena segnala: nuove domande MiniPIA ordinario sospese dal 03/03/2026 (fonti
secondarie concordi); il testo integrale delle versioni 2025-2026 sul sito
regionale non era raggiungibile.*

---

## 7. Scaglioni del compenso — non determinabile da fonti

> «Lo dice solo il testo dei vostri mandati.»

Serena ha verificato l'aritmetica dei due esempi (12.000 contro 11.000 su un
contributo da 300.000) e **non ha trovato mandati P.A.N. o Growth Solution
Technology con scaglioni**: nel Drive c'era solo un preventivo di terzi con
percentuali fisse sull'intero progetto, che non risolve la domanda.

Come si riconosce leggendo la clausola:

- «la percentuale dello scaglione raggiunto si applica all'intero importo» →
  `on_total`;
- «per la parte eccedente», «sulla quota compresa fra» → `marginal`.

Se il mandato non lo specifica, **va chiarito per iscritto prima di attivare il
calcolo**. Il listino resta su `on_total`, che è il valore con cui il sistema
è partito: non è una conferma.

---

## Decisioni aperte — dello studio, non di Serena

1. **Convenzione DSCR**: quale delle tre (A, B, C), come trattare il leasing,
   quale soglia. Senza, il DSCR non si implementa.
2. **Scaglioni**: quale modalità dicono i mandati.
3. **Quale MiniPIA** è il bando di esempio: ordinario o Taranto.
4. **Base di calcolo** delle intensità: sovvenzione diretta o tetto
   complessivo, per tutte le voci.
5. **Freschezza della Centrale dei Rischi**: entro quanti giorni la
   consideriamo utilizzabile.
6. **Elenco completo dei bandi seguiti**, con il regime di aiuto di ciascuno.

## Da fare nel codice

| Cosa | Perché non è già fatto |
|---|---|
| Correzione del bando di esempio MiniPIA | dipende dalle decisioni 3 e 4 |
| DSCR | dipende dalla decisione 1 |
| Modalità scaglioni (`on_total` o `marginal`) | dipende dalla decisione 5 |
| Soglia DNSH (250.000 €) applicata e non solo descritta | è una regola dell'Avviso, cioè un dato da bando, e non c'è un campo dove metterla |
| Perizia giurata pretesa da sola quando il fornitore è una collegata | le collegate ora si riconoscono, l'obbligo automatico no |
| Freschezza della Visura de minimis RNA e della Centrale dei Rischi | è una scelta dello studio, ancora da fare |

### Fatto il 26/11/2026

| Cosa | Dove |
|---|---|
| Aggregazione di associate e collegate | `CompanyAggregationService`; [STRUTTURA_SOCIETARIA.md](STRUTTURA_SOCIETARIA.md) § 6 |
| Regola dei due esercizi consecutivi | `CompanyProfileService::consolidation()` |
| Controllo pubblico ≥ 25% → non PMI | `CompanyAggregationService::publicOwnership()` |
| Cumulo agricoltura/pesca nel tetto comune | `config/finanza.php`, `withCumulation()` |
| **Impresa unica** nel conteggio del plafond | `CompanyAggregationService::singleUndertaking()` |
| **Periodo a esercizi finanziari** per la pesca | `CompanyProfileService::periodFor()`, `clients.fiscal_year_end_*` |
| **Validità dei quattro documenti** | `document_types.expiry_source`; [SCADENZE_DOCUMENTI.md](SCADENZE_DOCUMENTI.md) |
| **I quindici tipi di documento mancanti** (§ 5), Visura de minimis RNA compresa | `DocumentTypeSeeder` |
| **Confronto fra scadenza del titolo di sede e vincolo del bando** | `grant_programs.retention_months`, `AlertEngine::retentionCoverageAlerts()` |
| **Avviso sulle carte d'identità cartacee** (31/01/2027) | `AlertEngine::paperIdentityCardAlerts()`, data in `config/finanza.php` |
