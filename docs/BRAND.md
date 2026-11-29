# Brand: FIANCA Growth

Dal 29/11/2026 la piattaforma si chiama **FIANCA Growth** e segue il brand
della collana FIANCA (Direzione Civica). P.A.N. Srls non è più il marchio del
programma: è il **partner** (intestazione e piede) e lo **studio
licenziatario** (carta intestata dei documenti).

La guida vera sta nell'hub e non si riscrive qui:
`public/brand/BRAND.md`, copiato da `C:\FIANCA\fianca-hub\public\brand`.

## Il colore fascicolo di Growth

**Blu acciaio `#2D5674`** (tinta 205°, scelto il 29/11/2026 fra le tinte non
ancora usate dagli altri otto prodotti). Gamma calcolata con lo strumento
dell'hub (`documenti/strumenti/gamma.py`):

| Gradino | Hex | su bianco | su carta | Uso |
|---|---|---|---|---|
| 900 | `#1B3345` | 13,08 | 11,90 | stato :active, bordi spessi |
| 800 | `#24455D` | 10,08 | 9,17 | hover di bottoni e linguette |
| **700** | **`#2D5674`** | **7,79** | **7,09** | linguetta, hero, bordo superiore |
| 600 | `#37698E` | 5,88 | 5,35 | icone e grafici su fondo chiaro |
| 400 | `#6B97B7` | 3,12 | 2,84 | solo grafici e campiture |
| 200 | `#C6D5E0` | | | bordi leggeri |
| 100 | `#E5ECF1` | | | fondo di riga evidenziata |
| 50 | `#F3F7F9` | | | fondo di sezione, piede |

**Da fare nell'hub:** Growth non è ancora nel registro dei moduli
(`ModuliSeeder.php`, `gamma.py`, `kit_brand.py`). Va aggiunto lì, con questo
colore, perché il kit si rigeneri da una fonte sola.

## Come è applicato

- **`tailwind.config.js`**: le palette standard che le pagine usano da sempre
  sono ridefinite con i colori FIANCA, così nessuna pagina va toccata:
  indigo/blue/sky → Growth; gray/slate → neutri di marca (carta, bordo,
  ardesia, inchiostro); emerald, rose, amber → i tre stati della collana.
  Angoli 4/6 px, un'ombra sola, font IBM Plex Sans / Archivo / IBM Plex Mono.
- **Caratteri** ospitati da noi in `public/brand/font` (la CSP ammette solo
  `font-src 'self'`).
- **Intestazione e piede** della collana: `FiancaHeader.vue` e
  `FiancaFooter.vue`, nei tre layout. I dati di produttore e licenziatario
  arrivano dalla configurazione (`config/fianca.php` → `software_owner`,
  `config/owner_company.php`), mai scritti nelle viste.
- **Documenti** (PDF, email): carta intestata dello studio come prima, con la
  linguetta Growth e l'attribuzione fissa «FIANCA Growth · prodotto da Growth
  Solution Technology · in partnership con P.A.N. Srls».

## Cosa resta `pan4a`

Il nome della cartella e alcuni identificativi interni (percorsi di archivio,
chiave delle bozze nel browser): vedi `CONFIGURAZIONI.md`. Rinominarli farebbe
perdere dati senza che nessuno lo veda.
