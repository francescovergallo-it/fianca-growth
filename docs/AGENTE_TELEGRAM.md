# Agente su Telegram — valutazione

> **Stato: implementato il 17/11/2026.** Questa pagina resta come traccia del
> ragionamento e delle alternative scartate; **cosa c'e' davvero e come si
> attiva sta in [CANALE_TELEGRAM.md](CANALE_TELEGRAM.md)**.
>
> Le quattro decisioni marcate [CHIEDERE] sono state prese dal committente:
>
> 1. **importi** -> solo percentuali, mai euro;
> 2. **scadenza dell'abbinamento** -> riconferma ogni 90 giorni;
> 3. **residenza dei dati** -> si resta su Gemini, quindi la questione non si
>    apre;
> 4. **motore** -> Gemini. Telegram e' un canale nuovo sul motore esistente.
>
> Realizzate le fasi A, B, C ed E. La D (`AnthropicProvider`) non serve.

Richiesta: *«un agente AI con Anthropic che tramite Telegram mi permetta di
interrogare il DB e sapere a che punto è una pratica o quale documento
manca».*

---

## 1. La risposta breve

**Tecnicamente è quasi già fatto.** Le domande che vuoi porre sono esattamente
quelle che l'assistente AI interno già risponde, con gli stessi strumenti:

| Domanda | Strumento che già esiste |
| --- | --- |
| «a che punto è la pratica di Rossi?» | `StatoPratiche`, `BussolaPratica` |
| «quale documento manca?» | `DocumentiMancanti` |
| «cosa scade questa settimana?» | `Scadenze` |
| «cosa è in ritardo?» | `Ritardi`, `AvvisiAperti` |

`AssistantService::ask(User $user, string $domanda)` non sa niente del canale:
riceve un utente e un testo, restituisce una conversazione. Un bot Telegram è
un **adattatore sottile** sopra quel metodo. Lo stesso vale per `AiGateway`
(mascheratura, consenso, limite di frequenza, registro `ai_interactions`) e per
`visibleClientIds()`, che è il filtro di isolamento.

**Il problema non è l'AI. È l'identità.**

---

## 2. Perché l'identità è il punto

Tutto l'isolamento della piattaforma poggia su una cosa: `$user`. Gli strumenti
dell'assistente filtrano su `$user->visibleClientIds()`, e `BaseTool` verifica
in uscita che nessun `client_id` estraneo sia finito nel risultato.

Sul web `$user` arriva dalla sessione, protetta da password + secondo fattore
obbligatorio a ogni accesso. **Su Telegram non c'è sessione**: c'è un
`chat_id`, cioè un numero.

Un `chat_id` **non è un'autenticazione**:

- è legato a un numero di telefono, e il SIM swap è un attacco reale e
  ordinario;
- chi prende il telefono sbloccato ha la cronologia della chat, quindi le
  risposte già date;
- il messaggio passa in chiaro **per i server di Telegram** (le chat normali
  dei bot non sono cifrate end-to-end).

Tradotto: un canale Telegram è, nei fatti, **un accesso con un fattore solo e
più debole di quello che abbiamo appena reso obbligatorio sul web**. Se non si
tiene conto di questo, l'integrazione disfa il lavoro del 2FA.

Da qui tutto il resto della proposta.

---

## 3. La proposta

### 3.1 L'abbinamento si fa da dentro FIANCA

Mai «chi scrive al bot è chi dice di essere». Il flusso:

1. l'utente, **già dentro FIANCA** (quindi con password e secondo fattore
   superati), apre *Profilo → Telegram* e genera un **codice monouso** valido
   10 minuti;
2. manda al bot `/collega <codice>`;
3. il bot verifica il codice, lo consuma e registra `chat_id → user_id`.

Così l'autorizzazione al canale **deriva** da un accesso forte, invece di
sostituirlo. Un `chat_id` sconosciuto riceve una sola riga neutra e nient'altro:
non viene mai trattato come utente anonimo con permessi minimi, perché non
esiste un livello di permessi minimo da dare a uno sconosciuto.

### 3.2 Solo staff, mai clienti

Il canale si apre ad admin ed editor. Un utente cliente su Telegram sarebbe una
**seconda porta sull'Area Cliente** con autenticazione più debole della prima,
e l'Area Cliente è il perimetro su cui abbiamo messo più difese (allowlist nelle
Resource, controllo di fuga a runtime). Non si indebolisce da un lato.

### 3.3 Cosa il bot può dire

Stessa regola di Notion: **Telegram è un servizio di terze parti su cui non
abbiamo controllo di accesso**. Quindi, rispetto all'assistente web, il canale
Telegram va più stretto:

| Può dire | Non dice |
| --- | --- |
| stato di una pratica, fase, prossima scadenza | contenuto dei documenti |
| quali documenti mancano (il **nome** del documento) | il documento stesso, nemmeno un link firmato |
| conteggi, ritardi, avvisi aperti | dati personali di soci o dipendenti |
| «apri in FIANCA» con un link | numeri di fattura, dati di bilancio |

