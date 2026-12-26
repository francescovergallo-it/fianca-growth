# Domande aperte sulla rendicontazione

> Ultimo deliverable del brief (§14). Tutte le dieci fasi sono implementate; qui
> ci sono le decisioni che **non si possono prendere scrivendo codice**, perché
> dipendono da un Avviso da leggere, da una scelta dello studio o da un parere
> legale.
>
> Ognuna è segnata nel codice come `[CHIEDERE]` nel punto in cui serve.

## A. Per Francesco — decisioni dello studio

### A1. Il permesso «gestione catalogo»

Il censimento delle spese oggi lo **scrive l'amministrazione**, come il
catalogo dei bandi. Il brief prevede un permesso dedicato per chi non è
amministratore.

**Chi lo riceve?** I ruoli sono admin / supervisor / editor / viewer.
Assegnarlo da sé significherebbe dare a qualcuno la scrittura su un catalogo
che regge la rendicontazione di tutte le pratiche: una sottocategoria
classificata male non si vede subito, si vede in rendicontazione su tutte le
pratiche collegate insieme.

### A2. La verifica degli estratti conto

Oggi valgono le regole generali dei documenti: accesso a chi vede la pratica,
download registrato. **Serve un permesso più stretto?** Sono i movimenti di un
conto aziendale.

### A3. Chi spedisce la liberatoria al fornitore

Lo studio o l'impresa? Cambia il mittente dell'email e chi il fornitore
richiama se non capisce. *Oggi* l'email parte dal mittente della piattaforma, a nome
dello studio, con il facsimile in PDF e il link monouso: se deve partire
dall'impresa, cambia una riga.

### A4. La soglia di confidenza della classificazione assistita

Oggi 70: sotto, una proposta va in coda invece di essere pronta da confermare.
Alzarla manda più righe in coda, abbassarla ne lascia passare qualcuna
sbagliata. **Nessuno dei due versi è gratis**, e lo decide chi guarda la coda —
dopo la prova sul campo (`docs/PROVA_ABBINAMENTI.md`).

### A5. La classificazione da parte del cliente: si tiene?

`FIANCA_CLIENT_CLASSIFICATION_ENABLED` è **spenta**. È un'ipotesi da provare,
non un requisito: la pagina delle statistiche misura la percentuale di proposte
accettate, e **sotto le 20 proposte non pubblica nessuna percentuale** — «il
100% accettate» su due casi è vero e non significa niente.

### A5-bis. Il pagamento si confronta con l'imponibile o con il totale? — RISOLTA il 29/11/2026

**Regola dello studio: il pagato si confronta con il totale IVA inclusa.** Era
già la regola della singola fattura (`Expense::isFullyPaid()`); fino al 29/11
l'acquisto invece confrontava con l'imponibile, e un bonifico da 10.000 € su
una fattura da 12.200 € (10.000 + IVA) lo chiudeva come pagato. Ora:

- `Procurement::remainingToPay()` e `isFullyPaid()` usano il totale delle
  fatture (`invoicedTotalAmount()`); il confronto «Fatture → pagamenti» degli
  abbinamenti anche. Contrattuale, fatturato e rendicontazione restano
  sull'imponibile.
- Nella regola **pro quota** si rendiconta la quota pagata **riportata
  sull'imponibile**: 610 € bonificati su una fattura da 1.220 € sono 500 € di
  imponibile, non 610. L'IVA non è una spesa rendicontabile.

