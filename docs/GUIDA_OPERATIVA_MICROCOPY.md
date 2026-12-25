# Guida operativa e testi di aiuto a schermo — FIANCA Growth

Stato: **bozza del 21/12/2026**, nata dalla riunione di prova della piattaforma
(Francesco + referente operativo). Serve a tre cose, tenute separate di proposito:

1. **Guida operativa** — il flusso e i documenti da caricare in ogni fase, in
   parole semplici, per chi usa la piattaforma senza essere un consulente di
   finanza agevolata senior.
2. **Microcopy** — descrizioni di sezione e tooltip dei campi, pronti da mettere
   a schermo, ancorati a sezioni e campi **che esistono davvero** (percorso del
   componente indicato per ognuno).
3. **Suggerimenti a schermo** — le prime indicazioni che compaiono mentre
   l'operatore lavora (hint di primo utilizzo), per schermata.

In coda: **glossario** dei termini di dominio, **ambiguità da decidere** e
**difetti osservati** durante la prova (tenuti separati: non sono testi, sono
bug).

> ## Scoperta importante da leggere prima di tutto
>
> Mappando le schermate è emerso che **la piattaforma ha già moltissima
> microcopy, e scritta bene**: quasi ogni sezione ha un testo di aiuto in grigio,
> spesso ottimo (vedi §8 e le citazioni verbatim qui sotto). Il problema della
> riunione quindi **non è "mancano i testi"**, ma:
>
> 1. **Manca la mappa del percorso complessivo** — dove sono, cosa viene prima e
>    cosa dopo. Nessuna schermata lo dice.
> 2. **I termini di dominio non sono spiegati a schermo** — CUP, CIG, SAL, PEC,
>    SDI, REA, ATECO, CRO, TRN, P7M, DDT, SCIA, "bussola", "capitolo", "gruppo
>    soglia", "liberatoria", "cumulo"… chi non è del mestiere si blocca. → è il
>    gap più grande e il più facile da chiudere: vedi il **glossario** (§9) e i
>    tooltip proposti.
> 3. **Alcune schermate operatore mostrano roba tecnica** (JSON `params/scope`,
>    metriche "peso"/"carico") senza spiegarla.
> 4. **Non esistono hint di primo utilizzo** che accompagnino l'operatore.
>
> Conseguenza pratica: gran parte del lavoro è **rendere visibile e spiegare**
> ciò che c'è (un flusso in testa, un glossario, qualche tooltip "?"), non
> riscrivere.

---

## 1. Come leggere questa guida

- Ogni schermata ha: **Cosa fa**, **Cosa carichi e quando**, **Testi già
  presenti** (verbatim, per non duplicarli), **Da aggiungere** (microcopy
  pronta), **Suggerimento a schermo**.
- Le frasi tra «virgolette basse» sono pronte da incollare. Tono FIANCA:
  diretto, concreto, niente acronimo senza spiegazione.

---

## 2. Il flusso in una pagina

La piattaforma inverte la vecchia prassi: **prima si acquisisce e si configura
il bando, poi gli si agganciano i clienti.** Non si parte dal cliente.

```
Radar bandi            →  trova gli avvisi ogni mattina sulle fonti pubbliche
   │                       (coda «Da guardare»): si guardano, si scartano o si
   │ «Porta nel catalogo»  portano nel catalogo come BOZZA (spenta, da validare)
   ▼
Catalogo bandi         →  la bozza entra in piattaforma
   │ «Modifica»            si legge l'Avviso e si configura il bando
   ▼
Configurazione bando   →  capitoli di spesa, intensità, regole, documenti per fase
   │ «Dichiara verificato» un amministratore valida → il bando si può usare
   ▼
Pratica (azienda+bando)→  eredita capitoli/regole/documenti del bando
   │ fase per fase         qui si lavora il singolo caso
   ▼
Valutazione → Domanda → (Concessione) → SAL → Rendicontazione finale
                           │
                           └── Dossier di spesa / Bussola: fatture, pagamenti,
                               variazioni, riepilogo per l'ente
```

