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

# Variazioni, tolleranze ed effetto incentivazione

> Terza fase del brief (§3 e §4).

## Il vincolo di spesa: quanto il bando lega la spesa al previsto

`grant_programs.spending_constraint` decide una cosa sola, ma pesante: se un
acquisto diverso dal previsto è una **variazione da chiedere** o un fatto
normale.

| Valore | Significato |
|---|---|
| `vincolo_dettaglio_preventivo` | la spesa è legata al **bene** dettagliato nel preventivo presentato. Citati nella riunione: Nidi, TecnoNidi, Resto al Sud |
| `vincolo_categoria` | dentro la stessa **categoria** si può variare. Citato: MiniPIA |
| `altro` | regole proprie, descritte a parole |

Il default è il **più restrittivo**, e `altro` si comporta come lui: se il dato
non è stato inserito, la piattaforma chiede una variazione che forse non
serviva, invece di tacere su una che serviva. Sbagliare nel verso permissivo fa
perdere la spesa in rendicontazione.

**Spostare importi fra capitoli diversi richiede sempre una richiesta**, in
qualunque tipo di bando: cambia le quote su cui l'ente ha deliberato.

## Il simulatore «cosa succede se»

Riproduce il caso della riunione: 180.000 previsti di scaffalature, 170.000
spesi, 10.000 da destinare a vetrate divisorie — che rientrano nelle opere
murarie, categoria che il bando limita al 20% del totale.

**Non salva niente.** È una domanda, non una decisione: trasformarla in una
modifica del piano cambierebbe il riferimento del controllo su una simulazione.

Quattro risposte e una proposta:

1. **le quote prima e dopo**, e quali regole del bando si violerebbero;
2. la destinazione è **ammissibile**? (dal censimento);
3. serve una **richiesta formale**? (dal vincolo di spesa);
4. nascono **titoli tecnici**? (dalla sottocategoria di destinazione);
5. le **alternative con capienza**, se qualcosa non va.

### Solo le violazioni nuove

Il simulatore confronta prima e dopo e segnala le regole che passano **da
rispettate a violate**. Un bando già fuori regola prima dello spostamento
resterebbe fuori regola comunque, e attribuire quella violazione alla
variazione farebbe scartare una proposta innocente — oppure, peggio, farebbe
cercare la causa nel posto sbagliato.

Una regola **non valutabile** (manca il suo parametro nel catalogo del bando)
non conta come violata: non si sa, e il valutatore la segnala per conto suo.
Contarla qui farebbe scartare variazioni per un buco nel catalogo.

### Le alternative solo quando servono

Proporle sempre trasformerebbe un «si può fare» in una scelta fra opzioni, e
chi legge si convincerebbe di dover decidere qualcosa.

«Vuota nel piano» è un'informazione, non un merito: una categoria vuota ha
capienza per definizione, ma può essere vuota perché quel bene non serve
all'azienda. La proposta resta un consiglio da verificare.

## Le richieste di variazione

`bozza` → `in_valutazione_interna` → `inviata` → `approvata` | `respinta`

**Prima dell'approvazione non modificano nulla.** Una richiesta che cambiasse
il piano in attesa di risposta darebbe un piano che non è né quello presentato
né quello approvato: in istruttoria non si saprebbe più quale si sta
rendicontando.

Gli stati **non si saltano**: «approvata» senza essere mai stata inviata sarebbe
una variazione che l'ente non ha mai visto, e il piano cambierebbe su
un'autorizzazione che non esiste.

L'approvazione genera una **nuova versione** del piano, legata alla richiesta
che l'ha autorizzata: senza quel legame, fra un anno nessuno sa perché il piano
è cambiato — e il «perché» è la prima domanda di qualunque controllo.
L'operazione è **idempotente**: una seconda approvazione non genera una seconda
versione, altrimenti la pratica avrebbe due piani «correnti» a un secondo di
distanza.

Le proposte che arrivano **dall'azienda** (`origin = cliente`) si distinguono:
una domanda del cliente non deve risultare una decisione dello studio.

## Le tolleranze

`tolerance_rules`, per categoria o sottocategoria, con **override per bando**.

«Entro 100 euro è irrilevante» è l'esempio della riunione, **non una norma**:
dove non c'è una riga, ogni scostamento è rilevante. Una soglia inventata fa
passare in silenzio differenze che nessuno ha accettato; una soglia mancante fa
comparire un avviso in più, che si chiude in dieci secondi guardando i due
numeri.

**La riga più specifica vince**, per punteggio: bando + sottocategoria → bando →
sottocategoria → categoria → riga generale. Senza un ordine, la tolleranza
applicata dipenderebbe da quale riga il database restituisce prima, e
cambierebbe senza che nessuno abbia cambiato niente.

`entrambi` significa che **basta una delle due** soglie: è la lettura che la
riunione ha dato dell'esempio. L'altra — servono entrambe — renderebbe la
percentuale inutile su importi piccoli.

## Effetto incentivazione

Il **preventivo** può essere datato prima della domanda: è un'offerta del
fornitore, non un impegno dell'impresa. **Accettazione, conferma d'ordine,
contratto, fatture, DDT e pagamenti no.**

### Tre esiti, non due

| Esito | Significato | Blocca «completo»? |
|---|---|---|
| nessun problema | tutte le date sono successive | no |
| data anteriore o **mancante** | possibile perdita dell'effetto incentivazione | **sì** |
| **controllo non eseguito** | manca la data della domanda | **no** |

Una data **mancante** è un problema, non un'assenza di problema: senza data non
si può dire che il documento sia successivo, e trattarla come «va bene»
sposterebbe il rischio sull'operatore che non ha compilato un campo.

Un controllo **non eseguito** non è «a posto» — e lo dice — ma non blocca:
pretendere quello che non si è potuto verificare fermerebbe ogni dossier di
ogni pratica non ancora presentata, cioè esattamente quelle su cui si sta
lavorando. Resta nell'elenco di «cosa manca», che è dove serve che si veda.

### Blocca il dossier, non la pratica

La domanda si può ancora presentare; il dossier non si dichiara chiuso finché
qualcuno non ha guardato quelle date. Il verdetto lo dà una persona: una data
anteriore può avere una spiegazione, e bloccare automaticamente su un sospetto
fermerebbe lavoro legittimo — ma tacere lascerebbe presentare una domanda che
l'ente respinge.

