# Assistente «Chiedi a FIANCA Growth»

Uno spazio di chat in cui lo staff interroga in linguaggio naturale i dati
della piattaforma: pratiche, scadenze, avvisi, documenti, opportunità, azioni
in ritardo, ore lavorate, previsto contro effettivo.

## Il principio

**L'assistente non legge il database e non scrive SQL.** Dice il nome di uno
strumento e dei parametri; a eseguire la query è PHP, che applica
`visibleTo($user)` e le policy.

La differenza non è di stile. Un modello a cui si lascia comporre una query
può essere persuaso a comporne un'altra; un nome di strumento che non è nel
catalogo non fa niente, qualunque cosa il prompt chieda.

Tre conseguenze, tutte volute:

- l'insieme delle domande a cui l'assistente può rispondere è **finito e
  leggibile**: è `App\Services\Ai\Assistant\ToolRegistry::CLASSES`;
- ogni risposta è **verificabile**, perché ogni riga porta il link al record e
  ogni messaggio conserva la traccia degli strumenti chiamati;
- un prompt che chiede di ignorare le istruzioni non ha niente su cui agire,
  perché l'utente con cui le query vengono filtrate arriva dalla **sessione**,
  mai dal prompt.

## Come funziona una domanda

Due passaggi, e la separazione è il punto.

**1. Scelta.** Il modello riceve la domanda e il catalogo degli strumenti, e
risponde in JSON dicendo quali chiamare e con quali parametri. Non riceve
dati: non gli servono per scegliere.

```json
{"chiamate": [{"strumento": "stato_pratiche", "parametri": {"scadenza_entro_giorni": 60, "spesa_sotto_percento": 70}}]}
```

**2. Spiegazione.** PHP esegue gli strumenti e il modello riceve i risultati
**già calcolati**, con l'istruzione di spiegarli citando i record.

Fra i due passaggi, `AssistantService` scarta ogni chiamata il cui nome non
sia nel registro. Il modello può inventare, il registro no.

### Perché non function calling nativo

La specifica chiedeva il function calling di Gemini. La proprietà di sicurezza
è identica — in entrambi i casi il modello può solo **nominare** uno strumento
del catalogo, e a eseguire è PHP — ma una risposta JSON validata funziona con
qualunque provider.

`AiProvider` esiste proprio per poter passare a Vertex AI in regione UE senza
toccare il codice applicativo: introdurre il function calling nativo avrebbe
richiesto di cambiare contratto, provider e gateway insieme. Il passaggio
resta possibile e **confinato al provider**: `AssistantService` non
cambierebbe.

## Il modello non fa i conti

Giornate, percentuali, scostamenti e totali arrivano da
`App\Services\Monitoring\PlanVarianceService`, dalla bussola
(`CompassService`) e dal cruscotto (`GrantDashboardService`), già calcolati.

L'istruzione di sistema glielo dice in modo esplicito, ma **la vera difesa è
che i numeri sono già nel payload**: non ha bisogno di sommare niente.

La ragione: un modello che somma giornate sbaglia in modo plausibile. Produce
numeri che sembrano giusti, e nessuno li ricontrolla. I numeri di
`PlanVarianceService` sono verificati da test su valori scelti a mano (10
giornate previste, 96 ore, 8 ore a giornata → 12 giornate, +20%), così quando
l'assistente dice «avete consumato 12 giornate su 10 previste» quelle due
cifre sono già state controllate.

Per lo stesso motivo gli strumenti **riusano** i servizi di calcolo invece di
rifarli: due versioni dello stesso confronto col tempo dicono numeri diversi,
e si scopre quale è sbagliata solo quando qualcuno le confronta davanti al
cliente.

## Gli strumenti

| Strumento | Risponde a |
| --- | --- |
| `cerca_clienti` | Risolve un nome in un id. Da usare per primo quando l'utente nomina un'azienda |
| `stato_progetto` | Fase, azioni, giornate previste/consuntivate, fasi 4A, interventi |
| `azioni_programmate_vs_eseguite` | Rapporto fra piano e realtà sulle azioni, per commessa o azienda |
| `ritardi` | Azioni in ritardo, con giorni, responsabile e priorità |
| `ore_pianificate_vs_consuntivate` | Ore e giornate, per periodo |
| `stato_pratiche` | Pratiche con stato, importi, scadenze, quota di spesa |
| `bussola_pratica` | Piano, spese per capitolo, regole del bando, pagamenti |
| `scadenze` | Scadenze in arrivo e passate, da quattro fonti |
| `avvisi_aperti` | Avvisi aperti per gravità, tipo, azienda |
| `documenti_mancanti` | Documenti non a posto, distinguendo obbligatori e facoltativi |
| `opportunita` | Bandi abbinati, con punteggio e motivazioni |
| `kpi_portafoglio` | Numeri d'insieme del portafoglio visibile |

