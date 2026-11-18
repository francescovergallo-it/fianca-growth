# Struttura societaria: soggetti, partecipazioni, ATECO, unità locali

Quattro buchi del modello dati chiusi insieme, perché rispondono alla stessa
domanda — *chi è questa impresa* — e perché ognuno da solo non bastava.

---

## 1. Amministratori e soci

**Il motivo per cui la tabella esiste è una colonna**:
`identity_document_expires_at`.

I documenti d'identità di amministratori e soci sono obbligatori in quasi ogni
bando. Finora finivano in archivio come documenti dell'azienda, senza sapere
**di chi** fossero né quando scadessero. Scaduto uno, la domanda si ferma — e
ci si accorge il giorno della presentazione, quando rifare un documento
richiede settimane.

### I ruoli sono colonne, non righe

`is_legal_representative`, `is_administrator`, `is_shareholder` sulla stessa
riga. La stessa persona è quasi sempre amministratore **e** socio: con una riga
per ruolo il suo documento andrebbe inserito due volte, e basta aggiornarne uno
per ritrovarsi due scadenze diverse sulla stessa persona.

La **quota si registra solo per i soci**. Una percentuale su chi non è socio
non somma con le altre, e il totale delle quote è il controllo più immediato
che si ha su questi dati.

### Tre stati, non due

| Stato | Cosa significa |
|---|---|
| **scaduto** | la data è passata |
| **in scadenza** | entro 60 giorni |
| **senza scadenza registrata** | non sappiamo niente |

Il terzo è separato dagli altri di proposito: confonderlo con «valido» produce
il peggiore dei tre errori — un documento di cui non sappiamo niente trattato
come buono. Un documento che scade **oggi** non è scaduto: scade alla fine del
giorno, e segnalarlo come scaduto manderebbe a rifare un documento valido.

### L'avviso

`AlertType::IdentityDocumentExpiring` e `IdentityDocumentExpired`, distinti da
quelli sui documenti dell'azienda perché il messaggio deve dire **di chi** è il
documento: «carta d'identità scaduta» su un'azienda con quattro soci non dice a
chi telefonare.

Al cliente si scrive **solo quando è già scaduto**. Prima della scadenza è
lavoro nostro ricordarlo; dopo, serve che il documento arrivi.

Chi non ha una scadenza registrata **non genera avviso**: sarebbe un avviso su
un'assenza di dato, che si moltiplica per ogni anagrafica incompleta e insegna
a ignorare la campanella. Quel buco si vede sulla scheda.

---

## 2. Partecipazioni

`client_participations`: la società A possiede una quota della società B.

È il presupposto del **dimensionamento d'impresa aggregato**. Senza questa
tabella le imprese associate e collegate non si possono nemmeno registrare,
quindi il calcolo non era rimandato: era impossibile.

### Quello che il sistema NON fa, e lo scrive

Non classifica la partecipazione in autonoma / associata / collegata, e non
somma niente. Le soglie (<25%, 25-50%, >50%) sono **[DA VALIDARE]**: la
consulente fornirà regole e foglio di calcolo. E la classificazione non dipende
solo dalla percentuale — esistono controllo di fatto, patti parasociali,
diritti di voto diversi dalle quote. Una classificazione automatica su un solo
numero sarebbe una risposta inventata a una domanda normativa.

`relation_type` esiste come colonna, ma lo scrive una persona.

### La riga non collegata

`participated_client_id` è nullable, e la pagina lo dichiara.

La nota integrativa dà nome e quota. Per il calcolo aggregato servono i bilanci
della partecipata, cioè anagrafarla e leggerne la visura — e non succede nello
stesso momento. Una riga non collegata **documenta il legame ma non alimenta
nessun calcolo**.

È la differenza fra «lo sappiamo» e «lo possiamo calcolare», e va detta: una
partecipazione che compare in pagina fa credere che se ne sia tenuto conto nel
dimensionamento. La scheda scrive quante non sono collegate e quali.

### Un'azienda non partecipa se stessa

Controllo esplicito. Senza, il giorno in cui il calcolo aggregato esisterà
sommerebbe l'azienda a se stessa: fatturato doppio, classe dimensionale
sbagliata, nessun errore a video.

La partecipazione si vede **dai due lati**: sulla partecipante e sulla
partecipata. Il dimensionamento aggregato guarda in entrambe le direzioni, e
chi possiede chi cambia il conto.

---

## 3. ATECO: quello della visura e quello vero

