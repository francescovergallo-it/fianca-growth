# Estrazione dati dai documenti

> Cosa la piattaforma legge da sola, cosa manda a un modello, e cosa **non**
> fa senza che una persona guardi.

---

## 1. La regola che viene prima di tutte

**Il tracciato strutturato batte sempre l'AI.**

| Documento | Come si legge | Chi deve controllare |
| --- | --- | --- |
| FatturaPA `.xml`, `.p7m` | parser, dati **esatti** | solo il capitolo di spesa |
| Fattura `.pdf` | AI, col consenso del cliente | **ogni importo** |
| Visura camerale | AI, col consenso | i campi anagrafici |
| Bilancio `.pdf` | AI, col consenso | **ogni valore**, prima dell'uso |

Una FatturaPA contiene fornitore, numero, data, righe e totali già
strutturati. Mandarla a un modello farebbe uscire la contabilità di un'azienda
verso un servizio esterno **senza alcun guadagno** e con un margine d'errore in
più.

L'AI entra solo dove l'alternativa è digitare a mano.

La **visura** si legge in due posti, e in nessuno dei due si salva da sola:

- **Nuovo cliente / Modifica**: riempie il modulo, salva chi lo ha controllato;
- **«La mia azienda»** nell'Area Cliente: riempie il modulo del cliente, che
  invia una **proposta**. Sulla scheda arriva quando lo studio la conferma,
  campo per campo, dalla pagina dell'azienda.

Un valore con la forma sbagliata (una partita IVA di dieci cifre) non si
propone: si dice che manca. Interruttore e tetto per il cliente:
`FIANCA_CLIENT_VISURA_ENABLED`, `FIANCA_CLIENT_VISURA_MAX_PER_DAY`.

Il controllo non si fida dell'estensione: un `.xml` rinominato in `.pdf` viene
riconosciuto dal contenuto e letto col parser. Fidarsi del nome manderebbe una
fattura elettronica a un modello solo perché qualcuno l'ha salvata male.

---

## 2. Perché serve il consenso

Un PDF, una visura, un bilancio si mandano **interi**: non c'è niente da
mascherare in un documento scansionato. Per questo il gateway AI pretende il
consenso del cliente, e i due importatori lo verificano **prima** di leggere il
file — arrivarci dopo lascerebbe un documento salvato e nessun dato, e il
messaggio del gateway parla di AI invece di dire cosa fare.

Senza consenso il messaggio è: raccoglilo dalla scheda azienda, oppure inserisci
i dati a mano.

---

## 3. Le fatture PDF

### Quello che esce è una bozza

La spesa nasce **non confermata** (`caricata`) e con fonte `ai_pdf`. In elenco
porta un'etichetta ambra «da PDF, da controllare»: senza, una bozza letta da un
modello sarebbe indistinguibile da una fattura elettronica letta in modo
esatto.

Le note della spesa dicono sempre, in testa: *«Dati estratti automaticamente
dal PDF: CONTROLLARE OGNI IMPORTO sul documento prima di confermare.»*

### Gli avvisi di incoerenza

Sono la parte che conta più dell'estrazione. **Un modello che legge male una
cifra produce un numero plausibile, e un numero plausibile non si nota.**
Questi controlli sono l'unico modo in cui l'errore si fa vedere prima di entrare
in un rendiconto:

| Controllo | Perché |
| --- | --- |
| imponibile + IVA ≠ totale (oltre 1 cent) | o il documento ha ritenute e bolli — e va letto da una persona — o una cifra è stata letta male |
| somma delle righe ≠ imponibile | la ripartizione per capitolo di spesa sarebbe sbagliata |
| numero fattura mancante | serve al riconoscimento dei duplicati |
| data mancante | serve a verificare che la spesa cada nel periodo ammissibile |
| valuta ≠ EUR | non è un errore di lettura: quasi tutti i bandi rendicontano in euro, e il cambio non lo decide la piattaforma |

Gli avvisi finiscono **nelle note della spesa**, dove li legge chi conferma, e
nel messaggio a schermo — che in quel caso è **ambra e non verde**: colorare di
verde un risultato da controllare insegna a non leggerlo.

