# Identità dall'hub FIANCA

Stato al 29/11/2026: **scritto e provato con un hub finto, spento in
produzione.** Si accende con `FIANCA_HUB_ACCESSO=true` dopo i passi in fondo.

**Stessa logica di Contract** (decisione del 29/11/2026): un'installazione di
Growth per cliente FIANCA, con la credenziale d'installazione nel `.env`; le
persone si creano e si tolgono sul cruscotto FIANCA, Growth assegna solo ruolo
e azienda.

Il riferimento è il contratto di integrazione dell'hub
(`FIANCA-HUB/documenti/CONTRATTO_INTEGRAZIONE.md`, §2, §4, §4bis, §5, §6). La
regola in una riga: **l'hub sa chi sei, per chi lavori e se puoi entrare;
Growth sa cosa sai fare e cosa vedi.**

## Cosa decide chi

| | Hub FIANCA | Growth |
|---|---|---|
| Chi è la persona | sì (`/api/auth/io`) | copia locale, chiave `hub_utente_id` |
| Password, reimpostazione | sì, solo lì | niente: nessuna rotta, nessuna colonna usata |
| Secondo fattore | sì (obbligatorio per lo staff FIANCA) | niente: il 2FA locale si spegne |
| Licenza e abilitazione | sì (`/api/licenza/verifica`) | ubbidisce |
| Creare e togliere persone | sì, dal cruscotto (`/cruscotto/persone`) | niente: chi entra la prima volta compare qui |
| Ruolo | lo trasporta (`verifica.ruolo`) | lo assegna dalla pagina Utenti |
| Di chi è l'installazione | la credenziale d'installazione | `FIANCA_HUB_CLIENTE_ID` o l'anagrafica |
| Studio | il cliente che ha la licenza | `tenants.hub_cliente_id` |
| Azienda seguita, assegnazioni | — | solo locale |

## L'accesso

`POST /login` → `HubSessionController`:

