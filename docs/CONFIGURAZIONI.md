# Area Configurazioni

Pagina riservata all'amministratore (menu **Configurazioni**, rotta
`/configurazioni`) per gestire dall'interfaccia ciò che prima richiedeva di
aprire il file `.env` sul server.

## Cosa si configura

| Sezione | Contenuto |
|---|---|
| Posta elettronica (SMTP) | modalità di invio, host, porta, cifratura, utente, password, mittente |
| Claude (Anthropic) | chiave API e modello |
| Gemini (Google) | chiave API e modello |
| Comportamento AI | provider, regione di elaborazione, mesi di conservazione dei log AI |
| Accessi degli utenti | registrazione pubblica, durata inviti, durata sessione, separazione per studio |

Ruoli e assegnazione dei clienti **non** stanno qui: si gestiscono nella
pagina **Utenti**, perché riguardano le singole persone e non la piattaforma.

## Come funziona la precedenza

```
valore salvato nel pannello  →  valore nel file .env  →  default del file config
```

Una voce vuota nel pannello eredita il `.env`. La tabella `app_settings`
contiene **solo le vere personalizzazioni**: se si salva un valore identico a
quello del `.env`, la riga non viene creata (o viene rimossa). Per ogni campo
l'interfaccia indica da dove arriva il valore in vigore — *impostato qui*,
*da file .env*, *non configurato* — e offre un comando **ripristina .env**.

Conseguenza pratica: la piattaforma funziona identica a tabella vuota, e il
passaggio dal `.env` al pannello si può fare una voce alla volta.

## Trattamento dei segreti

- Le password e le chiavi API sono cifrate con la `APP_KEY` (colonna
  `is_encrypted`). A database non è presente il valore in chiaro.
- **Nessun endpoint restituisce un segreto al frontend.** La pagina mostra
  una maschera (`••••••••••••1234`) e un'indicazione di "chiave configurata".
  Il test `SettingsTest::test_i_segreti_non_arrivano_mai_al_frontend` presidia
  questa garanzia.
- Un campo segreto inviato vuoto significa **non modificare**: rispedire il
  form senza ridigitare la password non la cancella.
- I log registrano *quali* chiavi sono state modificate e da chi, mai il
  valore. Dal passaggio successivo la tracciatura passerà da `audit_logs`.
- Se la `APP_KEY` cambia, i valori cifrati diventano illeggibili: vengono
  ignorati con un warning nel log e si torna al `.env`. **Non ruotare la
  `APP_KEY` senza prima aver riportato le chiavi nel `.env`.**

## Verifiche integrate

- **Invia email di prova** — manda un messaggio all'indirizzo dell'admin
  collegato, usando la configurazione in vigore. Con modalità *solo log* il
  messaggio finisce nel file di log e la pagina lo dice esplicitamente.
- **Verifica chiave Claude / Gemini** — interroga l'elenco dei modelli del
  provider. È una chiamata di sola lettura: nessun contenuto generato,
  nessun costo di token. Entrambe le verifiche passano dalla verifica TLS
  centralizzata (`App\Support\TlsVerification`) e sono limitate a 6
  tentativi al minuto.

## Aggiungere una nuova impostazione

Tutto parte da un'unica riga nel registro
`app/Support/Settings/SettingsRegistry.php`:

```php
new SettingDefinition(
    key: 'ai.claude.model',          // chiave in app_settings
    group: 'ai_claude',              // sezione della pagina
    label: 'Modello',
    type: 'select',                  // text|password|email|number|boolean|select
    rules: ['nullable', 'string', 'max:100'],
    options: ['claude-opus-5' => 'Claude Opus 5 (consigliato)'],
    configPath: 'services.claude.model',  // dove si applica a runtime
    help: 'Testo di aiuto mostrato sotto il campo.',
    secret: false,                   // true => cifrata e mascherata
),
```

Da quella riga derivano automaticamente: il campo nel form Vue, le regole di
validazione, il mascheramento, l'applicazione a runtime e il comando di
ripristino. **Non serve toccare controller né pagina Vue.**

Il test `test_il_registro_e_coerente` controlla chiavi duplicate, gruppi
inesistenti e select senza opzioni; `test_ogni_impostazione_punta_a_una_configurazione_esistente`
verifica che ogni `configPath` corrisponda a un file di configurazione reale.

