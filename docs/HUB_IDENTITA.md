# Identità dall'hub FIANCA

Stato al 29/11/2026: **scritto e provato con un hub finto, spento in
produzione.** Si accende con `FIANCA_HUB_ACCESSO=true` dopo i passi in fondo.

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
| Creare persone | sì: invito senza password | chiede l'invito (`POST /api/cliente/utenti`) |
| Ruolo | lo conserva sull'abilitazione | lo decide e lo scrive (`PUT …/abilitazione`) |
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
  subito.

All'uscita il gettone torna all'hub (`/api/auth/logout`).

## Le persone

Con l'interruttore acceso `UserProvisioningService`:

- **crea / invita** → `POST /api/cliente/utenti {nome, email, ruolo}`; l'hub
  manda l'invito per la password, qui resta la riga con ruolo, studio,
  azienda (clienti) e assegnazioni (operatori, visualizzatori). Growth non
  manda email;
- **cambio di ruolo** → `PUT /api/cliente/utenti/{id}/abilitazione`;
- **eliminare** → `DELETE …/abilitazione`: spegne Growth per quella persona,
  l'utenza FIANCA resta per gli altri programmi;
- **link per la password** → non c'è: rimanda a `/password/dimenticata`.

L'hub accetta queste chiamate solo da chi è **amministratore** del cliente
sull'hub (`io.amministratore`): non è il ruolo «Amministratore studio» di
Growth. Le pagine lo dicono e linkano `/cruscotto/persone`. I rifiuti
(`non_amministratore`, `email_altrove`, `ultimo_amministratore`, `429`…)
diventano frasi (`HubPeople`).

## Cosa sparisce con l'interruttore acceso

Le rotte di registrazione, password dimenticata, reimpostazione, accettazione
inviti, conferma e cambio password non vengono registrate (`routes/auth.php`).
Il 2FA locale e il cambio password obbligatorio non intervengono. Dal profilo
spariscono cambio password ed eliminazione dell'account, sostituiti dai
collegamenti all'hub.

## Configurazione

```dotenv
FIANCA_HUB_ACCESSO=false        # l'interruttore
FIANCA_HUB_URL=https://fianca.it
FIANCA_MODULO_CODICE=growth
FIANCA_MODULO_CHIAVE=           # la scrive l'utente con fianca-segreto
SESSION_ENCRYPT=true            # consigliato: in sessione ci sono i gettoni
```

## Per accenderlo in produzione

1. Growth registrato nel catalogo moduli dell'hub con codice `growth`, e la
   chiave sul server (`FIANCA_MODULO_CHIAVE`, con `fianca-segreto`).
2. Sull'hub: il cliente dello studio con una licenza `growth`, e le persone
   che oggi entrano in Growth abilitate al modulo, con **la stessa email** che
   hanno qui (serve all'aggancio). Il ruolo sull'abilitazione può restare
   vuoto: vale quello di Growth.
3. Un amministratore del cliente nominato sull'hub
   (`fianca:amministratore:nomina`), per poter invitare da Growth.
4. `FIANCA_HUB_ACCESSO=true`, `php artisan config:cache` e `route:cache`
   (le rotte cambiano con l'interruttore).
5. Primo accesso dell'amministratore dello studio: si aggancia lui e lo
   studio esistente si lega al cliente dell'hub.

Per tornare indietro basta rimettere `false`: le password locali ci sono
ancora (la colonna resta finché l'hub non è l'unica via).

## Non ancora fatto

- `GET /api/revoche` e la credenziale d'installazione (§6bis): la credenziale
  è legata a una coppia (cliente, modulo), e Growth ospita più studi. Fino ad
  allora vale la riverifica ogni 5 minuti, che il contratto chiede comunque.
- Anagrafica e logo dell'intestatario dall'hub (`/api/cliente/anagrafica`,
  `/api/cliente/logo`), identità visiva (`/api/modulo/identita`), rapporto di
  salute (`/api/modulo/salute`).
- `limite_aziende` di `verifica`: Growth non lo applica ancora.
- Togliere la colonna `password` e le parti locali, quando l'hub sarà l'unica
  via.

## Prove

`tests/Feature/Auth/HubAccessTest.php` (accesso, secondo fattore, rifiuti,
aggancio, cambio email, riverifica, rinnovo, uscita, nessuna rotta locale per
la password) e `tests/Feature/Security/HubPeopleTest.php` (invito, ruolo,
spegnimento, rifiuti). L'hub è finto con `Http::fake`.