**La regola d'oro** (scioglie metà dei dubbi della riunione):

> Quello che configuri **sul bando** vale per **tutti** i clienti che gli
> agganci. Quello che fai **sulla pratica** vale **solo per quel cliente**.

Confermato dal codice: i documenti aziendali «si cercano nell'archivio del
cliente prima di chiederglieli di nuovo» e l'elenco dei documenti della pratica
**segue da solo il bando**, dopo un'anteprima di chi cambia, finché la fase non è
presentata. Quindi capitoli, regole e lista documenti si impostano **una volta** sul bando.

---

## 3. Documenti: le 4 fasi e i 2 ambiti

Il nodo più discusso in riunione. Il modello è già corretto: ogni documento
richiesto ha una **fase** e un **ambito**, e sia lato staff sia lato cliente i
documenti vengono **raggruppati per fase**.

**Le 4 fasi** (enum `GrantPhase`, già con descrizione per il cliente):

| Valore | Etichetta | A cosa serve (testo già presente) |
|---|---|---|
| `evaluation` | **Valutazione** | «Serve per capire se la vostra azienda può partecipare al bando.» |
| `application` | **Domanda** | «Serve per presentare la domanda all'ente.» |
| `interim_report` | **SAL** | «Serve per chiedere un acconto sull'agevolazione a lavori in corso.» |
| `final_report` | **Rendicontazione finale** | «Serve per chiudere la pratica e incassare il saldo.» |

Perché conta: in **Domanda** servono i **preventivi** (non le fatture), statuto,
visura, bilancio, documento del legale rappresentante. **Fatture, bonifici
parlanti, quietanze, CUP/CIG** sono roba di **SAL/Rendicontazione**. La
piattaforma divide i documenti per fase proprio perché al cliente, nella sua
area, esca **solo ciò che serve in quel momento**.

**I 2 ambiti** (enum `GrantDocumentRequirement::scopeOptions`):

- **Documento aziendale (riusabile)** (`base`) — vale per l'azienda a
  prescindere dalla pratica: visura, statuto, bilancio, DURC… Si carica una
  volta nell'archivio del cliente e si riusa (ha una scadenza: la piattaforma
  avvisa quando va rinnovato). Lato cliente vivono in **"I vostri documenti"**.
- **Specifico della pratica** (`specific`) — nasce con quel progetto: CV del
  consulente di *quel* marketing, perizia di *quel* bene, piano d'investimenti.
  Lato cliente vivono dentro la singola pratica.

> Dubbio emerso: «la rendicontazione va sul bando o sul cliente?». Risposta: le
> **regole e l'elenco** di rendicontazione stanno **sul bando** (fasi
> `interim_report`/`final_report`), perché uguali per tutti; i **file veri** (le
> fatture) li carica il cliente/operatore **sulla pratica**, nel Dossier di
> spesa. Non è un aut-aut.

---

## 4. Schermata per schermata

Legenda: ✅ testo già presente (tenerlo) · ➕ da aggiungere · ⚠️ gap/difetto.

### 4.1 Radar bandi — `Radar/Index.vue`, `Radar/Show.vue`

**Cosa fa.** Raccoglie gli avvisi trovati ogni mattina sulle fonti pubbliche.
Non sono ancora bandi: si guardano e si portano a catalogo o si scartano.

✅ Ottimi testi già presenti: intestazione «Gli avvisi trovati ogni mattina…
si guardano, e si portano nel catalogo o si scartano»; stato vuoto «Il primo
giro automatico è alle 06:40 (ora italiana)»; conferma «Portare … nel catalogo?
Ognuno diventa una bozza da validare e spenta»; nella scheda «La bozza nasce da
validare e spenta: non entra negli abbinamenti con i clienti finché non la
completi leggendo l'Avviso e la attivi». Il Radar **dice già** che la bozza è
spenta — bene.

➕ Da aggiungere (tooltip "?"):
- **Punteggio X/10** — *«Quanto l'avviso somiglia ai bandi che seguite e alle
  imprese che avete in pancia. Alto = vale la pena guardarlo subito.»*