Le società non aggiornano il codice quando l'attività cambia, e quello reale
emerge dal colloquio col cliente o dalle fatture.

| Campo | Cosa contiene |
|---|---|
| `clients.ateco_code` | il codice **come da visura** |
| `clients.ateco_effective_code` | quello **effettivo**, quando differisce |
| `client_ateco_codes` | i secondari, dell'azienda o di una sua unità locale |

Il codice della visura **non viene sovrascritto**: la discrepanza fra i due è
essa stessa un'informazione, e in sede di controllo la domanda «perché avete
dichiarato un codice diverso dalla visura» vuole una risposta.

Una tabella e non una colonna JSON per i secondari: il matching li interroga, e
un confronto dentro un JSON non usa indici.

### Cosa cambia nel matching

`OpportunityMatcher` confronta ora **tutti** i codici dell'impresa — visura,
effettivo, secondari, unità locali — invece del solo codice di visura. Prima
scartava misure adatte senza che nessuno capisse perché.

Inclusione ed esclusione sono **asimmetriche**, di proposito:

- **inclusione**: basta un codice ammesso;
- **esclusione**: basta un codice escluso.

Se una sola delle attività è fra quelle escluse dal bando, il bando esclude
l'impresa. Trattarla come l'inclusione proporrebbe una misura inaccessibile, e
il diniego arriverebbe dopo settimane di lavoro.

Il motivo mostrato dice **quale** codice ha fatto match: «codice ATECO fra
quelli ammessi» senza dire quale, su un'azienda con tre codici, non si può
verificare.

---

## 4. Unità locali

`client_sites` guadagna quattro gruppi di campi.

**`region`** — è il campo che rende possibile il match regionale. I bandi
regionali guardano **dove si fa l'investimento**, non dove è la sede legale.
Un'azienda con sede a Taranto e stabilimento in Basilicata, prima, non vedeva
nessun bando lucano — e nessuno si accorgeva del motivo, perché il risultato è
semplicemente una misura in meno nell'elenco.

Dichiarata e non dedotta dalla provincia: la deduzione funziona finché la
provincia è nella mappa di conversione, e le unità locali stanno spesso dove la
mappa non arriva.

**`ateco_code`** sull'unità — un'attività non prevalente sull'azienda può
esserlo su una singola unità.

**`site_use`** — produzione, deposito, uffici, punto vendita, laboratorio.

**Titolo di disponibilità** (`availability_title`, `availability_starts_at`,
`availability_ends_at`, `availability_document_id`) — proprietà, locazione,
comodato, leasing. Con le date, perché un contratto d'affitto che scade prima
della fine dell'investimento è un problema di ammissibilità, e lo si scopre in
istruttoria se non sta scritto da nessuna parte.

---

## 5. Oggetto sociale

`clients.business_purpose`, da statuto o atto costitutivo, con il documento di
origine. Contiene tutte le attività esercitabili: è quello che si legge quando
un bando chiede se l'impresa «può» fare una certa cosa, e la risposta non sta
nell'ATECO.

---

## Ogni dato ha una fonte

Tutte le tabelle nuove hanno `source` e `source_document_id`. Senza, fra sei
mesi nessuno sa se quella quota è stata letta da una visura o detta al
telefono — e la differenza conta quando l'ente chiede conto di un dato
dichiarato.

---

## Cosa resta da fare

| Cosa | Perché non è qui |
|---|---|
| Calcolo dimensionale **aggregato** | soglie e regole [DA VALIDARE]: vedi `docs/VALIDAZIONE_SERENA.md` |
| **DSCR** | formula e trattamento del leasing [DA VALIDARE] |
| Estrazione AI dei soggetti dalla visura | la visura si legge già: resta da mappare amministratori e soci su `client_people` |
| Interfaccia per unità locali e ATECO secondari | i campi esistono e il matching li usa; il form di modifica arriva con la scheda azienda estesa |

---

## Come si verifica

`tests/Feature/Grants/CompanyStructureTest.php`:

| Test | Cosa presidia |
|---|---|
| tre stati diversi | scaduto / in scadenza / senza scadenza non si confondono |
| scade oggi | non è ancora scaduto |
| quota solo ai soci | una percentuale su un non-socio non viene salvata |
| documento di un'altra azienda | rifiutato in validazione |
| partecipazione non collegata | contata e nominata nel riepilogo |
| azienda che partecipa se stessa | rifiutata |
| rapporto non dedotto | il 70% non diventa «collegata» da solo |
| soggetto di un'altra azienda | 404 via `scopeBindings()` |