**Le date estratte dall'AI non valgono** in questo controllo finché una persona
non le ha confermate: un controllo normativo deciso su un dato letto da
un'immagine è un controllo che non esiste.

### [CHIEDERE] l'evento di riferimento

Il brief prevede che l'evento sia configurabile per bando (presentazione della
domanda, o altro). Finché la decisione non c'è si usa la presentazione — che è
il caso di tutti i bandi citati nella riunione — e non si è creata una
configurazione vuota con l'aria di una funzione.

---

# Abbinamento progetto / documenti

> Quarta fase del brief (§5).

## Il riferimento è la voce prevista nel progetto

Ogni documento si confronta con quella: contratto, fatture, pagamenti.
L'abbinamento atteso è uno a uno, e qualsiasi discordanza produce un avviso.
Non si dà per scontato che un documento si classifichi da se.

**Senza voce di piano il confronto non si fa, e lo dice**: dire «tutto
corrisponde» significherebbe confrontare un documento con se stesso.

## Quattro esiti, e due assenze diverse

| Esito | Significato |
|---|---|
| `corrispondente` | gli importi coincidono |
| `entro_tolleranza` | differenza che si e deciso di accettare, **con il suo numero** |
| `scostamento_rilevante` | da guardare |
| `mancante` | il confronto si potrebbe fare e il documento non c'è |
| `non_confrontabile` | il termine di confronto non esiste: non c'è niente da fare |

Le ultime due sono assenze diverse e confonderle costa attenzione: mettere
`non_confrontabile` fra le cose da sistemare farebbe sembrare problematico ogni
acquisto a cui manca un dato che nessuno ha mai inserito nel piano.

**«Entro tolleranza» non è «uguale»**: resta leggibile, con la differenza in
euro e la regola che l'ha accettata.

## Due confronti che di proposito non sono automatici

**Il fornitore diverso è informativo**, non un errore: cambiare fornitore a
parità di bene è normale e in molti bandi non richiede niente. Trattarlo come
scostamento rilevante riempirebbe la pagina di allarmi su fatti regolari, e
dopo il terzo nessuno guarderebbe piu nemmeno quelli veri.

**Il confronto fra descrizioni lo fa una persona.** «Scaffalatura metallica 5
ripiani» e «scaffali magazzino» sono lo stesso bene; «server» e «servizio» si
somigliano e non lo sono. Qualunque soglia di somiglianza produrrebbe sia falsi
allarmi sia silenzi, e di una classificazione sbagliata nessuno saprebbe il
perché.

## Le righe di fattura: classificare e imputare sono due cose

**Classificare** = che cosa è questo bene (sottocategoria della tassonomia).
**Imputare** = su quale voce di piano va, e per quanto.

Tenerle insieme obbligherebbe a inventare una voce di piano per poter
classificare una riga.

### La ripartizione

Una riga può essere divisa su piu voci: 10.000 euro di impianto su due voci da
6.000 e 4.000. Senza una tabella di imputazioni quella ripartizione non si
potrebbe esprimere, e si finirebbe per **spezzare la riga della fattura** —
falsificando il documento per far quadrare il sistema.

Ripartire di nuovo **sostituisce** le imputazioni precedenti: se si sommassero,
il secondo salvataggio sfonderebbe il totale e l'operatore vedrebbe un errore
su una ripartizione scritta giusta.

### Il resto non imputato resta visibile

Azzerarlo d'ufficio, o ripartirlo in proporzione, produrrebbe un totale che
quadra su numeri che nessuno ha scelto — e l'ente leggerebbe quei numeri come
una dichiarazione dell'impresa.

Si dichiara anche lo **scarto fra la somma delle righe e l'imponibile di
testata** (una riga non letta, uno sconto a piè di fattura): scegliere in
silenzio uno dei due numeri significherebbe rendicontare un importo che non sta
sul documento.

Una fattura **senza righe** non è «quadrata»: l'imponibile esiste e non è stato
assegnato a nessuna voce.

## Vale solo da confermato

Una proposta — dell'AI, di chi ha caricato il documento, del riconoscimento a
parole chiave — **non imputa niente**. Se imputasse, la responsabilità della
rendicontazione finirebbe su un modello.

La conferma è l'unico punto in cui un abbinamento diventa valido, e porta un
nome e una data: un abbinamento senza autore non si può ricondurre a nessuna
decisione, e in un controllo è la prima cosa che si chiede.

La quadratura si verifica **alla conferma**, non alla proposta: due ipotesi
sulla stessa riga sono normali, ed è confermandole che si decide.

## La coda «da abbinare», con il motivo

Tre casi, e il motivo cambia il lavoro:

| Motivo | Come si risolve |
|---|---|
| nessuna proposta | guardandola |
| **proposte in disaccordo** | scegliendo |
| confidenza bassa | controllando il documento |

Il secondo è quello che il brief chiede di non perdere: una proposta dell'AI e
una classificazione di chi ha caricato che non coincidono. Scegliere una delle
due in automatico significherebbe decidere nel punto in cui si sa di non
sapere.

Una proposta **senza confidenza dichiarata** conta come bassa: l'assenza di un
dato non è un dato buono.

## Le statistiche, per decidere dopo la prova

Proposte, confermate, per origine. Senza numeri la decisione se tenere la
classificazione del cliente si prenderebbe sull'impressione dell'ultimo caso
andato male.

**La percentuale non si pubblica sotto le 20 proposte**: «il 100% accettate» su
due proposte è vero e non significa niente, e pubblicarlo farebbe tenere una
funzione su due casi.

## L'interruttore della classificazione del cliente

`FIANCA_CLIENT_CLASSIFICATION_ENABLED`, **spento**. È un'ipotesi da provare sul
campo, non un requisito: accenderla per impostazione predefinita
significherebbe mandare in produzione una funzione che la riunione ha deciso di
sperimentare.

---

# Rendicontazione tecnica: titoli abilitativi

> Sesta fase del brief (§7).

## Non sono tutti richiesti per ogni progetto