*Corretto insieme, perché la regola era già decisa (fase 5):* anche il saldo
della **singola fattura** contava i bonifici da verificare e quelli respinti —
una fattura con il solo bonifico respinto risultava saldata nel riepilogo per
l'ente e nella bussola. Ora conta solo il verificato; i da verificare si
mostrano a parte («in verifica dallo studio» nell'Area Cliente). E il tetto
«non pagare più del totale» non conta più i respinti, che impedivano di
registrare il bonifico giusto.

**Resta da segnare, se capita:** la piattaforma non ha un campo «inversione
contabile» sulla fattura. Se in quei casi la fattura si registra con IVA a zero
il totale coincide con l'imponibile e la regola funziona da sola; se si
registra con l'IVA nel totale, l'acquisto resterebbe aperto e serve il campo.

### A6. Il parere legale su firme e timbri — RISOLTA il 27/11/2026

Il committente ha confermato che il parere è arrivato e autorizza: conservare
timbro e firma grafica, e apporli a moduli generati dalla piattaforma. È
implementato in questi limiti. Resta aperta la domanda per il legale: *l'impresa
deve poter vedere almeno il registro degli utilizzi?* Oggi lo vede solo lo
studio.

## B. Da leggere negli Avvisi — dato per bando

Dal 27/11/2026 **tutti questi dati si scrivono dalla scheda del bando**, sezione
«Rendicontazione». Prima non avevano un campo nel modulo, e la durata del
vincolo — che il campo lo aveva — non veniva salvata.

Ognuno di questi è un campo che esiste, è **nullo**, e finché è nullo il
controllo corrispondente **si dichiara non fatto** invece di assumere una
risposta.

| Dato | Campo | Cosa cambia |
|---|---|---|
| **rendicontabilità parziale** | `partial_payment_reporting` | `none` = zero finché non è pagata per intero; `pro_quota` = la quota pagata. Il default è `none`, il verso prudente |
| **vincolo di spesa** | `spending_constraint` | se un acquisto diverso dal previsto è una variazione da chiedere o un fatto normale. Il default è il più restrittivo |
| **durata del vincolo** | `retention_months` | 36 per MiniPIA (art. 16). Serve a confrontarlo con la scadenza del titolo di sede |
| **CUP in causale, CUP e CIG in fattura** | sulla pratica: `requires_cup_in_payment_reason`, `requires_cup_in_invoice`, `requires_cig` | nullo = non si pretende, e il controllo lo dichiara non fatto. Non si chiedono più sul bando |
| **riferimento fattura in causale** | `requires_invoice_in_payment_reason` | come sopra |
| **termine per le integrazioni** | `integration_response_days` | si **propone**, non si calcola |
| **liberatoria obbligatoria** | `requires_supplier_release` | nullo = consigliata, non blocca |
| **quali canoni di leasing sono ammissibili** | `is_eligible` sulla rata | nullo = da decidere, e si contano. Interessi, maxicanone e riscatto spesso non lo sono |
| **evento di riferimento per l'effetto incentivazione** | `incentive_reference_event` (+ `incentive_reference_date`) | vuoto = presentazione della domanda, come prima; oppure concessione, oppure una data fissa dell'Avviso. Se l'evento c'è ma la sua data no, il controllo si dichiara non fatto invece di ripiegare sulla domanda |
| **facsimile della liberatoria** | `supplier_release_template` | se un Avviso impone un modello suo, quello vince |
| **soglia della dichiarazione DNSH** | `min_investment_amount` sul requisito | sotto non si chiede, sopra sì, senza investimento noto si chiede in via prudenziale. **Nessun valore di partenza**: la soglia la scrive chi ha letto l'Avviso. **[CHIEDERE]** la soglia vale sul totale del piano o solo sugli «investimenti produttivi»? Oggi si confronta con il totale del piano confermato |
| **perizia giurata per forniture da collegate** | `requires_sworn_appraisal_related` | nullo = si pretende (il catalogo dice che senza la spesa non è ammissibile); `false` = per questo bando no |
| **colonne del riepilogo regionale** | — | finché non c'è un modello regionale vero, un sistema di colonne configurabili sarebbe una configurazione vuota |

## C. Dipendenze da autorizzare

Due funzioni del brief sono **ferme su una dipendenza** che in questa sessione
non si è potuta installare:

| Funzione | Dipendenza | Che cosa c'è intanto |
|---|---|---|
| ~~oscuramento dell'estratto conto nel browser~~ (§6.4) | `pdfjs-dist` 4.10.38 | **fatto il 27/11/2026**: autorizzata e installata, lo strumento è nell'Area Cliente |
| **facsimile della liberatoria in DOCX** (§9.2) | `phpoffice/phpword` | il facsimile esiste **in PDF** con la carta intestata: il DOCX servirebbe solo se il fornitore deve modificarlo |

## D. Cose che restano da scrivere, senza decisioni da prendere

Dal 27/11/2026 sono fatte le pagine del dossier (acquisti, coda da abbinare,
vista affiancata, pagamenti, liberatoria, piano canoni, variazioni e
simulatore, titoli tecnici, integrazioni, riepilogo per l'ente, import),
l'Area Cliente del §12, l'import dal Drive con annullamento, la soglia DNSH,
la perizia giurata e le tolleranze. Resta:

- ~~l'import assistito della domanda proponente (§11.1)~~: **fatto il 27/11/2026**, con la lettura AI già in uso per le fatture (scelta del committente), consenso dell'impresa e di chi lancia, risultato sempre in bozza.

## E. Quello che la prova sul campo dirà, e nessun altro

`docs/PROVA_ABBINAMENTI.md` è una procedura da eseguire su **una pratica
MiniPIA vera**, in un database dedicato, prima dell'import massivo.

Dirà cinque cose che oggi nessuno può sapere: se il riconoscimento dei tipi dal
nome funziona, quanti abbinamenti sono corretti, **quanti alert erano veri** —
un sistema che genera dieci avvisi di cui due veri insegna a ignorarli — quanto
tempo costa, e quali casi il sistema non ha saputo trattare.

Gli ultimi sono quelli che valgono: ognuno è una decisione da prendere o un
pezzo da scrivere.