**[CHIEDERE n.1]** Gli **importi** (contributo concesso, percentuale di spesa
rendicontata) possono uscire su Telegram? Sono il dato più comodo da chiedere
in mobilità e il più sensibile da avere in una chat. Tre opzioni:
(a) sì, importi aggregati di pratica; (b) solo percentuali, mai valori in euro;
(c) nessun importo, solo stati e scadenze.

### 3.4 Il resto delle difese

- **webhook con `secret_token`** (Telegram lo supporta nell'header) e verifica
  a ogni richiesta: senza, l'endpoint è pubblico e chiunque può simulare un
  messaggio da un `chat_id` noto;
- **limite di frequenza per chat**, oltre a quello per utente già in
  `AiGateway`;
- **ogni domanda nel registro** `ai_interactions` con il canale, come già
  avviene per il web: se un giorno si deve ricostruire chi ha chiesto cosa, il
  canale non è un buco nero;
- **revoca** da *Utenti* (pulsante) e da artisan, come per il 2FA. Telefono
  perso = canale chiuso in dieci secondi;
- **scadenza dell'abbinamento**: **[CHIEDERE n.2]** il collegamento vale per
  sempre o va riconfermato (per esempio ogni 90 giorni)? La riconferma è
  noiosa ma chiude i canali dimenticati.

---

## 4. Anthropic come provider

Oggi `AiProvider` ha un'implementazione (Gemini API) e il contratto è già
pensato per cambiarla senza toccare il codice applicativo. Aggiungere Anthropic
significa una classe `AnthropicProvider implements AiProvider` e una riga di
configurazione — **non** un secondo percorso che salta il gateway.

Due cose da sapere prima di deciderlo:

**Residenza dei dati. [CHIEDERE n.3]** La scelta attuale documentata in
`AI_E_DATI_PERSONALI.md` punta alla regione UE (`europe-west8`). L'API Anthropic
non offre la stessa garanzia di regione europea di un Vertex AI configurato in
UE. Tu sei il DPO: questa è una decisione tua, non mia. Se la residenza UE è un
requisito, Anthropic va usato **solo** per il canale Telegram con dati già
ridotti a metadati, oppure non va usato.

**Costo.** Due provider attivi vogliono dire due chiavi, due limiti, due
fatture e due comportamenti da conoscere quando qualcosa risponde male. Se la
ragione per Anthropic è la qualità delle risposte, vale la pena misurarla sul
set di domande vere prima di aggiungere il canale: l'assistente attuale è già
in piedi e si può confrontare in un pomeriggio.

**[CHIEDERE n.4]** Anthropic per tutto (sostituendo Gemini), solo per il canale
Telegram, o restiamo su Gemini e Telegram diventa solo un canale nuovo sul
motore esistente? La terza è la più semplice e la più sicura; la prima è quella
che cambia di più.

---

## 5. Quanto lavoro è

| Fase | Cosa | Peso |
| --- | --- | --- |
| A | Tabella `telegram_links`, codice monouso, pagina *Profilo → Telegram*, revoca da pannello e artisan | medio |
| B | Webhook con `secret_token`, risoluzione `chat_id → User`, rifiuto degli sconosciuti, limite per chat | medio |
| C | Adattatore su `AssistantService::ask()` + profilo di risposta ridotto per il canale | **piccolo** |
| D | `AnthropicProvider` (solo se serve) | piccolo |
| E | Test: isolamento fra utenti sul canale, sconosciuto respinto, codice scaduto, revoca, nessun dato oltre l'allowlist | medio |

La fase C — quella che sembra il lavoro — è la più piccola, perché
l'assistente esiste già. Il peso sta in A, B ed E, cioè **nell'identità e nella
prova che tenga**.

---

## 6. La raccomandazione

Farlo, in questo ordine e con questi vincoli:

1. **solo lettura.** Il bot risponde, non modifica niente. Nessun comando che
   cambi uno stato, carichi un documento o mandi una mail a un cliente: un
   messaggio su Telegram non è un'autorizzazione sufficiente per un'azione che
   lascia traccia verso l'esterno;
2. **solo tu, all'inizio.** Un solo canale collegato per le prime settimane: si
   scopre cosa chiedi davvero prima di aprirlo ai collaboratori, e si decide il
   profilo di risposta sui fatti invece che sulle ipotesi;
3. **motore esistente.** Telegram come canale nuovo sull'assistente attuale.
   Anthropic è una decisione separata, da prendere confrontando le risposte, non
   contestualmente;
4. **niente documenti, mai.** Nemmeno il nome di un file allegato se contiene
   il nome di una persona.

Se le quattro domande **[CHIEDERE]** qui sopra hanno risposta, le fasi A→C→E si
chiudono in un ciclo di lavoro.

---

## 7. Cosa non proporrei

**Text-to-SQL sul canale Telegram.** È già una decisione aperta per
l'assistente web (il «livello 2» della specifica, view `ai_v_*` in sola
lettura), e sul canale debole è peggio: è l'unico punto in cui un prompt può
influenzare una query, e qui il prompt arriva da un canale la cui identità vale
meno. Il catalogo di strumenti copre le domande che hai descritto.

**Notifiche push dal bot.** Tecnicamente banale, ma il digest giornaliero è
già la scelta fatta per le notifiche, e proprio per non insegnare a ignorare il
mittente. Un bot che scrive da solo diventa rumore nello stesso modo.
