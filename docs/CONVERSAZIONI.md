# Conversazioni con il cliente

Il filo di messaggi attaccato alla pratica: dove il cliente scrive e dove lo
studio **risponde**.

## Cosa mancava

Il cliente scriveva dall'Area Cliente, la richiesta diventava un avviso per lo
studio, e lì finiva: **non esisteva una risposta dentro la piattaforma**.
L'operatore richiamava o mandava una email, e da quel momento la
conversazione viveva in una casella personale.

Tre conseguenze, tutte viste:

1. tre mesi dopo, «ve l'avevo detto» non si può né confermare né smentire;
2. chi prende in mano la pratica non trova niente di quello che è stato detto;
3. il cliente che non riceve risposta non sa se è stato letto, e richiama.

## La regola che tiene tutto in piedi

**Tutto quello che sta in un filo, il cliente lo vede.**

Non esistono messaggi interni qui dentro, e non per semplicità: un filo che
contiene sia messaggi al cliente sia note fra colleghi ha bisogno di un flag
per distinguerli, e quel flag un giorno viene impostato male — da una vista
che lo dimentica, da un import, da una modifica fatta di fretta. Quando
succede, una nota interna finisce sotto gli occhi del cliente.

La nota interna ha già il suo posto: `client_notes` per l'azienda, le attività
dell'istruttoria per il lavoro sulla pratica. Tenerla fuori **toglie di mezzo
un'intera classe di fughe** invece di difendersi da essa — e la regola si
verifica guardando lo schema, non leggendo il codice che lo usa.

## Lo stato dice di chi è la palla

| Stato | Allo studio | Al cliente |
|---|---|---|
| `waiting_studio` | «Da rispondere» | «Ci stiamo lavorando» |
| `waiting_client` | «In attesa del cliente» | «In attesa di una vostra risposta» |
| `closed` | «Chiuso» | «Chiuso» |

Non «aperto/chiuso»: con due soli stati, un filo in cui abbiamo già risposto e
uno che aspetta da una settimana si somigliano, e il secondo si perde.

Le due etichette sono diverse di proposito. «Da rispondere», letto dal
cliente, suona come una cosa che deve fare lui.

Lo stato **non si imposta a mano**: lo cambia il messaggio. Chi scrive passa la
palla all'altro lato, e un filo chiuso che riceve un messaggio torna aperto —
una risposta su una conversazione chiusa è una conversazione che non era
chiusa.

## Chi fa cosa

| | Legge | Scrive | Chiude |
|---|---|---|---|
| `admin`, `supervisor` | sì | sì | sì |
| `editor` | sui clienti assegnati | sì | sì |
| `viewer` | sui clienti assegnati | **no** | no |
| utente cliente | la sua azienda | sì | **no** |

Il **visualizzatore legge** di proposito: un collega che non sa cosa il cliente
ha chiesto risponde al telefono cose diverse da quelle scritte. Ma non scrive,
e non gli si può assegnare un filo — avrebbe in mano una conversazione che non
può portare avanti.

**Chiude lo studio, non il cliente.** Non è gerarchia: un filo chiuso dal
cliente perché «mi hanno risposto al telefono» toglie allo studio la riga che
gli ricordava di verificare che la cosa fosse davvero risolta.

I fili sono dell'**azienda**, non della singola persona: due utenti della
stessa azienda vedono la stessa conversazione. È il contrario delle
conversazioni con l'assistente, che sono di chi le ha fatte — e la differenza
è che qui dall'altra parte c'è lo studio, e una risposta data all'azienda è
data all'azienda.

## Come si firma una risposta

| Verso | Firma |
|---|---|
| il cliente | **«Lo studio»** |
| lo studio | il nome di chi ha scritto |

Verso il cliente il nome dell'operatore non esce: un cliente che si abitua a
cercare una persona chiama quella persona, e quando è in ferie conclude che
non gli risponde nessuno.

Verso lo studio il nome serve: sapere chi ha risposto l'ultima volta evita due
risposte diverse allo stesso cliente nello stesso giorno.

## Da dove arriva un messaggio

`thread_messages.source`:

| Valore | Significato |
|---|---|
| `platform` | scritto in piattaforma |
| `email` | arrivato per posta |
| `phone` | trascritto da una telefonata da un operatore |

«L'ho scritto io» e «me l'ha detto al telefono e l'ho trascritto» hanno un
valore diverso quando tre mesi dopo si discute di cosa era stato detto. Chi
risponde può dichiararlo dal menu accanto al pulsante.

## La richiesta che c'era resta, e punta al filo

Il form «richiesta di approfondimento» continua a creare l'**avviso** per lo
studio, e adesso apre **anche** il filo. Le due cose restano entrambe:

- l'avviso dice allo studio che c'è qualcosa da fare, e il lavoro dello studio
  si organizza sugli avvisi. Togliendolo, una richiesta sarebbe visibile solo
  a chi apre la pagina delle conversazioni;
- il filo è il posto dove si risponde.

L'avviso porta nel contesto `thread_id`: un avviso che dice «il cliente ha
chiesto» senza dire dove rispondere fa cercare.