`CLASSES` è una **costante**, non una scansione della cartella: un file
copiato per sbaglio in `Tools/` non diventa uno strumento, e aggiungerne uno è
un gesto esplicito che si vede nel diff.

### La rete di sicurezza della classe base

`BaseTool::execute()` esegue lo strumento e poi **attraversa ricorsivamente il
risultato**, verificando che ogni `client_id` che ne esce appartenga ai
clienti visibili all'utente. Se non è così solleva, invece di restituire il
dato.

È lo stesso ragionamento dell'allowlist dell'Area Cliente: il filtro nelle
query è la difesa, questo controllo è ciò che fa fallire in modo rumoroso il
giorno in cui uno strumento nuovo dimentica il filtro. Senza, quell'errore
produce una risposta plausibile — l'assistente racconta tranquillamente i dati
di un'azienda che l'operatore non segue — e **non si nota**.

Il controllo gira anche in produzione, non solo nei test.

### Scelte che cambiano la risposta

- **«Non trovata», non «non autorizzato».** La seconda formulazione
  confermerebbe che quell'id esiste: la domanda «parlami del progetto 47» non
  deve poter diventare un modo di scoprire quali id esistono.
- **Un id che non si risolve ferma lo strumento**, non viene ignorato.
  Ignorarlo vorrebbe dire rispondere su tutte le aziende a chi ha chiesto di
  una sola, e il modello presenterebbe i numeri dell'intero portafoglio come
  se fossero quelli dell'azienda nominata.
- **`truncated` si dichiara.** Senza, il modello riassumerebbe 50 righe
  credendole tutte. Il limite è `BaseTool::MAX_ROWS` = 50: non è una
  paginazione, è il punto oltre il quale la risposta non serve più a nessuno.
- **`kpi_portafoglio` dichiara su quanti clienti è calcolato**: un operatore
  assegnato a tre aziende deve sapere che il totale è il suo.
- **Il punteggio del matcher esce**, al contrario dell'Area Cliente: qui si
  parla a un operatore, e il punteggio è l'ordine con cui valutare.
- **`avvisi_aperti` espone `staff_message`**, perché l'assistente non è
  accessibile ai clienti. Se un giorno lo diventasse, quello strumento va
  **escluso** dal catalogo di quel ruolo, non adattato.
- **Niente dati sulle persone**: il carico per operatore sta nel cruscotto
  dell'admin. Un assistente a cui si può chiedere «quante pratiche ha in mano
  un collega» è uno strumento diverso.
- **«Solo i miei avvisi» è l'utente della sessione**: non si dirotta passando
  l'id di un collega.
- **Al massimo 4 strumenti per domanda.** Ogni chiamata è una lettura, e una
  domanda che ne richiede dieci è una domanda da spezzare. Senza il limite, un
  modello in loop farebbe venti query per un messaggio.

## Accesso

| Ruolo | Assistente |
| --- | --- |
| `admin` | Sì, su tutti i clienti |
| `editor` | Sì, sui clienti assegnati |
| `viewer` | Sì, sui clienti assegnati (gli strumenti leggono e non scrivono) |
| `client` | **No** |

Il ruolo `client` è escluso a **tre livelli**: dalla rotta
(`role:admin,editor,viewer`), dal gateway AI (`assertActorMayUseAi`) e dagli
strumenti, che filtrano su `visibleTo`. È ridondante di proposito: questa è la
pagina da cui si legge tutto.

### Canali

Dal 17/11/2026 l'assistente risponde anche su **Telegram**. Lo stesso
`AssistantService::ask()`, gli stessi dodici strumenti, lo stesso filtro di
visibilita'; cambia **cosa puo' uscire**.

| | Web | Telegram |
| --- | --- | --- |
| Autenticazione | password + secondo fattore a ogni accesso | collegamento derivato da un accesso con 2FA, riconfermato ogni 90 giorni |
| Importi in euro | si | **no** — solo percentuali |
| Documenti | link all'archivio | **no** |
| Lunghezza | libera | 3500 caratteri |

`AssistantChannel` non e' un'etichetta per le statistiche: **decide cosa puo'
uscire**, e `ChannelPolicy` rimuove gli importi **dai dati** prima che il
modello li veda — se non li riceve non puo' scriverli, qualunque formattazione
gli si chieda. Il perche' sta in [CANALE_TELEGRAM.md](CANALE_TELEGRAM.md).

