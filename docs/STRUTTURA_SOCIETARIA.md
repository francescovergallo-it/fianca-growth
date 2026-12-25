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

---

## 6. Dati di gruppo: associate e collegate

Dal 26/11/2026 la piattaforma **aggrega**, con le regole validate
(`CompanyAggregationService`).

### La sequenza

1. per ogni partecipazione, a monte **e** a valle, si prende la percentuale
   **più alta** fra capitale e diritti di voto;
2. si classifica: **collegata** se c'è controllo — e tre delle quattro
   relazioni non dipendono dalla percentuale — altrimenti **associata** se
   ≥ 25%, altrimenti ininfluente;
3. dati di gruppo = propri + **100%** di ogni collegata + **quota %** di ogni
   associata di primo livello;
4. le soglie si applicano al risultato.

### Le quattro cose che mancavano nei dati

| Dato | Perché serve |
|---|---|
| `direction` | si registrava solo cosa il cliente possiede. Senza le partecipazioni **in entrata**, un cliente controllato da una grande impresa risultava autonomo, restava micro e la domanda cadeva in istruttoria |
| `voting_percent` | conta la percentuale più alta fra capitale e voti: una quota del 20% con voto maggiorato dà il controllo, e col solo capitale risultava «ininfluente» |
| `is_public_entity` | dal 25% in entrata l'impresa **non è PMI**, fuori da qualunque formula |
| `investor_exception` | fino al 50% venture capital, business angel, università e gli altri **non** rendono associata l'impresa: senza il flag un fondo al 30% gonfiava i dati di gruppo e faceva perdere l'agevolazione a chi ne ha diritto |

### Quello che il calcolo non fa, e perché

**L'aggregazione incompleta non classifica.** Se di una collegata manca il
bilancio — non è un cliente della piattaforma, o non ha un esercizio
utilizzabile dello stesso anno — il totale di gruppo è più basso del vero.
Usarlo per classificare ricreerebbe l'errore di partenza *con l'aggravante di
sembrare calcolato*. In quel caso: `complete: false`, l'elenco di chi manca, e
la classe resta quella della singola impresa, dichiarata come tale.

**Si aggrega sullo stesso esercizio.** Sommare il 2025 di una società al 2023
di un'altra darebbe un totale che non esiste.

**Non sovrascrive la classificazione scritta da una persona.** Quando il
calcolo dice «ininfluente» e l'operatore ha scritto «collegata», si dicono
**entrambe**: lui può sapere di un patto fra soci che il sistema non vede, ma
tacere la differenza sarebbe peggio.

**Non deduce i rapporti tramite persone fisiche.** Due imprese controllate
dalla stessa persona sono collegate *se operano su mercati contigui*, e il
criterio del DM (stessa divisione ATECO, oppure una fattura all'altra ≥ 25% del
fatturato) richiede dati su imprese che non sono nostre. Si **segnala** la
domanda al socio rilevante invece di inventare un collegamento.

**I voti non dichiarati non si assumono uguali alle quote.** Spesso è vero, non
sempre; e assumerlo farebbe sembrare verificata una classificazione che non lo
è. Si usa il capitale e si dice che i voti non sono dichiarati.

*Fonte: Allegato I Reg. (UE) 651/2014 artt. 3, 4, 6; DM 18/04/2005 art. 3;
Guida dell'utente alla definizione di PMI (2020), pp. 16-23. Test:
`tests/Feature/Grants/CompanyAggregationTest.php` (17 test).*

---

## 7. La regola dei due esercizi consecutivi

La qualifica di PMI si acquisisce o si perde **solo** su due esercizi
consecutivi. Il sistema guardava il solo ultimo bilancio e sbagliava in due
direzioni: un'azienda cresciuta in un anno si presentava con l'intensità più
bassa (ci perdeva); una appena rientrata risultava PMI quando non lo era (la
domanda cade).

La classe resta quella dell'ultimo esercizio e si dichiara il
**consolidamento**. Non decide al posto di una persona perché l'eccezione
conta: per fusione, acquisizione o ingresso in un gruppo il cambio è
**immediato**, e il sistema non sa se c'è stata.

*Fonte: Allegato I art. 4 par. 2-3. Test:
`tests/Feature/Grants/CompanySizeConsolidationTest.php`.*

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
| **DSCR** | formula e trattamento del leasing: nessuna norma li fissa, è una decisione dello studio — vedi `docs/VALIDAZIONE_NORMATIVA.md` § 3 |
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
