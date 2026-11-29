# Radar bandi

Il radar porta dentro la piattaforma il programma **radar-bandi** (Python,
`C:\radar-bandi`, 18/10/2026): ogni mattina legge le fonti pubbliche della
finanza agevolata (Taranto, Puglia, nazionale), scarta quello che non è un
avviso, dà un punteggio e mette in coda il resto. Riscritto in PHP il
29/11/2026: un solo linguaggio, test PHPUnit, nessun ambiente Python da
tenere vivo sul server.

## Il principio

**Una voce del radar non è un bando del catalogo.** È quello che una pagina
web dice di sé, classificato da espressioni regolari. Entra nel catalogo solo
quando un amministratore la porta lì, e da lì segue la regola di sempre
(`FINANZA_AGEVOLATA.md`): nasce **da validare**. In più nasce **spenta**
(`is_active = false`): il matcher abbina ai clienti solo i bandi attivi, e
un avviso con date e importi estratti da una pagina web non deve arrivare a
un'opportunità prima che qualcuno l'abbia letto sull'Avviso.

## Il giro

`php artisan fianca:radar-collect --without-ai`, nello scheduler alle **06:40**: dal 29/11/2026 il giro pianificato non usa l'AI (passa dall'hub con il gettone di una persona, e si usa solo su richiesta); le schede si chiedono a mano o con «Fai il giro adesso». Come tutti i
comandi programmati, gira solo se `php artisan schedule:run` è lanciato ogni
minuto (`GO_LIVE.md` §9): il 29/11/2026 su questa macchina non lo è. Le
tabelle le crea il `migrate` dell'avvio della piattaforma.

1. **Raccoglie** dalle fonti di `config/radar.php` (35, 28 attive), con
   quattro strategie: `rss`, `wp_json`, `html` (selettori CSS),
   `html_auto` (i link che parlano di bandi). Pausa di cortesia fra due
   richieste allo stesso sito, tre tentativi.
2. **Scarta** (`RadarFilter`): voci di menu, immagini, appalti, concorsi,
   cronaca («al via il bando...»), avvisi vecchi. Su un flusso di notizie il
   titolo deve *aprire* come un avviso.
3. **Classifica** (`RadarScoring`): temi, punteggio 0-10, stato dell'avviso
   (`sospeso` vince su tutto), categoria. Sotto `FIANCA_RADAR_MIN_SCORE`
   (2,5) la voce non entra.
4. **Ricorda**: alla seconda raccolta distingue i nuovi, gli invariati e i
   **cambiati** (proroga, rettifica). Un avviso già visto che cambia torna in
   coda come «cambiato». Le voci con la scadenza passata escono dalla coda.
5. **Scheda** (`RadarEnricher`): per le voci da `FIANCA_RADAR_ENRICH_MIN_SCORE`
   (6) in su, al massimo `FIANCA_RADAR_ENRICH_DAILY_LIMIT` (20) al giorno, il
   modello estrae una scheda operativa. Passa dal **gateway AI** come ogni
   altra chiamata (mascheratura, limite, registro): nessuna chiave a parte.

Le regole sono le stesse del Python: il 29/11/2026 le due versioni sono state
confrontate sui 56 avvisi del database del radar più cinque casi limite, con
zero differenze su temi, punteggi, stati, categorie, scarti e scadenze.

## La coda: menu «Radar»

| Chi | Cosa |
| --- | --- |
| Tutto lo staff | vede la coda, le schede e lo stato delle fonti |
| Chi scrive (editor in su) | scarta (con il motivo), rimette in coda, chiede la scheda a mano |
| Admin | **porta nel catalogo** |

Portare nel catalogo crea la bozza e apre il modulo del bando. Dalla voce
entrano: nome, ente, territorio, descrizione, URL, finestra, stato (sospeso
e chiuso → chiuso) e le **categorie di bisogno** ricavate dai temi
(`RadarPromotionService::THEME_TO_NEEDS`): è la coincidenza con
`NeedCategory` che permetterà al matcher di abbinare il bando ai clienti,
una volta attivato. Importi, intensità, spese e regime **restano nelle
note**, segnati «da verificare sull'Avviso»: il catalogo regge abbinamenti e
rendicontazione, e lì un massimale sbagliato costa più di un campo vuoto.

## Provare una fonte

```
php artisan fianca:radar-collect --source=gal_magna_grecia --dry-run
```

Non salva niente, e funziona anche su una fonte spenta: è il modo per
decidere se accenderla. Una fonte che fallisce tre giri di fila compare in
giallo nella pagina: probabilmente il sito è cambiato.

## Cosa non è stato portato

- **L'elenco aziende** (`config/aziende.csv`, 69 imprese da fonti pubbliche):
  per scelta, l'abbinamento si fa sui clienti della piattaforma con il
  matcher esistente.
- **Il calendario delle scadenze ricorrenti** (`config/calendario.yaml`:
  ZES, bandi annuali): non è un radar ma un'agenda, e va deciso dove sta
  nella piattaforma (scadenze? avvisi?).
- **La dashboard HTML** (`dist/index.html`): sostituita dalla pagina Radar.
- **Le fonti difficili** restano spente come nel Python: incentivi.gov.it
  (403 agli accessi automatici, va scritto un import del suo open data),
  Invitalia (elenco in JavaScript), MIMIT (intermittente).

## Attenzione: certificati TLS su questa macchina

Il 29/11/2026 il `php.ini` di questa macchina puntava ancora al CA bundle del
computer precedente (`C:\Users\User\...\cacert.pem`, che qui non esiste):
**ogni** chiamata HTTPS da PHP fallisce con `cURL error 77`, quindi il radar
ma anche Drive e Gemini. Corretto lo stesso giorno: `curl.cainfo` e
`openssl.cafile` puntano al bundle di Git per Windows
(`C:\Program Files\Git\ucrt64\etc\ssl\certs\ca-bundle.crt`, aggiornato a ogni
aggiornamento di Git); copia del vecchio file in `php.ini.bak-2026-11-29`
accanto al `php.ini`. Vedi `WINDOWS_TLS.md`.