Il canale e' riservato allo staff: un utente cliente su Telegram sarebbe una
seconda porta sull'Area Cliente con autenticazione piu' debole della prima.

**[CHIEDERE]** Se in futuro servisse una versione per il cliente, sui soli
dati propri: non è un'estensione del catalogo attuale ma un catalogo diverso,
perché `avvisi_aperti`, `opportunita` e `kpi_portafoglio` espongono
deliberatamente dati interni.

## Le conversazioni sono di chi le ha fatte

Ogni query filtra su `user_id`, e **non esiste una rotta per leggere le
conversazioni di un altro utente, nemmeno per l'admin**.

Non è una questione di permessi: le domande che un operatore fa
all'assistente sono il suo modo di lavorare, spesso riguardano più aziende
insieme («cosa è in ritardo?»), e renderle visibili ai colleghi
trasformerebbe uno strumento di lavoro in un registro di cosa chiede chi.

Il registro delle chiamate AI resta completo in `ai_interactions`, che è dove
vive l'audit: lì l'admin vede che una richiesta è stata fatta, con quale
scopo e quanto è costata.

## Verificabilità

`assistant_messages.tools_used` conserva quali strumenti sono stati chiamati,
con quali parametri e quante righe hanno restituito. Il pannello **«dati
usati»** lo mostra sotto ogni risposta.

Non conserva il risultato intero: su una domanda ampia sono centinaia di
righe, duplicherebbero dati che stanno già nelle loro tabelle e che nel
frattempo cambiano. Quello che serve è sapere *cosa è stato letto e quando*.

L'**export in testo** della conversazione porta la stessa traccia: una
risposta che si usa per decidere va conservata insieme a quando è stata data e
a quali dati ha letto, non riassunta a memoria.

Il **feedback** «utile / non utile» scrive in `ai_interactions.user_feedback`,
dov'era già previsto: una colonna nuova su `assistant_messages` avrebbe
prodotto due valori da tenere allineati.

## Il rendering della risposta

Il markdown della risposta viene reso **a mano**, con tre soli costrutti
riconosciuti (grassetto, elenchi, link) dopo aver neutralizzato il testo. Non
si usa una libreria e non si inietta HTML prodotto dal modello: una risposta
AI renderizzata come HTML arbitrario è un vettore di XSS che non vale la
formattazione in più.

## Errori

Una domanda resta **sempre** registrata, anche quando il modello non risponde:
una conversazione che perde i tentativi falliti fa sembrare che la domanda non
sia mai stata posta, e l'operatore la riscrive.

Il messaggio all'utente arriva da `AiGatewayException::userMessage()`, che è
già scritto per lui; il dettaglio tecnico resta in `assistant_messages.error`
e nei log.

L'errore di un singolo strumento **non** interrompe la risposta: si passa al
modello come esito, così può dirlo all'utente («quell'azienda non è fra le
tue») invece di rispondere nel vuoto.

## Test

| Test | Cosa presidia |
| --- | --- |
| `Ai/AssistantToolIsolationTest` | 48 test. Tre girano su **tutti** gli strumenti con un data provider costruito da `ToolRegistry::CLASSES`: senza parametri, con gli id di un'altra azienda, e con nome/descrizione utilizzabili. Più uno strumento anonimo scritto *volutamente senza filtro* per verificare che la base lo fermi, SQL e prompt injection negli argomenti, e un test che sui propri dati tutti e dodici rispondano davvero |
| `Ai/AssistantConversationTest` | Orchestrazione con provider finto: due passaggi, strumenti inventati scartati, prompt di aggiramento, dati filtrati *in uscita dal server*, errori, conversazioni private, feedback, export |
| `Monitoring/PlanVarianceTest` | I numeri che l'assistente spiega, su dati noti |

Il test di isolamento che passa perché lo strumento non restituisce niente non
prova nulla: per questo lo scenario ha **due aziende** con dati su entrambe, e
c'è un test che verifica che sui dati propri gli strumenti rispondano.

## Cosa resta

- **Livello 2, interrogazione libera** (text-to-SQL su view `ai_v_*`, solo
  admin, attivabile da configurazione): non implementato.
- **Report programmati** («ogni lunedì un riepilogo programmato contro
  fatto»): **fatto** nella 5-bis.E — `fianca:send-plan-variance-digest`, lunedì
  alle 07:30, una mail per operatore. I conti li fa `PlanVarianceService`, non
  il modello: un riepilogo settimanale che sbaglia un numero vale meno di
  niente.