### Cosa si scarta invece di salvare

- una **data assurda** (anno fuori da 1990–prossimo anno): «01/02/03» può
  diventare l'anno 3, e una data del genere farebbe risultare la spesa fuori
  periodo con un motivo difficile da trovare;
- un **fornitore senza nome né partita IVA**: un «fornitore senza nome»
  sporcherebbe l'anagrafica, e con l'estrazione automatica capiterebbe spesso;
- una **riga senza descrizione**: le righe servono solo a ripartire per
  capitolo.

Il fornitore estratto nasce con fonte `manual` e non `fatturapa`: ha
l'attendibilità di uno digitato, cioè va controllato. Marcarlo come proveniente
da un tracciato ufficiale sarebbe una bugia.

### L'originale si salva sempre

In sede di controllo l'ente chiede il documento, non i dati che ne abbiamo
estratto.

---

## 4. I bilanci

### Due esercizi per documento

Un bilancio riporta l'esercizio **e il comparativo precedente**: si estraggono
entrambi. Raddoppia lo storico a parità di documenti caricati, e lo storico
serve perché la classe dimensionale si consolida su due esercizi consecutivi —
una regola che con un anno solo non si può applicare.

### Quali valori, e perché solo questi

Fatturato (voce A1, non il valore della produzione), totale attivo, ULA, utile.
Sono i quattro che determinano la **classe dimensionale**, e la classe
dimensionale decide l'intensità di aiuto. Estrarre il resto manderebbe a un
modello la contabilità di un'azienda per dati che nessuno userebbe.

### Niente entra in uso senza conferma

Le righe nascono con `source = ai_extraction` e senza conferma, e
`ClientFinancial::isUsableForSizing()` **le rifiuta**: una classe dimensionale
sbagliata cambia l'intensità di aiuto, e l'errore emergerebbe solo dal
provvedimento.

### Un dato confermato non si sovrascrive

È la regola che tiene in piedi il resto. Se qualcuno ha digitato il fatturato
2024 guardando il bilancio, e poi un collega carica il PDF, l'estrazione **non**
sostituisce un numero verificato con uno letto da un modello: le differenze si
**segnalano** e si decide a mano.

Un esercizio estratto e non ancora confermato invece si aggiorna: la protezione
vale per il lavoro di una persona, non per quello di un modello.

> `upsertFinancial()` fa `updateOrCreate` ed è giusto così per il percorso
> manuale — chi corregge un anno deve poterlo fare. La regola sta
> nell'importatore, perché è lì che il dato non viene da una persona.

### Si parte da un documento in archivio

Non da un file nuovo: il bilancio è un documento dell'azienda che serve anche
ad altro, e caricarlo una seconda volta solo per leggerlo creerebbe due copie
di cui una scollegata dall'archivio.

---

## 5. Dove guardare nel codice

| File | Cosa |
| --- | --- |
| `app/Services/Grants/InvoiceImporter.php` | sceglie parser o AI; la bozza, le note, i duplicati |
| `app/Services/Gemini/GeminiInvoiceExtractor.php` | prompt, normalizzazione dei numeri, **avvisi di incoerenza** |
| `app/Services/Grants/BalanceSheetImporter.php` | la regola «un dato confermato non si sovrascrive» |
| `app/Services/Gemini/GeminiBalanceSheetExtractor.php` | prompt del bilancio, due esercizi, scarti |
| `app/Services/Grants/FatturaPaExpenseImporter.php` | il percorso esatto, senza AI |
| `tests/Feature/Grants/AiExtractionTest.php` | 24 test, modello finto |

### I numeri in qualunque formato

«1.234,56» (italiano), «1,234.56» (inglese), «€ 1234.56»: si guarda quale fra
virgola e punto compare **per ultimo**, perché quello è il separatore dei
decimali. La normalizzazione è in un punto solo: un importo interpretato male in
tre posti diversi produce tre numeri diversi.

### Una nota sul test

Il test più importante non verifica un'estrazione riuscita: verifica che **un
XML non arrivi al modello**. È la proprietà che, se si rompe, manda fuori la
contabilità di un'azienda senza che nessuno se ne accorga — perché il risultato
sarebbe comunque corretto.