1. `POST /api/auth/login`. Prima si guarda `serve` (secondo fattore), poi
   `access_token`. `401` credenziali, `403 totp_da_attivare` (con il
   collegamento alla pagina di sicurezza dell'hub), `403` utenza spenta.
2. Se serve: pagina `Auth/HubTotp`, `POST /api/auth/totp`. La sfida sta in
   sessione, non nella pagina. Codice errato resta sulla pagina; sfida
   scaduta, sconosciuta o tentativi finiti ricominciano dalla password, con
   frasi diverse.
3. `GET /api/auth/io` e `GET /api/licenza/verifica`. `autorizzato: false`
   (licenza) e `abilitato: false` (persona) hanno messaggi diversi.
4. La riga locale (`HubAuthenticator::rigaLocale`): si cerca per
   `hub_utente_id`. Se non c'è, **una volta sola** si aggancia l'utente con la
   stessa email e senza `hub_utente_id` (chi c'era prima dell'hub), poi la
   chiave è l'id. Il ruolo arriva da `verifica.ruolo` se è un ruolo di Growth;
   una parola sconosciuta lascia il ruolo di prima (un utente nuovo resta
   «in attesa di abilitazione»). Lo staff FIANCA diventa superamministratore.
5. Lo studio: quello già legato a `cliente.id`; altrimenti quello della
   persona agganciata (così lo studio esistente si lega al suo cliente al
   primo accesso del suo amministratore); altrimenti uno nuovo con la
   ragione sociale.

I gettoni stanno **in sessione** (`HubSession`), mai a database. La password
non si salva e non si registra.

## Restare dentro

`EnsureHubSession`, primo middleware dopo l'autenticazione:

- ogni **5 minuti** (o a gettone scaduto) ripassa da `verifica`;
- un `401` prova **un** rinnovo (`/api/auth/refresh`), poi chiude;
- persona spenta, password reimpostata, 2FA cambiato, licenza decaduta,
  accesso tolto → la sessione si chiude e si torna al login con una frase,
  non con un errore;
- hub irraggiungibile → si lascia lavorare chi è già dentro e si riprova
  (un guasto dell'hub non deve diventare un guasto di Growth);
- una sessione aperta con la password locale prima dell'accensione si chiude
  subito;
- un **cliente locale** (`User::isLocalClient()`: ruolo `client`, senza
  identità hub, con password) non passa di qui — non ha un gettone da
  verificare — ma resta soggetto a `sessioni_valide_da`, confrontata con l'ora
  d'accesso tenuta in sessione. L'eccezione è sul confine stretto, non sulla
  sola assenza del gettone: l'accesso d'emergenza (superadmin locale, id 1) ha
  gettone nullo ma NON è un cliente, e lasciarlo passare salterebbe anche il
  secondo fattore.

All'uscita il gettone torna all'hub (`/api/auth/logout`).

## Le persone

Con l'interruttore acceso lo **staff** vive sull'hub: «Nuovo utente», gli
inviti di staff e l'eliminazione rimandano al cruscotto FIANCA
(`/cruscotto/persone`), dove la persona riceve l'invito e sceglie la password.
Al primo accesso compare nella pagina Utenti e prende il ruolo di Growth
dall'abilitazione (altrimenti resta «in attesa di abilitazione»). Assegnare
ruolo e azienda non chiama l'hub.

I **clienti finali** non stanno sull'hub: non fanno parte dell'organizzazione.
Si invitano **da Growth** (modulo Utenti o scheda azienda), scelgono la
password accettando l'invito e accedono con quella — restano utenti **locali**
(`User::isLocalClient()`: ruolo `client`, `hub_utente_id` nullo, password).
Decisione del 21/12/2026. Con l'hub acceso da Growth si può invitare solo il
ruolo `client`; lo staff no, nemmeno rispedendo un vecchio invito. L'azienda
dell'invito dev'essere dello studio di chi invita. Un cliente locale non
diventa staff da Utenti finché non è agganciato all'hub. Conseguenza: i clienti
locali **non hanno l'AI** nella loro area (serve il gettone di una persona
dell'hub) — vedi «L'AI dall'hub».

## L'installazione e le revoche

Un'installazione per cliente, la credenziale d'installazione (`fianca_ins_…`,
generata dal cliente su `/cruscotto/anagrafica`) nel `.env`:

- **`fianca:hub-revoche`, ogni minuto**: `GET /api/revoche?dopo=<segnalibro>`;
  a chi è nell'elenco si scrive `users.sessioni_valide_da`, e le sessioni
  aperte prima si chiudono alla richiesta successiva. Il segnalibro resta
  fermo se l'hub non risponde. Nel registro va solo il numero.
- **`fianca:hub-sincronizza`, alle 03:20**: `GET /api/cliente/anagrafica`;
  ragione sociale e partita IVA vanno sullo studio legato al cliente (o
  sull'unico studio non ancora legato), e l'id del cliente resta in cache.
- **Chi può entrare**: solo le persone del cliente di questa installazione
  (`FIANCA_HUB_CLIENTE_ID`, o l'id letto dall'anagrafica). La chiave del
  modulo è la stessa per tutte le installazioni di Growth: senza questo
  controllo la persona di un altro cliente, con la sua licenza, entrerebbe
  qui. Lo staff FIANCA entra sempre. Finché l'installazione non sa di chi è
  (nessuno dei due) non si blocca nessuno.

## Cosa sparisce con l'interruttore acceso

Le rotte di registrazione, password dimenticata e reimpostazione non vengono
registrate (`routes/auth.php`): lo staff rimette la password sull'hub, e una
seconda strada verso la stessa password sarebbe la prima a divergere. Niente
reset via broker nemmeno per i clienti locali — chi dimentica la password si fa
rispedire l'invito dallo studio.

Restano invece l'**accettazione dell'invito** e il **cambio password**: sono
la porta dei clienti locali, dove scelgono la loro password di Growth. Il 2FA
locale e il cambio password obbligatorio non intervengono sullo staff, ma
tornano attivi per i clienti locali (`isLocalClient()`). Dal profilo dello
staff spariscono cambio password ed eliminazione dell'account, sostituiti dai
collegamenti all'hub.

## Configurazione

```dotenv
FIANCA_HUB_ACCESSO=false        # l'interruttore
FIANCA_HUB_URL=https://fianca.it
FIANCA_MODULO_CODICE=growth
FIANCA_MODULO_CHIAVE=           # la scrive l'utente con fianca-segreto
FIANCA_INSTALLAZIONE_TOKEN=     # fianca_ins_..., dal cruscotto del cliente
FIANCA_HUB_CLIENTE_ID=          # facoltativo: l'id del cliente FIANCA di questa installazione
SESSION_ENCRYPT=true            # consigliato: in sessione ci sono i gettoni
```

## Per accenderlo in produzione

1. Growth registrato nel catalogo moduli dell'hub con codice `growth`, e la
   chiave sul server (`FIANCA_MODULO_CHIAVE`, con `fianca-segreto`).
2. Sull'hub: il cliente dello studio con una licenza `growth`, e le persone
   che oggi entrano in Growth abilitate al modulo, con **la stessa email** che
   hanno qui (serve all'aggancio). Il ruolo sull'abilitazione può restare
   vuoto: vale quello di Growth.
3. La credenziale d'installazione generata dal cliente su
   `/cruscotto/anagrafica` e messa nel `.env` (`FIANCA_INSTALLAZIONE_TOKEN`),
   poi `php artisan fianca:hub-sincronizza` per leggere l'anagrafica.
4. `FIANCA_HUB_ACCESSO=true`, `php artisan config:cache` e `route:cache`
   (le rotte cambiano con l'interruttore).
5. Primo accesso dell'amministratore dello studio: si aggancia lui e lo
   studio esistente si lega al cliente dell'hub.

Per tornare indietro basta rimettere `false`: le password locali ci sono
ancora (la colonna resta finché l'hub non è l'unica via).

## Non ancora fatto

- Logo dell'intestatario (`/api/cliente/logo`), identità visiva
  (`/api/modulo/identita`), rapporto di salute (`/api/modulo/salute`).
- `limite_aziende` di `verifica`: Growth non lo applica ancora.
- Togliere la colonna `password` e le parti locali, quando l'hub sarà l'unica
  via.

## Prove

`tests/Feature/Auth/HubAccessTest.php` (accesso, secondo fattore, rifiuti,
aggancio, cambio email, riverifica, rinnovo, uscita, nessuna rotta locale per
la password) e `tests/Feature/Security/HubInstallationTest.php` (nessuna creazione da
Growth, ruolo locale, revoche, anagrafica, persone di un altro cliente). L'hub è finto con `Http::fake`.

## L'AI dall'hub (29/11/2026)

Con l'accesso dall'hub acceso **l'AI passa sempre dall'hub**, come in Sales
(`AVVISO_MODULI_ai.md`, aggiornamento del 29/11/2026): `AiGateway` sceglie
`HubAiProvider` qualunque cosa dica `FIANCA_AI_PROVIDER`, e nessuna chiave del
fornitore serve sul server. Il gateway continua a fare quello che faceva:
mascheramento dei dati personali, consenso del cliente per i documenti,
limite per utente, registro delle interazioni.

- **Chi paga è una persona.** Dalle pagine: il gettone di chi è collegato
  (`POST /api/ai/esegui`). Dai lavori in coda: la delega che la persona ha
  dato mettendo il lavoro in coda (`conAiDiChiLoChiede()`, `POST
  /api/ai/delega`, 4 ore, 2 €), usata su `/api/ai/delegato/esegui` e
  restituita a fine lavoro. I lavori con la delega sono `ShouldBeEncrypted`.
  Senza gettone né delega non si chiama l'hub (`hub_no_person`).
- **Nessuna AI pianificata.** Il radar delle 06:40 gira senza schede e le
  visure da Drive si avviano a mano: l'AI si usa solo su richiesta.
- **Documenti.** PDF, PNG e JPEG vanno come blocchi; DOCX e testo diventano
  testo qui (`DocxText`); il vecchio `.doc` si rifiuta con la frase «caricalo
  in PDF o DOCX». Massimo 20 MB in tutto e 40 blocchi per richiesta, fermati
  prima di chiamare l'hub. Con i file si aspetta fino a 200 s.
- **Esiti**, ciascuno con la sua frase e nessuno riprovato in ciclo:
  `403 non_abilitata` (si attiva dal cruscotto), `402` (credito), `429`
  (tetto, o tetto della delega), `422` (documento rifiutato), `401
  delega_non_valida`, `503` (riprova).
- **Stato.** `GET /api/ai/stato`, tenuto 5 minuti: lo usa «Da dove partire».
- Nel registro dell'AI non va il testo della risposta dell'hub oltre a quello
  che il gateway registrava già; nel grezzo restano solo i numeri del consumo.

Lavori con la delega: lettura dell'estratto conto, piano di progetto dal
contratto, analisi di una pratica chiusa, ridisegno dell'organigramma, giro
del radar avviato a mano, lettura della visura da Drive.
