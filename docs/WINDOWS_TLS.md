# Verifica TLS su Windows senza disattivarla

## Il problema

PHP su Windows non arriva con un elenco di autorità di certificazione.
Senza quell'elenco, ogni chiamata HTTPS verso Gemini o Google Drive fallisce
con un errore del tipo:

    cURL error 60: SSL certificate problem: unable to get local issuer certificate

La scorciatoia è disattivare la verifica (`GEMINI_SSL_VERIFY=false`), ed è
quello che era stato fatto in questo progetto. Ma così la connessione non è
più protetta: chi si trova in mezzo alla rete può leggere e modificare i dati
scambiati, comprese le chiavi API e i documenti dei clienti. Non va fatto, e
in produzione il codice ora ignora quel valore e forza la verifica.

La soluzione è dare a PHP l'elenco delle autorità, cioè un **CA bundle**.

---

## Procedura

### 1. Scaricare il CA bundle

Scaricare `cacert.pem` dal sito di curl (è il bundle di Mozilla, aggiornato
periodicamente):

    https://curl.se/ca/cacert.pem

Salvarlo in una cartella stabile, fuori dal progetto. Per esempio:

    C:\php\extras\ssl\cacert.pem

> Va riscaricato una volta all'anno circa, quando le autorità cambiano.

### 2. Scegliere come usarlo

Bastano **l'opzione A oppure la B**. La A vale per tutto PHP sulla macchina,
la B solo per questa applicazione.

#### Opzione A — configurare `php.ini` (consigliata)

Trovare il file di configurazione:

    php --ini

Aprire il `php.ini` indicato e impostare le due direttive (togliendo il `;`
iniziale se sono commentate):

    curl.cainfo = "C:\php\extras\ssl\cacert.pem"
    openssl.cafile = "C:\php\extras\ssl\cacert.pem"

Riavviare i processi PHP: il server (`php artisan serve`) e il worker delle
code (`php artisan queue:work`). In IIS o Apache riavviare il servizio.

Verifica:

    php -r "var_dump(ini_get('curl.cainfo'));"

#### Opzione B — variabile d'ambiente dell'applicazione

Nel file `.env`:

    FIANCA_CA_BUNDLE="C:\php\extras\ssl\cacert.pem"

Il percorso può essere assoluto oppure relativo alla radice del progetto.
L'applicazione lo passa a Guzzle come opzione `verify`, e vale sia per le
chiamate dirette (Gemini) sia per il client `google/apiclient` (Drive e
Workspace).

Se il file indicato non esiste, l'applicazione lo segnala nel log e torna al
comportamento normale (verifica attiva con il CA di sistema).

### 3. Togliere le variabili che disattivano la verifica

Nel `.env` rimuovere o mettere a `true`:

    GEMINI_SSL_VERIFY=true
    GOOGLE_WORKSPACE_SSL_VERIFY=true

Poi:

    php artisan config:clear

### 4. Provare

Una chiamata che passa da Gemini (per esempio l'estrazione di una visura) o
da Drive deve funzionare senza errori di certificato. In caso di dubbio:

    php -r "var_dump(file_get_contents('https://generativelanguage.googleapis.com/'));"

---

## Come si comporta l'applicazione

Tutto passa da `App\Support\TlsVerification`:

| Situazione | Risultato |
|---|---|
| `FIANCA_CA_BUNDLE` impostata e file presente | verifica attiva con quel bundle |
| `FIANCA_CA_BUNDLE` impostata ma file assente | warning nel log, si prosegue con il CA di sistema |
| `*_SSL_VERIFY` non impostata | verifica attiva (è il default) |
| `*_SSL_VERIFY=false` fuori produzione | verifica disattivata, warning nel log |
| `*_SSL_VERIFY=false` **in produzione** | **ignorata**: verifica forzata attiva, warning nel log |

In produzione `scripts/deploy-check` fallisce se trova una variabile
`*_SSL_VERIFY=false` nel `.env`.

## Perché non basta "funziona in locale"

Una verifica disattivata in sviluppo nasconde problemi che si presentano solo
in produzione (certificati scaduti, proxy aziendali, intercettazioni). Tenerla
attiva anche in locale, con il CA bundle, significa provare la stessa
configurazione che andrà online.