- **"Scheda pronta" / "Chiedi la scheda al modello"** — *«La scheda è il
  riassunto dell'Avviso estratto dall'AI dalla pagina. Per gli avvisi col
  punteggio alto si genera da sola; per gli altri la chiedi tu.»*
- **Badge stato** (aperto/sospeso/chiuso/prorogato) — già presente il banner
  «La pagina dice che l'avviso è {stato}. Verificalo prima di preparare una
  pratica». Tenerlo.

⚠️ Dalla riunione: manca il **"preferito/attenzionato"** (seguire un avviso
senza metterlo subito a catalogo) e l'**anteprima abbinamento** (quante imprese
in pancia sono compatibili, proiezione progetti finanziabili). Vedi §6.

**Suggerimento a schermo (primo accesso):** «Questa è la coda del mattino.
Apri un avviso per leggerne la scheda; se è roba vostra, "Porta nel catalogo":
diventa una bozza che poi configuri. Qui non si lavora ancora con i clienti.»

### 4.2 Catalogo bandi — `Grants/Programs/Index.vue`, `Show.vue`

**Cosa fa.** L'elenco dei bandi in piattaforma e la loro scheda completa. ✅
Intestazione già chiara: «Capitoli di spesa, intensità e regole di ogni misura.
Tutto ciò che la piattaforma verifica sulle pratiche viene da qui». ✅ Stato
vuoto che spiega la provenienza dal radar. ✅ Nella scheda: «I numeri stanno in
queste righe, non nel codice: modificarli non richiede un rilascio» e «I
documenti marcati "aziendale" si cercano nell'archivio del cliente prima di
chiederglieli di nuovo».

➕/⚠️ Da sistemare:
- **Colonna "Sportello"** (stato bando): tooltip *«Se l'avviso è aperto, in
  arrivo o chiuso. "A sportello" chiude a fondi esauriti, "a scadenza" a una
  data.»*
- ⚠️ Nella scheda, le regole mostrano una riga tecnica `params: … · scope: …`
  **in JSON grezzo** all'operatore (Programs/Show L453-456). Va resa leggibile
  (es. «Soglia: 40% · si applica a: capitoli INN, MKT») o nascosta dietro un
  "dettagli tecnici".
- **"Gruppo soglia" / "Quota min./max."** nella tabella capitoli: senza
  descrizione → vedi glossario §9 e i tooltip in §4.4.

**Suggerimento a schermo:** «Un bando nasce spento e "da validare": non entra
negli abbinamenti finché un amministratore non dichiara di averlo verificato
sull'Avviso. Da "Modifica" imposti capitoli, regole e documenti.»

### 4.3 Configurazione bando — `Grants/Programs/Form.vue`

**Cosa fa.** Il "setting up" del bando: qui imposti una volta tutto ciò che
varrà per ogni cliente agganciato. Schermata più densa, e quella con più dubbi.

✅ Molti testi già presenti e buoni: riquadro «da validare» in testa; «Stato
dello sportello» con nota sugli sportelli che chiudono a fondi esauriti;
«Durata del vincolo» (ottima spiegazione); «Dimensioni d'impresa: nessuna
selezione = nessun limite»; sezione **Rendicontazione** con «"Non letto" non è
"no"…»; **Capitoli** con «il codice identifica il capitolo nel tempo» e «togli
la spunta Attivo invece di eliminare»; **Gruppo soglia** «Capitoli con lo
stesso gruppo vengono sommati dalle regole di quota»; **Regole** «una regola
senza parametro non verifica nulla»; **Documenti** «Le istruzioni che scrivi
qui sono quelle che legge il cliente nella sua area».

➕ Tooltip da aggiungere (campi oggi senza aiuto):
- **Misura o linea** — *«Il sotto-programma dentro cui vive l'avviso (es.
  "MiniPIA"). Se non la conosci, lasciala vuota: non blocca nulla.»*
- **Regime di aiuto** — *«De minimis, esenzione o altro: è nei primi articoli
  dell'Avviso.»*
