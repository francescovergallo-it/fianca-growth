# FIANCA — Guida Brand per lo sviluppo (Direzione Civica)

> Contesto per Claude Code. Ogni interfaccia dell'ecosistema FIANCA segue queste
> regole. I token applicativi sono in `brand/fianca-tokens.css`: importali e usali,
> non ridefinire colori o font a mano.

## Identità

- **FIANCA** è un marchio prodotto autonomo. Attribuzione fissa nel footer e nei
  documenti: "FIANCA è un prodotto Growth Solution Technology · in partnership con P.A.N. Srls".
- Posizionamento: "software di protocollo, nel senso buono" — gestionale per
  cooperative, PMI e PA che devono rendicontare. Solidità prima di brillantezza.
- Segno: due barre verticali nel blocco-timbro (barra carta = il cliente,
  barra ottone più corta = FIANCA che affianca). File in `brand/logo/`.

## Colore (mai altri valori)

| Ruolo | Nome | Hex |
|---|---|---|
| Primario, header, testi forti | Blu istituzione | `#14263F` |
| Sfondo pagina | Carta protocollo | `#F6F4EF` |
| Accento (una cosa per schermata), focus, link | Ottone di targa | `#A9803C` |
| Testo secondario, icone | Ardesia | `#55606E` |
| Testo corpo | Inchiostro d'atto | `#111820` |
| Superfici card | Bianco | `#FFFFFF` |

Stati (badge macchina a stati, sempre con sfondo tenue abbinato):
consegnata/attiva `#2E6B4F` su `#E7F0EB` · scartata/errore `#A03328` su `#F7E9E7` ·
inviata/attesa `#8A6D2F` su `#F4EDDD` · sospesa/scaduta `#55606E` su `#EBEDF0`.

## Tipografia

- **Display**: Archivo 800, MAIUSCOLO, tracking ~3% — solo per titoli di pagina/sezione.
- **Interfaccia**: IBM Plex Sans 400/500/600 — tutto il resto.
- **Dati**: IBM Plex Mono — numeri fattura, CIG, importi, codici, etichette maiuscole.
- Google Fonts: `Archivo:wght@600;700;800`, `IBM+Plex+Sans:wght@400;500;600`, `IBM+Plex+Mono:wght@400;500`.

## Geometria

- Border-radius **4 px** (card 6 px). Mai pill, mai angoli morbidi.
- Bordi `1px solid #DDD9CF`, ombra massima `0 1px 2px rgba(17,24,32,.07)`.
- Spaziatura su scala 4 (4/8/12/16/20/24/32/40/48).
- Niente gradienti, niente glassmorphism, niente animazioni decorative.
  Transizioni solo funzionali (hover/focus), max 150ms.

## Voce (microcopy — vale quanto il colore)

- Lessico fisso: **credito** (non wallet), **ricarica** (non top-up),
  **licenza** (non subscription/abbonamento), **registro** (non log),
  **cruscotto** (non dashboard), **fatturazione** (non billing).
- I bottoni dicono l'azione esatta: "Emetti la fattura", "Rinnova per un anno",
  "Scarica la ricevuta". Mai "Invia", "OK", "Conferma" da soli.
- Errori: cosa è successo + rimedio, senza scuse né vaghezza.
  Es.: "Il credito non basta: mancano 4,20 €. Ricarica e riprova."
- Stati vuoti come invito: "Qui vedrai ogni movimento del tuo credito.
  Il primo arriva con la prima ricarica."
- Mai esclamativi, mai promesse vaghe, tono di chi tiene un registro pubblico.

## Accessibilità (non negoziabile)

- Focus visibile ovunque: `outline: 2px solid #A9803C; outline-offset: 2px`.
- Contrasto minimo AA; il blu su carta e l'inchiostro su bianco sono già conformi.
- L'ottone (`#A9803C`) NON si usa per testo corpo su carta (contrasto insufficiente):
  solo accenti grandi, bordi, focus, icone.
- `prefers-reduced-motion` rispettato.

## File di riferimento

- `brand/fianca-tokens.css` — variabili CSS e componenti base (bottoni, badge, card, tabelle, nav, avvisi, input)
- `brand/logo/fianca-mark.svg` · `fianca-logo-orizzontale.svg` · `fianca-logo-negativo.svg` · `fianca-favicon.svg`
- `brand/FIANCA_Manuale_Civica.html` — manuale visivo con tutti i componenti renderizzati
