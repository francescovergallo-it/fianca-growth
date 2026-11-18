# Mandato professionale e condizioni economiche

È il passaggio che mancava: dall'opportunità si andava alla pratica senza che
da nessuna parte fosse scritto **a quali condizioni** si lavora. Le condizioni
stavano in un PDF nella posta di qualcuno, e al momento di fatturare la success
fee si ricostruivano a memoria.

---

## Il listino è un dato

Percentuali, minimi e scaglioni si concordano fra colleghi e cambiano da bando
a bando. In PHP vorrebbero dire un rilascio per ogni nuovo accordo, e nessuno
saprebbe più da dove viene un numero in fattura.

`fee_schedules` + `fee_brackets`, **per studio**:

| Campo | Cosa contiene |
|---|---|
| `grant_program_id` | il bando, oppure **null** = listino predefinito dello studio |
| `setup_fee` | istruttoria: dovuta a prescindere dall'esito |
| `success_fee_minimum` | il minimo garantito («2.000 € fino a 50.000, oltre si applica la %») |
| `bracket_mode` | **come** si applicano gli scaglioni (sotto) |
| `reporting_included` | compresa / a parte / **non deciso** |
| scaglioni | da quanto, fino a quanto, quale percentuale |

Senza listino il mandato si crea lo stesso, con le condizioni a zero da
compilare a mano: bloccare la creazione costringerebbe a configurare un listino
nel momento meno adatto, davanti al cliente.

### I due modi di applicare gli scaglioni

Su **300.000 €** con 5% fino a 100.000 e 3% oltre:

| Modo | Conto | Risultato |
|---|---|---|
| `on_total` | la percentuale dello scaglione in cui cade l'importo, su tutto | 300.000 × 3% = **9.000 €** |
| `marginal` | ogni scaglione sulla propria fetta, come l'IRPEF | 100.000 × 5% + 200.000 × 3% = **11.000 €** |

**Duemila euro di differenza su un solo cliente**, e nessuno dei due è «il modo
giusto» in assoluto: dipende da come è scritto il contratto. Per questo è un
campo del listino e non una scelta fatta nel codice — e per questo il risultato
dice sempre quale modo ha usato.

### Il risultato non è un numero

È un numero **con la spiegazione**: «Agevolazione 300.000,00 € × 3% = 9.000,00 €,
sopra il minimo di 2.000,00 €».

Una cifra secca viene contestata al telefono e ricalcolata a mano ogni volta.
Con la spiegazione la conversazione finisce.

Due casi limite gestiti di proposito:

- **importo oltre l'ultimo scaglione** → si usa l'ultimo. L'alternativa
  (nessuna percentuale, compenso zero) sarebbe un errore silenzioso proprio sui
  casi più grossi;
- **nessuno scaglione configurato** → si applica il minimo, e se non c'è si
  dice «non calcolabile». Restituire zero produrrebbe fatture a zero euro senza
  che nulla lo segnali.

---

## Le condizioni si congelano sul mandato

Alla creazione, il mandato **copia** dentro di sé le condizioni del listino,
scaglioni compresi.

Se le leggesse dal listino a ogni calcolo, ritoccare un listino cambierebbe
retroattivamente quanto deve un cliente che ha firmato un anno fa — e la
differenza si scoprirebbe in sede di contestazione, cioè quando non si può più
sistemare.

Le condizioni si modificano **solo in bozza**: quelle di un mandato già mandato
al cliente non si cambiano sotto il naso di chi lo sta leggendo, e quelle di uno
firmato sono un contratto. Per cambiarle dopo l'invio si annulla e si rifà, così
restano tracciate entrambe le versioni.

### «Da decidere» non è «no»

`reporting_included` è **nullable**, e i tre stati sono diversi:

| Valore | Significato | Cosa stampa il mandato |
|---|---|---|
| `true` | compresa | «Rendicontazione compresa nel mandato» |
| `false` | a parte | l'importo, o «da concordare» |
| `null` | **non deciso** | un riquadro: «va definito prima della firma» |

Trattare `null` come un «no» farebbe comparire un importo a parte per un
servizio che il cliente credeva compreso, e quella discussione si fa a lavoro
finito.

*(La decisione «rendicontazione dentro il mandato o mandato separato» resta
aperta nel brief: il campo la rappresenta senza forzarla.)*

---