- **Categorie di bisogno (per l'abbinamento)** — *«Il bisogno che il bando
  soddisfa (macchinari, digitalizzazione, formazione…). Serve a stimare quante
  imprese in pancia potrebbero partecipare.»*
- **Spese pagate in parte** (il campo che "sembrava dire due volte la stessa
  cosa"): micro-aiuto *«Come tratta l'Avviso una spesa pagata solo in parte:
  niente finché non è saldata, oppure la quota già pagata.»*
- **Intensità di aiuto** (manca descrizione di sezione) — *«Quanto finanzia il
  bando, per capitolo e dimensione d'impresa. "Tutti/Tutte" = regola che vale
  sempre.»*
- **Gravità** (regole) — *«Informativa = nota; Avviso = segnalazione gialla;
  Bloccante = impedisce di proseguire.»*
- **Fase / Ambito** (documenti) — vedi §3.

⚠️ **Manca lo stato "Sospeso"**: oggi gli stati sono solo *In arrivo / Aperto /
Chiuso* (`GrantProgramStatus`). In riunione è stato chiesto esplicitamente.
Vedi §6.

**Suggerimento a schermo:** «Stai impostando le regole del bando **una volta
per tutti**: le erediteranno tutte le pratiche. I dati numerici (capitoli,
soglie, regime, territorio) vanno letti dal PDF dell'Avviso, non a memoria.»

### 4.4 Capitoli di spesa — `Grants/ExpenseChapters.vue`

**Cosa fa.** Vista trasversale: «Su cosa si sta spendendo, e dove il pianificato
non si sta trasformando in speso» ✅ (già presente). Non si configura qui: i
capitoli si creano nella scheda bando (§4.3). Qui si **monitora** l'avanzamento.

✅ Ottima nota finale già presente: «lo stesso codice su due bandi diversi è due
cose diverse… "confermato" sono le spese che una persona ha verificato».

⚠️ Le colonne **"Confermato" / "In verifica" / "Atteso dal piano"** non hanno
aiuto a schermo (l'hint è solo in un commento nel codice). Tooltip proposti:
- **Pianificato** — *«Quanto prevede il piano investimenti delle pratiche.»*
- **Confermato** — *«Spese che una persona ha verificato: fanno testo.»*
- **In verifica** — *«Spese caricate ma non ancora controllate.»*
- **Atteso dal piano** — *«Quanto resta da spendere per completare il piano.»*

### 4.5 Pratica — `Grants/Applications/{Index,Show}.vue`, `Dossier/*`, `Expenses/Index.vue`

È il cuore operativo. La pratica = **azienda + bando**; eredita capitoli/regole/
documenti del bando. La barra di navigazione collega: **Piano investimenti ·
Spese e bussola · Dossier di spesa · Rendicontazione · Archivio documenti**.

**Elenco pratiche** (`Applications/Index.vue`) ✅ «Un'azienda può averne più di
una aperta insieme». ⚠️ Placeholder ricerca «Codice, CUP, protocollo»: CUP e
protocollo non spiegati → glossario §9.

**Scheda pratica** (`Applications/Show.vue`):
- ✅ «Il cliente legge: {stato} — {descrizione}» rende visibile cosa vede il
  cliente: ottimo, tenerlo.
- ⚠️ **"Dati della pratica"** usa senza spiegazione: **CUP, CIG, Protocollo,
  "Commessa 4A", "Scadenza SAL", "Rendicontazione finale"**. → glossario §9 e
  tooltip. Nota di flusso (dalla riunione): **CUP/CIG/protocollo si inseriscono
  dopo**, in fase di presentazione, non alla creazione → il form non deve
  pretenderli subito (§6/§7).
- ⚠️ **"Istruttoria"**: metriche **"Peso"** delle attività e **"carico {N%}"**,
  **"{experience} su questo bando"** senza spiegazione. Tooltip:
  - *Peso* — *«Quanto incide quell'attività sul totale del lavoro della pratica
    (serve a calcolare l'avanzamento).»*
  - *Carico* — *«Quanto è già impegnata quella persona sulle pratiche in corso.»*
  - *Esperienza su questo bando* — *«Quante pratiche di questo bando ha già
    seguito: aiuta a scegliere a chi assegnare.»*
- ✅ Documenti: «I documenti aziendali si collegano da soli dall'archivio del
  cliente, se validi»; bottoni "Chiedi al cliente quelli che mancano" e
  "Aggiungi un documento", che chiede *«Per chi vale questo documento?»*: solo
  questa pratica, o tutte quelle del bando dopo l'anteprima. "Non serve per
  questo cliente" toglie un documento da una pratica sola, e si può richiedere
  di nuovo.

**Spese e bussola** (`Expenses/Index.vue`): ✅ testi eccellenti già presenti
(«Nessun piano investimenti vigente: senza il piano la bussola non ha un
riferimento…», «Un preventivo da 70.000 € con una fattura da 20.000 € non è una
voce conclusa», «Una fattura non pagata non si rendiconta, e scoprirlo in sede
di SAL significa rifare il lavoro»). ⚠️ Il termine **"bussola"** e la coppia
**imponibile/ammissibile** non sono spiegati → glossario §9.

**Dossier di spesa** (`Dossier/{Index,Show}.vue`): la cassetta degli attrezzi
della rendicontazione (Acquisti, Da abbinare, Variazioni, Titoli tecnici,
Integrazioni, Riepilogo per l'ente, Import). ✅ Testi guida ottimi su quasi ogni
tab. ⚠️ Termini da spiegare: **CRO/TRN** (verifica pagamenti), **P7M** (fattura
firmata), **liberatoria**, **canone/maxicanone/riscatto** (leasing), **Natura**,
**rendicontabile**, **DDT** → glossario §9.

**Suggerimento a schermo (scheda pratica):** «Questa pratica parte dalle regole
del bando. Lavori per fasi: in Domanda servono i preventivi, le fatture arrivano
dopo (SAL/Rendicontazione), nel "Dossier di spesa". CUP, CIG e protocollo si
mettono quando presenti la domanda, non adesso.»

### 4.6 Area Cliente — `ClientArea/{Home,Documents,Application,Company}.vue`

**Cosa fa.** Ciò che vede il cliente finale. ✅ **Molto curata**: la Home separa
«Serve qualcosa da voi» (ambra) e «Non serve niente da voi» (verde);
"Company.vue" fa partire tutto dalla **visura** con lettura AI opzionale e
consenso esplicito; i documenti sono raggruppati **per fase** con etichetta
leggibile e istruzioni scritte dall'operatore nel bando; le fatture elettroniche
si leggono da sole.

➕/⚠️ Piccoli ritocchi:
- Nella Home, i documenti mostrano «pratica {code}»: il **codice** può non dire
  nulla al cliente → mostrare anche il nome del bando.
- In "La mia azienda" le etichette **REA, ATECO, SDI, PEC, "Capitale sociale"**
  arrivano dal server senza descrizione → aggiungere micro-aiuti (vedi §9,
  colonna "per il cliente").

**Suggerimento a schermo (Home cliente, primo accesso):** «Qui trovate quello
che lo studio vi chiede, pratica per pratica. Quando serve un documento ve lo
segnaliamo in alto in giallo; quando non serve niente, è tutto a posto. Partite
dalla vostra azienda caricando la visura.»

---

## 5. Suggerimenti a schermo (riepilogo)

Brevi, dismissibili, mostrati la **prima volta** che si entra in una schermata
(poi richiamabili da un "?"). Testi completi in §4. In sintesi:

| Schermata | Hint |
|---|---|
| Radar | «È la coda del mattino: guarda, porta a catalogo o scarta. Qui non si lavora coi clienti.» |
| Catalogo | «Un bando nasce spento e da validare. Da "Modifica" imposti capitoli, regole, documenti.» |
| Configurazione bando | «Imposti le regole **una volta per tutti**: dati numerici dal PDF dell'Avviso, non a memoria.» |
| Capitoli di spesa | «Vista di monitoraggio: dove il pianificato non diventa speso. I capitoli si creano nella scheda bando.» |
| Scheda pratica | «Parte dalle regole del bando. Lavori per fasi; CUP/CIG/protocollo si mettono alla presentazione.» |
| Area Cliente | «Trovate ciò che lo studio vi chiede, pratica per pratica. Giallo = serve qualcosa. Partite dalla visura.» |

Implementazione suggerita: un piccolo componente riusabile `HintBanner`
(dismissibile, ricorda "già visto" per utente+schermata), più un'icona "?" che
riapre l'hint. Da valutare in fase di implementazione.

---

## 6. Ambiguità e decisioni da prendere

Emerse in riunione; da decidere prima della microcopy definitiva o del codice.

1. **Stato "Sospeso" del bando.** Oggi solo *In arrivo / Aperto / Chiuso*. Serve
   **Sospeso**, e un check del Radar che riconosca la riapertura (avvisando
   operatore e imprese). → gap funzionale.
2. **Lettura automatica dal PDF.** Territorio, regime, scadenza, capitoli,
   categorie di bisogno: in riunione si è detto che non vanno scritti a mano ma
   **estratti dall'Avviso**. La scheda del Radar già lo fa in parte (campi
   estratti dal modello). Decidere cosa automatizzare subito e cosa resta
   manuale, con avviso quando un dato atteso non si trova.
3. **Categorie di bisogno e tag come elenco chiuso**, non testo a virgola (le
   ~14 categorie da menù).
4. ✅ **Scope alla pratica.** (fatto) Aggiungendo un documento su una pratica, chiedere:
   *«Vale solo per questo cliente o lo porto su tutto il bando (notificando gli
   altri)?»*.
5. ✅ **"Allinea al bando" automatico** (fatto), con anteprima e avviso a scelta.
6. **Anteprima abbinamento sul Radar/Catalogo.** Quante imprese compatibili e
   proiezione progetti finanziabili (il caso "Reti per Taranto").
7. **Preferiti sul Radar**: attenzionare senza mettere a catalogo.
8. **Indice di carico operatore (es. 28%)**: logica da chiarire e
   documentare (vedi tooltip §4.5).
9. **Riga tecnica regole in JSON** (Programs/Show): renderla leggibile o
   nasconderla.
10. **Classificazione documenti via AI**: quando l'AI non è sicura deve chiedere
    conferma umana (notifica), non decidere da sola.

---

## 7. Difetti osservati durante la prova (non sono microcopy)

Da girare a chi sviluppa; separati dai testi.

- **Input numerici** rifiutano decimali/separatori: «1.8 milioni», importi con
  virgola, «180.000». Gestire decimali e separatori.
- **Campo data**: accetta 5 cifre nell'anno (es. «20300»). Limitare a 4.
- **Visibilità lavorazioni assegnate.** Dopo l'assegnazione a un collaboratore,
  questo non vede nulla (né notifiche, né clienti, né progetti). Correggere
  visibilità/accesso su lavorazioni, clienti e progetti assegnati.
- **Notifiche assenti** all'assegnazione di una lavorazione.
- **CUP / CIG / protocollo** non devono essere obbligatori alla creazione
  pratica: si inseriscono in fase di presentazione.
- (collegato §6.10) l'**AI che classifica i documenti dal Drive** deve poter
  chiedere conferma quando non è sicura.

---

## 8. Cosa c'è già (per non duplicare)

La piattaforma **ha già** microcopy diffusa e curata. Esempi (verbatim) per
ricordare di **non riscriverli**, semmai renderli più visibili:

- Radar: «Gli avvisi trovati ogni mattina… si guardano, e si portano nel
  catalogo o si scartano»; «Il primo giro automatico è alle 06:40 (ora
  italiana)».
- Catalogo/scheda bando: «Tutto ciò che la piattaforma verifica sulle pratiche
  viene da qui»; «I numeri stanno in queste righe, non nel codice».
- Capitoli: «lo stesso codice su due bandi diversi è due cose diverse».
- Spese/bussola: «Una fattura non pagata non si rendiconta, e scoprirlo in sede
  di SAL significa rifare il lavoro».
- Dossier: «Conta come pagato solo un pagamento verificato, e si verifica solo
  con il CRO o il TRN».
- Area cliente: «Al momento non ci sono documenti da mandare. Se serve qualcosa
  vi avvisiamo per email e lo trovate qui».

L'enum `GrantPhase` ha già una **descrizione per il cliente** di ogni fase:
riusarla nei tooltip "Fase" e nell'area cliente.

---

## 9. Glossario dei termini di dominio (tooltip pronti)

Il gap più grande e più facile da chiudere. Due versioni dove serve: una per
l'**operatore**, una più semplice per il **cliente**.

| Termine | Tooltip (operatore) | Nota per il cliente (dove compare lato cliente) |
|---|---|---|
| **CUP** | Codice Unico di Progetto: lo assegna l'ente al progetto finanziato; spesso va messo nella causale dei bonifici. | Codice del progetto, lo assegna l'ente: ve lo comunichiamo noi. |
| **CIG** | Codice Identificativo di Gara: serve quando c'è una procedura di gara collegata. | — |
| **SAL** | Stato Avanzamento Lavori: rendicontazione intermedia per chiedere un acconto a lavori in corso. | Richiesta di un acconto mentre i lavori sono in corso. |
| **Protocollo** | Il numero con cui l'ente registra la domanda presentata sul portale. | Numero con cui l'ente ha registrato la vostra domanda. |
| **PEC** | Posta Elettronica Certificata: vale come raccomandata; da qui arrivano le richieste dell'ente. | La vostra email certificata. |
| **SDI** | Codice destinatario per la fatturazione elettronica. | Codice per ricevere le fatture elettroniche. |
| **REA** | Numero di iscrizione al Registro Economico Amministrativo (camera di commercio). | Numero della camera di commercio, è sulla visura. |
| **ATECO** | Codice dell'attività economica dell'impresa. | Codice della vostra attività, è sulla visura. |
| **CRO / TRN** | Riferimenti di un bonifico eseguito: provano il pagamento (una disposizione non basta). | — |
| **P7M** | Fattura elettronica firmata digitalmente (file .xml.p7m). | Le fatture elettroniche firmate: le leggiamo noi. |
| **DDT** | Documento Di Trasporto: prova la consegna di un bene fisico. | — |
| **SCIA** | Segnalazione Certificata di Inizio Attività (un titolo autorizzativo possibile). | — |
| **Capitolo di spesa** | La voce di spesa del bando (es. 001 Immobile): è l'unità su cui si rendiconta; il fornitore può cambiare, il capitolo no. | — |
| **Gruppo soglia** | Etichetta che unisce più capitoli sotto un tetto comune: le regole di quota li sommano. | — |
| **Quota min./max.** | Quanto un capitolo può pesare sul totale del progetto (in %). | — |
| **Bussola** | Il cruscotto della pratica: confronta previsto, confermato e atteso per dirti a che punto sei. | — |
| **Imponibile / Ammissibile** | Imponibile = base della fattura (senza IVA); ammissibile = quanto di quella spesa il bando riconosce. | — |
| **Rendicontabile** | Quanto di un acquisto si può presentare oggi all'ente (pagato e verificato). | — |
| **Liberatoria** | Dichiarazione del fornitore che la fattura è stata pagata e non ci sono compensazioni vietate. | Dichiarazione che chiediamo al vostro fornitore. |
| **Cumulo** | Più agevolazioni sugli stessi costi: il sistema somma e segnala, la valutazione resta all'operatore. | — |
| **Titolo tecnico** | Autorizzazione/permesso necessario a un bene (es. SCIA): suggerito dal piano, diventa requisito quando lo confermi. | — |
| **Commessa 4A** | Il collegamento con la vecchia commessa migrata nel gestionale 4A. | — |

Implementazione suggerita: un componente `Term`/`Tooltip` con una mappa centrale
dei termini, così la definizione è una sola e si riusa ovunque il termine
compaia.