## Come i valori arrivano al codice esistente

`App\Services\Settings\SettingsApplier` gira una volta per richiesta,
all'avvio dell'applicazione, e riversa le impostazioni personalizzate nella
configurazione Laravel. Da quel momento il resto del codice continua a
leggere `config('services.gemini.api_key')` come ha sempre fatto, senza
sapere che esiste un pannello.

Se la tabella non esiste ancora (prima migrazione) o la decifratura fallisce,
l'applicazione parte comunque con i valori del `.env` e scrive un warning.

## Note per il go-live

- `access.registration_enabled` deve restare **disattivata**; `deploy-check
  --production` fallisce se la trova attiva nel `.env`.
- La modalità di invio deve essere **SMTP**: con *solo log* nessun invito
  raggiunge i clienti.
- `access.tenancy_enforced` si attiva solo quando la piattaforma serve più
  studi: filtra tutti i dati per studio di appartenenza.
- Le chiavi API conviene spostarle dal `.env` al pannello: restano cifrate e
  non compaiono in backup di file o copie della cartella.

## Identità: prodotto, titolare del software, studio

Nella piattaforma convivono tre nomi che non vanno confusi. Sono tutti
configurabili: **nessuno è scritto nel codice**, e un test
(`tests/Feature/Branding/ProductBrandingTest.php`) fallisce se qualcuno li
reintroduce a mano nelle pagine.

| Soggetto | Dove si configura | Dove appare |
| --- | --- | --- |
| **Prodotto** — il nome con cui la piattaforma si presenta | `config/fianca.php` → `product` (`FIANCA_PRODUCT_*`) | login, intestazione, titolo del browser, piè di pagina dei documenti |
| **Titolare del software** — chi sviluppa la piattaforma | `config/fianca.php` → `software_owner` (`FIANCA_SOFTWARE_OWNER_*`) | attribuzione discreta nel footer dell'interfaccia e dei PDF |
| **Studio** — chi eroga il servizio al cliente finale | `config/owner_company.php` (`OWNER_COMPANY_*`) | intestazione dei documenti, dati fiscali, riferimenti di contatto |

Oggi: prodotto **FIANCA Growth** (ecosistema FIANCA), software di **Growth
Solution Technology**, servizio erogato da **P.A.N. Srls**.

Perché tenerli separati: lo studio è il soggetto che il cliente vede sui
documenti e che risponde del servizio; il titolare del software è un soggetto
giuridico diverso. Tenerli in due config distinte è ciò che permette, il
giorno in cui la piattaforma serve un secondo studio, di cambiare solo
`OWNER_COMPANY_*` senza toccare una riga di codice.

`APP_NAME` resta separato da `FIANCA_PRODUCT_NAME` perché viene usato anche
come nome del mittente delle email: in genere coincidono, ma non devono.

**I campi vuoti non vengono mostrati.** Partita IVA, PEC, sito del titolare
del software hanno default vuoti: meglio un'informazione assente che una
inventata su un documento che il cliente archivia.

### Palette

I colori del prodotto stanno in `tailwind.config.js` sotto
`theme.extend.colors.fianca`. **I valori attuali sono provvisori** (indaco di
Tailwind) in attesa del brand kit FIANCA. Le pagine usano le classi
`*-fianca-*`: quando arriva il kit si cambiano i dieci valori in un punto
solo, senza toccare le pagine.

### Cosa NON è stato rinominato, e perché

Il rename è di facciata, non strutturale. Restano `pan4a`:

- i namespace PHP e la cartella del progetto — rinominarli romperebbe ogni
  riferimento senza alcun beneficio per l'utente;
- le tabelle e le colonne del database;
- i percorsi `storage/app/pan4a/*` e `/storage/pan4a/branding/*` — ci sono
  dentro file già caricati;
- la chiave `localStorage` `pan4a_survey_draft_<id>` — rinominarla
  **scarterebbe le bozze di rilevazione** che gli operatori hanno in corso
  offline;
- la nota storica «Ascolto PAN4A giugno 2026» nell'importatore dei processi:
  è il verbale di un incontro realmente avvenuto con quel nome.