Se l'apertura del filo non riesce — il limite di conversazioni aperte, per
esempio — **l'avviso non si crea**: lo studio inseguirebbe una richiesta che
il cliente non ha potuto mandare.

## Il limite di dieci

`MessageThreadService::MAX_OPEN_PER_CLIENT`. Non è una difesa dall'abuso: è una
difesa del cliente da sé. Dieci fili aperti sullo stesso tema diventano dieci
righe che nessuno riesce a lavorare, e il cliente conclude che non lo
ascoltiamo. Meglio dirgli che ne abbiamo già diverse in sospeso e che se è
urgente può chiamare.

## [CHIEDERE] Le email in arrivo

L'innesto c'è e **non è collegato**, perché manca una decisione:

| Opzione | Come funziona | Cosa serve |
|---|---|---|
| **Casella IMAP dedicata** | la piattaforma legge una casella (es. `pratiche@…`) e segna le email come lavorate | indirizzo, credenziali, e la regola di chi la usa |
| **Inoltro a un indirizzo della piattaforma** | si inoltra a un indirizzo che riceve webhook | un servizio di ricezione (Mailgun, Postmark o simile) |

Sono due architetture diverse — la prima legge e marca, la seconda riceve — e
scriverne una prima della risposta sarebbe stato lavoro buttato per metà.

**Quello che è già deciso e verificato**, e che non cambierà con la risposta:

- un'email diventa un messaggio in un filo passando da
  `MessageThreadService::append()`, che è l'unico punto di scrittura e
  aggiorna stato, data e notifica. Un import che scrivesse direttamente su
  `thread_messages` ne dimenticherebbe uno;
- **un mittente che non si riconosce non apre niente**, e l'email **resta in
  casella**. Creare un filo da un indirizzo sconosciuto vorrebbe dire che
  chiunque, scrivendo a quella casella, mette una riga nella piattaforma di
  uno studio — e la riga sembrerebbe di un cliente. Segnarla lavorata la
  farebbe sparire da entrambe le parti, e il cliente resterebbe convinto di
  aver scritto;
- solo utenti **cliente** possono essere l'autore: un'email dall'indirizzo di
  un operatore non è un messaggio del cliente, e registrarla come tale
  falserebbe lo stato del filo;
- una risposta entra nel filo a cui risponde, riconosciuto da un marcatore, e
  **solo se quel filo è dell'azienda di chi scrive**: senza quel controllo, un
  marcatore copiato in una email farebbe scrivere nel filo di un'altra
  azienda;
- la stessa email non diventa due messaggi: lo garantisce un indice unico su
  `external_id`, non un controllo nel codice che importa.

Comando: `php artisan fianca:fetch-inbound-mail`. Finché la sorgente non c'è
**non fallisce**: dice che manca. Un comando schedulato che va in errore ogni
notte per un'integrazione non attiva insegna a ignorare gli errori di quel
comando, e il giorno in cui fallisce per un motivo vero nessuno guarda.

Gli **allegati non entrano da qui**, e non è una mancanza: i documenti del
cliente hanno già una strada — l'archivio, con il controllo del tipo reale e
l'hash — e farli entrare dalla posta vorrebbe dire avere documenti in due
posti, di cui uno senza controlli.

## Pagine

| Pagina | Rotta | Chi |
|---|---|---|
| Conversazioni (studio) | `threads.index` | staff |
| Una conversazione (studio) | `threads.show` | staff; risponde chi può scrivere |
| Conversazioni (cliente) | `client-area.threads.index` | utente cliente |
| Una conversazione (cliente) | `client-area.threads.show` | utente cliente |

L'elenco dello studio mette in testa quelle che aspettano **noi**, dalla più
ferma, e dice **da quanti giorni**: «17/11» richiede un calcolo a chi legge,
«ferma da 3 giorni» è l'informazione che fa decidere cosa prendere per primo.

## Migrazione

`2026_11_20_090000_create_message_threads_tables`: `message_threads`,
`thread_messages`. Reversibile.

## Test

`tests/Feature/Messaging/MessageThreadTest.php` — 24 test: la palla che passa
da un lato all'altro, il visualizzatore che legge e non scrive, il filo di
un'altra azienda che non esiste, il cliente che non chiude, il pallino che non
si accende sul proprio messaggio, il limite dei dieci, l'ordine del quadro, e
l'innesto della posta (mittente sconosciuto, provenienza del primo messaggio,
marcatore di un'altra azienda).

## Dove guardare nel codice

| Cosa | Dove |
|---|---|
| Aprire, rispondere, chiudere | `app/Services/Messaging/MessageThreadService.php` |
| Unico punto di scrittura di un messaggio | `MessageThreadService::append()` |
| Import della posta | `app/Services/Messaging/InboundMailImporter.php` |
| Contratto della sorgente | `app/Services/Messaging/Contracts/InboundMailSource.php` |
| Sorgente non collegata | `Sources/NullInboundMailSource.php` |
| Comando | `app/Console/Commands/FetchInboundMail.php` |