SCIA, permesso di costruire, agibilità, certificato di prevenzione incendi:
dipendono dall'intervento. Un catalogo che li aprisse tutti su ogni pratica
produrrebbe una checklist piena di voci «non necessario», e una checklist così
si chiude senza leggerla.

## I requisiti nascono in due modi, e nessuno dei due decide

**Dichiarati in domanda**: alla creazione della pratica si indica quali titoli
l'investimento prevede.

**Suggeriti dalla tassonomia**: una tettoia o delle vetrate divisorie *possono*
richiedere una SCIA, e la sottocategoria lo dichiara. Quando una di quelle voci
entra nel piano - attraverso un acquisto che la classifica - nasce un
**suggerimento**.

Il suggerimento resta tale finché una persona non lo conferma. Le stesse
vetrate possono stare in edilizia libera: un requisito aperto da sé
produrrebbe pratiche edilizie su interventi che non le richiedono.

**I suggerimenti si contano a parte dai requisiti**: sommarli farebbe sembrare
in ritardo una pratica che non ha ancora niente da chiedere.

### Senza sottocategoria non si suggerisce niente

Il piano porta il capitolo del bando, non la sottocategoria della tassonomia:
quella si conosce dagli **acquisti** collegati alla voce. Dedurre il titolo dal
nome della voce produrrebbe titoli su parole somiglianti.

### Un titolo dichiarato «non necessario» non si riapre

Rieseguire i suggerimenti e idempotente, e non tocca gli stati: riaprire un
titolo chiuso cancellerebbe una decisione presa, e la decisione tornerebbe da
chiudere ogni volta che il piano cambia.

## Lo stato «presentato» esiste per i titoli lunghi

`suggerito` → `non_avviato` → `in_preparazione` → **`presentato`** →
`ottenuto` | `non_necessario`

L'agibilità dipende da un ufficio esterno. Caricare la **protocollazione** e
proseguire con il resto del dossier è il comportamento giusto — ed è il caso di
Ostuni citato nella riunione. Senza quello stato intermedio il dossier
resterebbe fermo, e il lavoro che si può fare non si farebbe.

**«Presentato» pretende il protocollo.** Senza protocollazione è
un'affermazione senza prova, e il dossier proseguirebbe su una parola.

**«Non necessario» pretende un motivo.** «Non serve» senza spiegazione, fra un
anno, non si distingue da una dimenticanza — e in istruttoria è la stessa cosa.

## L'avvio in deroga si registra, non si decide

La riunione **non ha definito una regola comune** sull'avvio dell'attività
senza agibilità. Qui non c'è nessuna logica: c'è un campo con tre valori
(`attendere`, `procedere_in_deroga`, `da_decidere`), la nota, chi ha deciso e
quando.

Una regola inventata su una materia che va valutata caso per caso
autorizzerebbe un avvio che nessuno ha autorizzato.

**Procedere in deroga pretende una nota**; attendere no. La prima è la
decisione che espone l'impresa: senza il ragionamento scritto, fra sei mesi
nessuno sa su che base si è partiti. La seconda è la scelta prudente, e
pretendere una giustificazione per la prudenza è burocrazia.

## La checklist tecnica è separata da quella finanziaria

E in Area Cliente i titoli si spiegano in **linguaggio semplice**: «SCIA» non
vuol dire niente a chi non fa questo lavoro, e un elenco di sigle si traduce in
una telefonata per ogni riga.

Dove la spiegazione semplice manca si usa il nome tecnico e **non si inventa
una parafrasi**: una spiegazione sbagliata di un titolo abilitativo e peggio di
una sigla da chiedere.

**«Nessun titolo registrato» non è «nessun titolo serve»**: per l'edilizia
libera non serve, per altri interventi sì, e la differenza non la sa il
sistema. Il messaggio lo dice invece di rassicurare.

## I giorni tipici non sono una promessa

Il seeder porta sei tipi di titolo con i giorni tipici: dipendono dal Comune,
dal periodo, dalla completezza della pratica. Servono a pianificare — un valore
assente farebbe programmare l'investimento senza tenerne conto — ma un numero
preso per una promessa farebbe programmare su un tempo che non è quello. Per
questo il campo si chiama «tipici».

## Un difetto trovato qui