## Copertura: firmato ≠ valido ≠ pertinente

Tre domande diverse, tre metodi diversi:

- `isSigned()` — è stato firmato;
- `isActiveOn($data)` — firmato **e** dentro il periodo di validità. Un mandato
  scaduto resta firmato, ma non copre più niente;
- `covers($bando)` — un mandato **quadro** copre tutto, uno **singolo** solo il
  suo bando.

Usarne una sola al posto dell'altra farebbe lavorare su pratiche scoperte.

Un mandato per singola misura **senza bando non si crea**: sarebbe un documento
che sembra valido e non sblocca nessuna pratica — il tipo di errore che si
scopre il giorno della presentazione.

Quando una pratica viene collegata a un mandato (`grant_applications.mandate_id`),
il legame è **congelato**: da lì in poi fa riferimento a quelle condizioni anche
se il cliente firmerà altri mandati. Cambiare mandato a una pratica in corso è
una decisione, non l'effetto di una query ordinata per data.

---

## Il blocco alla presentazione

`FIANCA_MANDATE_REQUIRED=true` impedisce il passaggio a **Presentata** senza un
mandato firmato e valido che copra il bando.

La ragione è una sola: senza mandato non c'è nessun accordo scritto su quanto si
fattura. Il lavoro si fa comunque, e la discussione sul compenso arriva dopo —
quando l'agevolazione è già concessa e la posizione di chi la chiede è la più
debole possibile.

**Spento per default**, e non per prudenza generica: le pratiche già in corso
non hanno un mandato registrato in piattaforma, e accendere l'interruttore su un
archivio esistente le bloccherebbe tutte insieme. Si accende dopo aver
registrato i mandati in essere.

---

## Cosa matura, e quando

La piattaforma **non emette fatture**: l'emissione sta nell'hub FIANCA. Qui si
registra l'evento che le dà origine, con l'importo calcolato sulle condizioni
di **quel** mandato.

| Evento | Voce |
|---|---|
| mandato firmato | istruttoria |
| agevolazione concessa | compenso di successo, sull'importo **concesso** |

Perché non si aspetta l'hub: senza questo registro il mandato resterebbe un
documento con dei numeri che nessuno usa. La success fee si ricalcolerebbe a
mano mesi dopo, su un listino nel frattempo cambiato, e il numero diverso non lo
noterebbe nessuno. Nel frattempo è l'elenco di ciò che va fatturato a mano, che
è comunque meglio di ricostruirlo a memoria.

**Una voce per evento**, garantita da un vincolo a database: rifirmare un
mandato o ripassare una pratica per «ammessa» non crea una seconda riga. Due
fatture per lo stesso servizio se ne accorge il cliente, non noi.

Senza mandato non matura niente: non c'è una percentuale concordata, e
inventarne una sarebbe peggio che non avere il dato.

---

## Il documento

Il mandato esce in PDF sulla **stessa carta intestata** del piano investimenti —
è la ragione per cui `LetterheadService` esiste. Gli scaglioni si leggono in
parole: «fino a 50.000 €: 6%», «oltre 50.000 €: 4%».

Il riquadro giallo «condizioni da completare» compare **solo** se qualcosa è
davvero aperto (success fee non quotata, rendicontazione non decisa). Un
documento con un avviso fisso in fondo smette di essere letto.

---

## Come si verifica

`tests/Feature/Mandates/MandateTest.php`

| Test | Cosa presidia |
|---|---|
| i due modi danno numeri diversi | 9.000 vs 11.000: il modo è un dato, non una scelta del codice |
| il minimo vince | 5% di 30.000 < 2.000 → si applica il minimo |
| il risultato spiega | importo e percentuale dentro la spiegazione |
| oltre l'ultimo scaglione | si usa l'ultimo, non zero |
| senza scaglioni | «non calcolabile», non zero silenzioso |
| condizioni congelate | il listino cambia, il mandato no |
| «da decidere» ≠ «esclusa» | i tre stati restano tre |
| mandato singolo senza bando | non si crea |
| quadro vs singolo | copertura corretta |
| mandato scaduto | non copre più |
| blocco alla presentazione | acceso, spento, e con mandato firmato |
| condizioni dopo l'invio | non si modificano |
| PDF | carta intestata dello studio, scaglioni in parole |
| maturazione | istruttoria alla firma, success fee alla concessione, nessun doppione |
