# Richieste di documenti: la tracciabilità come difesa

Obiettivo del committente, in una frase: **nessun «non mi avete chiesto quel
documento»**.

Oggi la richiesta vive in una telefonata, in una mail o in un messaggio.
Quando l'ente chiude una pratica per carenza documentale, nessuno riesce più a
ricostruire che cosa era stato chiesto, quando, e quante volte — e la
discussione con il cliente si fa a memoria.

---

## Non è una seconda lista di documenti

| Dove | Cosa c'è |
|---|---|
| `client_documents` | i documenti, con versioni e scadenze |
| `grant_document_requirements` | cosa **chiede il bando**, per fase |
| `document_requests` | **l'atto della richiesta**: chi, quando, entro quando, quanti solleciti, com'è finita |

Duplicare l'elenco dei documenti produrrebbe due verità, e prima o poi al
cliente verrebbe mostrata quella sbagliata.

---

## Le tre scelte che reggono tutto

### Si chiude da sola

Quando arriva un documento del tipo richiesto, la richiesta passa a
**ricevuta** senza che nessuno ci clicchi sopra.

Una richiesta che si chiude a mano resta aperta per sempre: nessuno torna
indietro a chiuderla, e dopo un mese il registro mostra arretrati che non
esistono — che è il modo più rapido per smettere di guardarlo. E nel frattempo
si sollecita un cliente che ha già risposto.

La chiusura vive in `ClientDocumentService::store()` e non nel controller: i
documenti entrano da **quattro strade** — staff, Area Cliente, Drive,
estrazione AI — e una chiusura agganciata a una sola lascerebbe aperte le
richieste soddisfatte dalle altre.

### Non si duplica

Chiedere due volte lo stesso documento **aggiorna** la richiesta aperta invece
di affiancarne una seconda. Due righe identiche nel registro fanno sembrare che
il cliente sia stato sollecitato, quando è stato solo riscritto lo stesso rigo.

La scadenza si sposta **solo in avanti**: riallinearla a una data più vicina
trasformerebbe in ritardo una richiesta che non lo è, e il ritardo è il dato su
cui parte il sollecito.

Due richieste senza tipo («la planimetria», «il contratto d'affitto») restano
distinte: il confronto passa dal titolo, altrimenti si fonderebbero in una e
una delle due non arriverebbe mai.

### I solleciti si contano

È la differenza fra «ve l'avevamo chiesto» e «ve l'abbiamo chiesto il 3 marzo,
risollecitato il 18 e il 29». La seconda frase chiude la discussione.

Il sollecito si registra **dopo** che la notifica è stata creata: segnarlo
prima vorrebbe dire scrivere nel registro che il cliente è stato avvisato
quando non lo è stato — proprio nel registro che si vuole poter mostrare.

---

## Chi fa cosa

| Pezzo | Responsabilità |
|---|---|
| `DocumentRequestService` | registra, aggiorna, chiude, conta i solleciti |
| `AlertEngine` | **rende visibile** una richiesta scaduta (avviso + messaggio al cliente) |
| `fianca:send-document-reminders` | **sollecita**: decide che è il momento di richiamare e lo scrive |
| digest giornaliero | **consegna**: una sola email al giorno, come per tutto il resto |

La divisione fra le ultime tre righe è deliberata: senza, si finisce con due
meccanismi che mandano la stessa cosa e un cliente che riceve due mail.

**L'intervallo minimo fra due solleciti è di 7 giorni.** Non è una gentilezza:
un sollecito al giorno non fa arrivare il documento prima, fa spostare il
mittente nella cartella che non si legge — e a quel punto non arrivano più
nemmeno le comunicazioni che contano.

Il comando gira alle **07:30 nei giorni lavorativi**: dopo il ricalcolo degli
avvisi delle 07:00, che è quello che porta a galla le richieste scadute, e
prima del riepilogo ai clienti delle 08:45, così il sollecito registrato
stamattina entra nella mail di stamattina.

---

## Il messaggio porta la data

Sull'avviso interno: «Visura camerale: chiesto il 03/03/2026, sollecitato 2
volte, scaduto da 12 giorni.»

Al cliente: «Ci serve ancora: Visura camerale. Ve l'abbiamo chiesto il
03/03/2026.»

«Manca la visura» si discute. «La visura ve l'abbiamo chiesta il 3 marzo» no —
ed è tutta la ragione per cui questo registro esiste.

---

## Come si usa

**Dalla scheda azienda** — «Chiedi un documento»: tipo dal catalogo oppure
testo libero per le cose che un tipo non ce l'hanno («la planimetria del
capannone»). Scadenza vuota = 15 giorni.

**Dalla pratica** — «Chiedi al cliente quelli che mancano»: legge i requisiti
obbligatori del bando e l'archivio, e chiede **solo quello che non c'è**.
Richiedere un documento che il cliente ha già mandato è il modo più diretto per
fargli smettere di leggere le nostre richieste.

**Chiusura manuale**: solo «non serve più» (con il motivo obbligatorio — fra
sei mesi è l'unica cosa utile di quella riga) e «annullata» (chiesta per
errore). Le due cose restano distinte perché raccontano storie diverse a chi
rilegge il registro.

---

## Come si verifica

`tests/Feature/Documents/DocumentRequestTest.php`

| Test | Cosa presidia |
|---|---|
| si chiude quando il documento arriva | la chiusura automatica, che è il cuore |
| un documento di tipo diverso non la chiude | non si chiude la richiesta sbagliata |
| chiedere due volte non crea due righe | niente duplicati |
| la scadenza non si avvicina | riscrivere una richiesta non la mette in ritardo |
| due richieste senza tipo restano distinte | il confronto sul titolo |
| scade oggi ≠ in ritardo | si sollecita dal giorno dopo |
| intervallo minimo | niente solleciti a raffica |
| la prova a vuoto non scrive | `--dry-run` non tocca il registro |
| l'avviso porta la data | il messaggio è quello che chiude la discussione |
| l'avviso si chiude da sé | sparisce quando la condizione non c'è più |
| si chiedono solo i mancanti | non si richiede ciò che è già in archivio |
| la pratica deve essere del cliente | nessuna richiesta nel registro sbagliato |