Gli elenchi della tassonomia si separavano anche sulla **virgola**: «SCIA
(possibile, da valutare sull'intervento)» diventava due titoli, «SCIA
(possibile» e «da valutare sull'intervento)». La pratica si sarebbe ritrovata
un requisito tecnico con un nome tronco che nessuno avrebbe capito da dove
venisse. Ora il separatore è il solo punto e virgola, che è quello che le
istruzioni del foglio chiedono.

---

# Richieste d'integrazione dalla Regione

> Settima fase del brief (§8).

## Il problema vero non è il software

La PEC arriva **al cliente**, non allo studio, e il termine decorre da quel
momento. Il tempo fra l'arrivo e il momento in cui lo studio lo sa è tempo
tolto alla risposta, e **non lo si recupera lavorando più in fretta**.

Quello che il codice può fare:

- il pulsante in Area Cliente che la carica subito e notifica il personale;
- la data di **ricezione** distinta da quella di registrazione: il termine
  decorre da quando l'ente ha scritto, e usare la data di registrazione
  accorcerebbe il termine reale senza dirlo;
- `origin`, che registra da dove è entrata. Se arrivano quasi tutte dal cliente
  a giorni di distanza, il problema non è la piattaforma né chi la usa: è che
  l'ente scrive a un indirizzo che nessuno guarda in giornata — e il numero lo
  dice.

## Il termine si propone, non si calcola

`due_date` si scrive a mano leggendo la PEC. Quando il bando dichiara un
termine standard (`integration_response_days`) lo si **propone**.

Un termine calcolato sbagliato è peggio di un termine assente: fa organizzare
il lavoro su una data che l'ente non riconosce.

**Senza termine, i giorni restanti sono `null`, non zero.** Zero
significherebbe «scade oggi» e farebbe comparire la richiesta in cima
all'elenco delle urgenze; `null` dice che non sappiamo la scadenza, che è una
cosa diversa e va risolta leggendo la PEC.

Ma l'avviso arriva **comunque**: una richiesta di cui non sappiamo la scadenza
è *più* rischiosa di una con il termine fra un mese, perché il termine c'è lo
stesso — sta nella PEC che nessuno ha letto fino in fondo.

## Gli elementi richiesti sono righe, non un testo

Una richiesta chiede tre, cinque, dieci cose diverse, e alcune le deve fornire
l'**impresa**, altre lo **studio**, altre un **terzo** (il tecnico, la banca).

Tenerle in un campo di testo significa non poter dire **che cosa manca e a
chi** — e quello che manca all'impresa è esattamente ciò che l'Area Cliente
deve mostrarle. Senza il filtro, il cliente vedrebbe anche le righe che non lo
riguardano e chiederebbe conto di cose che non può fare.

### Lo stato segue gli elementi, con una distinzione

| Situazione | Stato |
|---|---|
| manca solo roba dell'impresa | `in_attesa_cliente` |
| manca anche roba dello studio | `in_lavorazione` |
| non manca niente | `pronta` |

Dire «in attesa dell'impresa» mentre c'è del lavoro da fare qui scaricherebbe
l'attesa sul cliente, che lo scoprirebbe **sollecitato per un ritardo non suo**.

`non_applicabile` conta come chiuso — è una risposta, non un buco — ma
**pretende il motivo**: senza spiegazione, in una risposta all'ente, è la riga
su cui verrà chiesto conto.

Un elemento marcato «fornito» **senza documento** si distingue: può essere
giusto, alcune integrazioni si evadono con una dichiarazione nel portale, ma in
un controllo quella con il file si dimostra e l'altra no.

## Non si invia con elementi da fornire

La piattaforma non manda niente all'ente: la risposta sul portale regionale
resta un'attività manuale, e automatizzarla richiederebbe le credenziali del
portale dentro la piattaforma.

Ma marcarla «inviata» mentre manca un documento farebbe chiudere la pratica su
una risposta incompleta — e l'incompletezza la contesterebbe l'ente. Dopo
l'invio lo stato **non si ricalcola**: dipende da un atto esterno, e un elemento
aggiunto dopo non riapre la richiesta.

## Le soglie dell'avviso sono più strette

10, 5, 2 giorni — non 90, 60, 30 come per i pagamenti. Il termine di una
richiesta d'integrazione è di giorni, non di mesi, e un preavviso di 30 giorni
su un termine di 15 non arriverebbe mai.

Al cliente si scrive **solo se manca qualcosa di suo**: un sollecito su un
ritardo non suo lo manda a cercare una cosa che non ha.

---

# Gli output: riepilogo per l'ente e liberatorie

> Ottava fase del brief (§9).

## Nel riepilogo entrano solo gli acquisti completi

Gli altri vanno in un **foglio separato**, con il motivo per cui non ci sono.

Non tutti insieme con una colonna «stato»: un riepilogo che contiene righe non
rendicontabili è un riepilogo che l'ente **scarta**, e lo scarto arriva su tutta
la rendicontazione, non su quella riga. Il foglio separato dice la stessa cosa
senza metterla nel documento che si invia.

### Il motivo, non lo stato

«Documentazione in corso» non dice che fare. «Restano 470.000 € da fatturare»
sì. Il foglio «Da completare» serve a **chiudere** i dossier, non a contarli:
senza il motivo sarebbe un elenco da riaprire uno per uno.

### Una riga per fattura, non per acquisto

L'ente chiede il dettaglio dei documenti: un acquisto con acconto e saldo sono
due fatture e due bonifici, e accorparli su una riga nasconderebbe proprio i
numeri che l'ente confronta con i propri.

Le date e i CRO di **tutti** i bonifici della fattura, separati: una fattura
pagata in tre volte ha tre riferimenti, e scriverne uno solo renderebbe il resto
non verificabile.

### L'anteprima, prima di generare

Dice quanti acquisti restano fuori **e quanto valgono in euro**: è il numero che
fa decidere se inviare adesso o aspettare. Due acquisti fuori su venti non sono
un problema; due acquisti fuori che valgono metà dell'investimento sì.

### «Rendicontato» si marca dopo l'invio

Un foglio generato e non inviato non ha rendicontato niente: marcarlo
renderebbe quegli acquisti non più disponibili per il riepilogo vero.

## La liberatoria del fornitore

### Due documenti, e non si confondono

Il **facsimile** lo manda lo studio; la **liberatoria firmata** torna dal
fornitore. Se il documento che arriva è lo stesso che abbiamo mandato, il
servizio lo rifiuta: il dossier risulterebbe completo con un documento scritto
da noi.

### Il facsimile dichiara che cosa manca

Un facsimile con i campi vuoti è peggio di nessun facsimile: il fornitore lo
firma così com'è, e la liberatoria torna con «importo ______» — che non dimostra
niente e va rifatta.

Manca il fornitore? Non c'è nessuna fattura? Le fatture non hanno pagamenti
registrati — e la liberatoria dichiara di aver **incassato**? Si dice prima.

### Il link di caricamento monouso

Il fornitore non è un utente della piattaforma e non deve diventarlo: un'utenza
in più è una cosa da creare, disattivare e ricordare, per una persona che carica
un file una volta nella vita.

Il token apre **una sola pagina** — quel caricamento — e **non** mostra la
pratica, né l'importo del contributo, né gli altri documenti: il fornitore ha
diritto di sapere che gli si chiede una liberatoria su una sua fattura, non
quanto l'impresa prende di agevolazione.

**Si chiude al primo uso.** Un link che resta valido dopo l'uso gira nelle email
del fornitore per mesi, e un indirizzo email non è un posto sicuro. Un link
nuovo riapre il caricamento, per il caso «il fornitore ha caricato il file
sbagliato»: senza, il secondo link resterebbe chiuso dall'uso del primo e
nessuno capirebbe perché.

**Il motivo per cui un link non funziona si dice.** «Pagina non trovata»
manderebbe il fornitore a scrivere all'impresa, che scrive allo studio, che
rigenera il link: tre casi distinti — non generato, già usato, scaduto — e
dirlo risparmia due passaggi.

### L'obbligatorietà ha tre esiti

| Valore sul bando | Effetto |
|---|---|
| `true` | il bando la pretende |
| `false` | non la pretende, resta buona prassi |
| **`null`** | nessuno ha letto l'Avviso: consigliata, **non blocca** |

Un `true` predefinito bloccherebbe il completamento di acquisti che il bando
considera a posto; un `false` affermerebbe che non serve, su una regola non
verificata.

## Che cosa manca di questa fase

**Il facsimile in DOCX con i segnaposto.** Il brief chiede un modello DOCX; il
servizio prepara i **dati** e il testo del modello per bando, e la generazione
passerebbe dal servizio documenti con la carta intestata, che produce PDF.
Generare DOCX richiede una dipendenza nuova (PhpWord), e l'installazione in
questa sessione è stata negata: serve il via libera.

**L'invio email al fornitore** usa l'infrastruttura di notifica esistente e non
è ancora cucito: il servizio registra `sent_at` e l'indirizzo, la pagina e il
mittente restano da fare. [CHIEDERE] chi spedisce, lo studio o l'impresa.

**Le colonne configurabili per bando** (§9.1): finché non c'è un modello
regionale vero da seguire, un sistema di colonne configurabili resterebbe una
configurazione vuota con l'aria di una funzione. Le colonne attuali sono quelle
minime elencate nella riunione.

---

# Firme e timbri: gli usi autorizzati (27/11/2026)

**Il 27/11/2026 il committente ha confermato per iscritto, in sessione, che il
parere legale è arrivato e autorizza due usi:**

1. **conservare** in piattaforma timbro e firma grafica del cliente;
2. **apporli a moduli generati dalla piattaforma**, da parte di un operatore con
   un permesso dedicato, con conferma esplicita e registro di ogni uso, in base
   a una delega in vigore.

Restano **esclusi**, e il codice li rifiuta: la firma digitale (nessuna colonna
per PIN, OTP, password o credenziali, e un test lo verifica), l'applicazione
automatica o in blocco, l'uso su documenti non generati dalla piattaforma.

## Come è fatto

- **Conservazione.** Immagine PNG o JPEG (tipo reale, max 2 MB), scritta sul
  disco **cifrata** con la chiave dell'applicazione; in tabella solo il percorso
  del file cifrato e l'impronta dell'originale, mai l'immagine. Un tipo ha un
  solo esemplare attivo: il nuovo revoca il vecchio, che resta per gli usi
  passati. Nessun indirizzo pubblico: l'immagine esce solo decifrata in memoria,
  e ogni lettura si registra.
- **Il cliente non la rivede.** Dall'Area Cliente la carica e la revoca; vede
  «caricato il…», non l'immagine. Il modulo firmato **non compare** nel suo
  archivio e non si scarica da lì: dentro c'è l'immagine, e da un PDF si estrae.
- **Il permesso dedicato** `signature.use`: un flag sull'utente, dato
  dall'amministrazione con un atto a sé registrato, solo a personale interno.
  `Gate::before` lo esclude: **nemmeno l'admin lo ha per ruolo**.
- **La delega.** Deve essere dell'impresa, in vigore (non revocata, con l'atto
  firmato, dentro le date), dire **esplicitamente** che autorizza timbro e firma
  (`covers_signature_use`: non si deduce dal testo) e nominare proprio
  l'operatore che applica.
- **L'applicazione.** Dalla pagina «Deleghe, timbri e firme» dell'azienda:
  pratica, modulo (oggi il piano degli investimenti su carta intestata), delega,
  timbro e/o firma, conferma. Il modulo riporta chi ha apposto, quando e in base
  a quale delega. Ogni uso è una riga di `signature_usages`, che non si cancella.
- **Mai all'AI**: l'archivio non è un documento dell'impresa, e nessun percorso
  verso il modello lo legge.

**Il registro delle deleghe** ha ora la sua pagina (fino a oggi esisteva solo il
modello).

---

# Deleghe, firme e timbri — la fase 9 (storico)

> Quello che segue descrive la fase 9, quando il modulo era bloccato. Resta per
> spiegare le scelte; dal 27/11/2026 vale la sezione qui sopra.


> Nona fase del brief (§10). Il brief la dichiara **bloccata fino al parere
> legale**, e questa fase costruisce **solo** le tre cose che autorizza.

## Perché è bloccata

Nella riunione è emersa l'ipotesi di caricare in piattaforma **firma e timbro**
del cliente. La consulente ha segnalato i rischi, ed è stato deciso di sentire
un legale e di predisporre un mandato per l'uso di timbro, firma e firma
digitale, con la parte sul trattamento dei dati personali.

**L'uso di firme e timbri non si implementa** finché Francesco non conferma per
iscritto che il parere legale è arrivato e quali usi autorizza.

## Cosa c'è, e cosa non c'è

C'è il **registro delle deleghe** — chi autorizza chi, a fare cosa, entro quali
limiti, con quale documento firmato e fino a quando. Serve adesso: i mandati
esistono già su carta, e averli in un posto solo con le loro scadenze è utile a
prescindere dal parere.

**Non c'è nessuna tabella per immagini di firma o timbro**, e nessun modo di
applicarle a un documento. C'è un test che lo verifica: se un giorno qualcuno
aggiungesse una tabella `signatures` o `stamps`, quel test fallirebbe — e la
discussione si riaprirebbe **prima** del codice, invece che dopo.

L'interruttore `FIANCA_SIGNATURE_MODULE_ENABLED` accende solo la pagina del
registro, e resta **spento**: una pagina «Deleghe e mandati» visibile suggerisce
che la piattaforma gestisca le firme, e qualcuno ci caricherebbe un timbro
aspettandosi che serva a qualcosa. Il parere legale arriverebbe su una funzione
già in uso.

### Non si chiama `mandates`

`mandates` esiste già ed è un'altra cosa: il **mandato professionale**, cioè
l'incarico con cui lo studio viene pagato. Il registro delle deleghe si chiama
`delegations` — dare lo stesso nome a due cose diverse sarebbe il modo di
cercare un giorno le condizioni economiche in mezzo alle procure.

## Le regole di sicurezza, scritte perché non si perdano

Nessuna è implementabile oggi — la funzione non c'è — ma stanno nella
migrazione e qui, perché il giorno in cui si implementa non vengano riscoperte
da zero:

1. dopo il caricamento, i dati di firma e timbro **non sono più visibili né
   scaricabili dal cliente**, e sono accessibili solo al personale interno con
   un **permesso dedicato** — non a tutti gli editor;
2. immagini **cifrate a riposo**, mai servite da URL pubblici, **mai inviate
   all'AI**;
3. **nessuna applicazione automatica**: ogni uso su un documento è un'azione
   esplicita, con conferma, registrata (chi, quando, su quale documento, in base
   a quale mandato);
4. la piattaforma **non conserva mai** PIN, OTP, password o credenziali di firma
   digitale o remota. La firma digitale resta nelle mani del titolare.

**[CHIEDERE al legale]** se l'impresa debba poter vedere almeno il *registro
degli utilizzi*, anche se non vede più l'immagine.

## Una delega in vigore pretende tre cose

Non revocata, **documentata** da un atto firmato, e dentro le date.
Accontentarsi di due su tre è il modo di usare una delega scaduta perché «il
documento c'è».

Senza documento firmato è un **appunto**: agire su di essa significherebbe
agire su un'autorizzazione che esiste solo nel database.

E il motivo per cui non è utilizzabile si **dice**: «revocata il 3 marzo» si
risolve con una delega nuova, «manca il mandato firmato» caricandolo, «scade fra
due giorni» prima che sia tardi. Un booleano non basta a chi deve rimediare.

I **limiti** restano testo e non caselle: un mandato è un documento scritto, e
ridurlo a opzioni selezionate farebbe perdere le condizioni — «previa
autorizzazione scritta per ogni invio» — che sono la parte che conta.

## I documenti firmati digitalmente

Si riconoscono: **CAdES** (`.p7m`, sbustato con OpenSSL) e **PAdES** (il PDF
firmato, riconosciuto dalla struttura).

### Dice «firmato da X», non «firma valida»

«Firma valida» è un'affermazione legale: una verifica vera richiede la catena
dei certificati, le liste di revoca, il controllo temporale. Produrla da
un'ispezione del file significherebbe dichiarare valido anche un certificato
**revocato o scaduto**.

Le date che si leggono sono quelle del **certificato**, non della firma: un
certificato valido oggi non dice che lo fosse al momento della firma, e
chiamarla «data della firma» sarebbe un'affermazione falsa su un documento che
potrebbe essere di tre anni fa.

### «Non si può dire» non è «non firmato»

Senza OpenSSL, su un file illeggibile, su una busta malformata: la risposta è
`null`, non `false`. Dire che un documento firmato non lo è farebbe **rifiutare
un documento valido**, e chi chiama deve poter distinguere «non firmato» da «non
si è potuto guardare» — nel secondo caso qualcuno deve aprirlo.

E «non firmato» **non è un difetto**: la maggior parte dei documenti non deve
essere firmata, e dirlo come un problema produrrebbe un avviso su ogni fattura.

---

# Aggiunte del 27/11/2026

## Le pagine del dossier

«Dossier di spesa», dalla scheda della pratica, con cinque schede: acquisti,
da abbinare, titoli tecnici, integrazioni, riepilogo per l'ente. La scheda di
un acquisto ha la vista affiancata progetto ↔ contratto ↔ fatture ↔ pagamenti,
la checklist, i documenti con il loro ruolo, i pagamenti con verifica e
rifiuto, il piano canoni. Le pagine **non calcolano niente**: stati, motivi e
importi arrivano dai servizi, e il messaggio d'errore del servizio arriva
intero. Imputazioni, pagamenti ed elementi d'integrazione non hanno la pratica
nell'URL: l'appartenenza si controlla oggetto per oggetto, con un 404.

## L'Area Cliente

Per ogni acquisto, che cosa manca in linguaggio semplice («Manca la contabile
del bonifico eseguito per la fattura n. 12»); i pagamenti da fare con importo e
termine; le richieste dell'ente con i soli elementi dell'impresa; i titoli
tecnici confermati. E due segnalazioni: **«Ho ricevuto una PEC»** (apre la
richiesta con la data di arrivo, avvisa lo studio) e **«Posso cambiare questo
acquisto?»** (il simulatore gira, ma il suo esito va allo studio: al cliente
arriva «vi rispondiamo noi»).

## Conta come pagato solo il verificato

`Procurement::paidAmount()` sommava ogni pagamento registrato, anche senza CRO
e anche respinto: un acquisto risultava completo, ed entrava nel riepilogo,
su un bonifico che nessuno aveva visto. Ora conta solo il verificato.
**[CHIEDERE]** se il confronto vada fatto con l'imponibile o con il totale
(vedi le domande aperte, A5-bis).

## La perizia giurata da collegate

Un passo della checklist che compare **solo quando serve**: se la partita IVA
del fornitore è quella di un'impresa dell'impresa unica del cliente, il passo
è obbligatorio (salvo che il bando dica di no). Se il gruppo non è ricostruito
per intero, il passo è facoltativo e lo dice: tacere sarebbe dichiarare «non
collegato» su un gruppo di cui manca un pezzo. Su un acquisto da terzi non
compare affatto. La perizia non conta per l'effetto incentivazione: è una stima
del valore, non un impegno di spesa.

## La liberatoria, dalla pagina dell'acquisto

Si apre, si scarica il **facsimile in PDF** con la carta intestata, oppure si
manda al fornitore con il **link monouso** per rimandarla firmata. Il facsimile
dice in testa che è un facsimile (scambiato per la liberatoria vera, farebbe
sembrare completo il dossier con un documento preparato da noi), e non elenca
i bonifici respinti: la liberatoria dichiara di aver incassato. Se il bando ha
un modello proprio vince quello.

La liberatoria risulta «inviata» **solo se l'email è partita**. Il link
pubblico mostra solo a chi è rivolto (impresa e acquisto, niente importi), si
usa una volta e quando non va dice perché. Il token non arriva mai alla pagina
dello studio. Il file caricato dal fornitore ha un'origine sua
(`supplier_link`): il fornitore non ha un utente, e l'autore registrato è chi
ha aperto la liberatoria.

## La soglia d'investimento sui requisiti

Un requisito documentale del bando può avere una soglia
(`min_investment_amount`), come la dichiarazione DNSH: sotto non si chiede,
sopra si chiede con il motivo, e **senza investimento noto si chiede in via
prudenziale**. Nessun valore di partenza: la soglia è un dato dell'Avviso.

## L'oscuramento dell'estratto conto, nel browser (§6.4)

Nell'Area Cliente, scegliendo «Estratto conto», al posto del campo file compare
lo strumento: l'impresa apre il PDF della banca, copre in nero i movimenti che
non c'entrano ed evidenzia quello del pagamento. Il PDF che si carica è
**nuovo, fatto solo delle immagini delle pagine** con i rettangoli già sopra:
nessun font, nessun testo, niente da selezionare sotto il nero. L'originale
non lascia il browser. Il server ricontrolla comunque (RedactionGuard).

Il generatore del PDF è `resources/js/lib/rasterPdf.js`, senza dipendenze dal
browser: i test lo eseguono con Node (`npm run test:js`) e un test PHP passa il
suo PDF al servizio documenti come estratto conto. Le pagine si disegnano con
`pdfjs-dist` (versione fissata 4.10.38), caricato solo quando serve.

## La classificazione da parte di chi carica (§5.3)

Dietro `FIANCA_CLIENT_CLASSIFICATION_ENABLED`, **spento**. Acceso:

- caricando una fattura dall'Area Cliente l'impresa può indicare (facoltativo)
  la voce del suo piano, o cercare il tipo di bene nella tassonomia — vede solo
  nome e categoria, non ammissibilità né validazione;
- anche i PDF si leggono, con la lettura AI già in uso, che **rifiuta senza il
  consenso AI dell'impresa** (e allora il file resta allo studio come prima);
- ogni riga riceve le proposte: quella dell'impresa e quella per parole chiave
  della tassonomia, **senza confidenza** (nessun numero inventato: conta come
  confidenza bassa);
- le righe senza nessuna proposta tornano all'impresa come domanda semplice,
  «a quale voce del piano corrisponde?»;
- lo studio riceve un avviso per ogni fattura; **niente vale finché il personale
  non conferma** dalla coda «da abbinare», dove i disaccordi si vedono;
- le statistiche (Censimento → Statistiche dell'abbinamento): proposte e
  confermate per origine, coda aperta, mediana delle ore fino alla conferma,
  nessuna percentuale sotto le 20 proposte.

## Variazioni, PEC, titoli, piano canoni, tolleranze

- **Variazioni**: scheda del dossier con il simulatore (non salva niente, si
  usa in lettura) e le richieste, che avanzano con gli stati del servizio;
  «approvata» solo dopo «inviata», e solo lì il piano ha una versione nuova.
- **PEC registrata dallo studio**: ricezione obbligatoria; se il bando dichiara
  i giorni, il termine si **propone** nel modulo e si conferma sulla PEC.
- **Titoli tecnici**: «suggerisci dal piano», e i suggerimenti restano tali.
- **Piano canoni**: generatore e tabella da correggere prima di salvare
  (maxicanone e riscatto hanno importi diversi); ammissibilità canone per
  canone, «no» con il motivo.
- **Tolleranze**: pagina dal censimento, nessun valore di partenza, ogni riga
  da validare e con la fonte, ordinate per specificità.

---

## Cosa resta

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

`tests/Feature/Grants/VariationTest.php` (27 test) e
`tests/Feature/Grants/IncentiveEffectTest.php` (11 test).

| Proprietà | Perché è lei a essere difesa |
|---|---|
| il simulatore **non salva niente** | è una domanda, non una decisione |
| segnala solo le violazioni **nuove** | una regola già violata prima non è colpa della variazione |
| ricalcola le quote del caso scaffalature → vetrate | 10% → 15%, sotto il 20% |
| propone gli **arredi** quando le opere non ci stanno | è la proposta della riunione |
| non propone alternative se non serve | trasformerebbe un «si può fare» in una scelta |
| spostare più di quello che c'è viene segnalato | un capitolo negativo con il totale giusto sembra coerente |
| fra capitoli serve **sempre** una richiesta | cambia le quote su cui l'ente ha deliberato |
| `altro` si comporta come il più restrittivo | «regole da leggere» non vuol dire «nessuna regola» |
| non si approva una richiesta mai inviata | il piano cambierebbe su un'autorizzazione che non esiste |
| approvare due volte non genera due versioni | la pratica avrebbe due piani correnti |
| una voce di un'altra pratica non si usa | genererebbe un piano con una voce che non c'entra |
| senza righe di tolleranza ogni scostamento è rilevante | una soglia inventata passa in silenzio |
| 100 € dentro, 101 € fuori, e la riga specifica vince | l'esempio della riunione, e l'ordine che lo rende ripetibile |
| il preventivo anteriore va bene, l'accettazione no | è l'unica eccezione della regola |
| una data **mancante** è un problema | senza data non si può dire che sia successiva |
| il controllo **non eseguito** non blocca, ma lo dichiara | pretendere l'inverificabile fermerebbe ogni pratica in preparazione |
| lo stesso giorno della domanda va bene | un ordine firmato quel giorno non è un impegno anteriore |

`tests/Feature/Grants/MatchingTest.php` (27 test).

| Proprietà | Perché è lei a essere difesa |
|---|---|
| **una proposta non imputa niente** | se imputasse, la rendicontazione dipenderebbe da un modello |
| la conferma porta un nome e una data | un abbinamento senza autore non si riconduce a nessuna decisione |
| la somma delle imputazioni non supera la riga, **verificata alla conferma** | due ipotesi sulla stessa riga sono normali |
| una riga si ripartisce su più voci | senza, si spezzerebbe la riga della fattura per far quadrare il sistema |
| ripartire di nuovo **sostituisce** | sommarsi darebbe un errore su una ripartizione scritta giusta |
| il resto non imputato resta visibile | azzerarlo darebbe un totale che quadra su numeri che nessuno ha scelto |
| lo scarto fra righe e testata si dichiara | scegliere in silenzio rendiconterebbe un importo che non sta sul documento |
| una fattura senza righe non è quadrata | l'imponibile esiste e non è assegnato |
| «entro tolleranza» non è «corrispondente» | è una differenza accettata, e resta leggibile |
| senza voce di piano il confronto si dichiara impossibile | confronterebbe un documento con se stesso |
| il fornitore diverso è **informativo** | allarmi su fatti regolari si smettono di leggere |
| il confronto fra descrizioni resta a una persona | nomi diversi possono essere lo stesso bene |
| la coda dice **perché** una riga è là | «nessuna proposta», «in disaccordo» e «confidenza bassa» si risolvono in tre modi diversi |
| una proposta senza confidenza conta come bassa | l'assenza di un dato non è un dato buono |
| la percentuale non si pubblica sotto 20 proposte | «100% accettate» su due casi farebbe tenere la funzione |
| l'interruttore della classificazione del cliente è **spento** | è un'ipotesi da provare, non un requisito |

`tests/Feature/Grants/TechnicalRequirementTest.php` (21 test).

| Proprietà | Perché è lei a essere difesa |
|---|---|
| **un suggerimento non è un requisito** | le stesse vetrate possono stare in edilizia libera |
| i suggerimenti si contano a parte | sommarli farebbe sembrare in ritardo una pratica che non ha niente da chiedere |
| senza sottocategoria non si suggerisce niente | dedurlo dal nome darebbe titoli su parole somiglianti |
| rieseguirlo non duplica e **non riapre** un «non necessario» | cancellerebbe una decisione presa |
| il nome del tipo si normalizza | il testo della tassonomia è scritto a mano: un refuso non deve perdere il suggerimento |
| «presentato» pretende il **protocollo** | senza, il dossier proseguirebbe su una parola |
| «non necessario» pretende un **motivo** | fra un anno non si distingue da una dimenticanza |
| «presentato» permette di **proseguire** | è il caso di Ostuni: l'agibilità dipende da un ufficio esterno |
| procedere in deroga pretende una nota, attendere no | la prima espone l'impresa, la seconda è prudenza |
| una decisione inventata viene rifiutata | i tre valori sono quelli, e non si allargano a runtime |
| «nessun titolo registrato» non rassicura | per l'edilizia libera non serve, per altri interventi sì |
| senza spiegazione semplice si usa il nome tecnico | una parafrasi sbagliata è peggio di una sigla |

`tests/Feature/Grants/IntegrationRequestTest.php` (23 test).

| Proprietà | Perché è lei a essere difesa |
|---|---|
| la data di **ricezione** è obbligatoria | usare quella di registrazione accorcerebbe il termine reale |
| il termine si propone solo se il bando lo dichiara | una data calcolata sbagliata fa organizzare il lavoro su un termine che l'ente non riconosce |
| senza termine i giorni restanti sono `null`, **non zero** | zero significherebbe «scade oggi» |
| ma l'avviso arriva comunque | una richiesta senza scadenza nota è più rischiosa, non meno |
| «in attesa dell'impresa» solo se manca **solo** roba sua | altrimenti il cliente è sollecitato per un ritardo non suo |
| `non_applicabile` pretende il motivo e conta come chiuso | è una risposta, non un buco, ma senza motivo è una dimenticanza |
| non si invia con elementi da fornire | chiuderebbe la pratica su una risposta incompleta |
| dopo l'invio lo stato non si ricalcola | dipende da un atto esterno |
| il cliente vede solo quello che deve fornire lui | il resto non lo riguarda e non può farlo |
| «fornito senza documento» si distingue | in un controllo l'uno si dimostra e l'altro no |
| al cliente si scrive solo se manca qualcosa di suo | un sollecito non suo lo manda a cercare una cosa che non ha |
| le soglie sono 10/5/2 giorni | un preavviso di 30 su un termine di 15 non arriverebbe mai |

`tests/Feature/Grants/RegionalSummaryTest.php` (16 test).

| Proprietà | Perché è lei a essere difesa |
|---|---|
| **nel riepilogo entrano solo i completi**, e il foglio si apre per verificarlo | un riepilogo con righe non rendicontabili lo scarta l'ente, e lo scarto arriva su tutta la rendicontazione |
| il foglio «Da completare» dice **470.000 € da fatturare**, non «documentazione in corso» | serve a chiudere i dossier, non a contarli |
| senza acquisti fuori il foglio lo dice | un foglio vuoto fa pensare a un errore |
| l'anteprima dice quanto resta fuori **in euro** | due acquisti fuori che valgono metà dell'investimento non sono come due su venti |
| «rendicontato» si marca **dopo l'invio** | un foglio generato e non inviato non ha rendicontato niente |
| il **facsimile non diventa la liberatoria** | il dossier risulterebbe completo con un documento scritto da noi |
| il facsimile dichiara che cosa manca | con i campi vuoti il fornitore firma «importo ______» |
| il link si chiude al primo uso | resterebbe valido nelle email del fornitore per mesi |
| un link nuovo riapre il caricamento | per il file sbagliato: senza, nessuno capirebbe perché è chiuso |
| il motivo per cui un link non va si dice | «pagina non trovata» costa due passaggi di telefonate |
| non si verifica una liberatoria che non è arrivata | «verificata» su niente |
| il rifiuto pretende il motivo | il fornitore rimanderebbe lo stesso file |
| l'obbligatorietà ha **tre** esiti | `null` è «nessuno ha letto l'Avviso», e non blocca |

`tests/Feature/Documents/DelegationAndSignatureTest.php` (17 test).

| Proprietà | Perché è lei a essere difesa |
|---|---|
| **non esiste nessuna tabella per firme o timbri** | se esistesse, qualcuno ci caricherebbe un'immagine e il parere legale arriverebbe su una funzione in uso |
| l'interruttore del modulo è **spento** | una pagina visibile suggerisce che la piattaforma gestisca le firme |
| il registro non si chiama come il mandato professionale | si cercherebbero le condizioni economiche fra le procure |
| una delega in vigore pretende **tre** condizioni | due su tre è il modo di usare una delega scaduta perché «il documento c'è» |
| senza documento firmato è un appunto | si agirebbe su un'autorizzazione che esiste solo nel database |
| il motivo si **dice** (revocata il…, scaduta il…, manca il mandato) | un booleano non basta a chi deve rimediare |
| i limiti restano testo | ridurli a caselle perde «previa autorizzazione scritta» |
| l'ispezione dice «firmato da X», **non** «firma valida» | dichiarerebbe valido anche un certificato revocato |
| un file illeggibile non si dichiara «non firmato» | rifiuterebbe un documento valido |
| «non firmato» non è un difetto | produrrebbe un avviso su ogni fattura |
