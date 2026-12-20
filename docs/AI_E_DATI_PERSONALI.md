# Intelligenza artificiale e dati personali

Attuazione della baseline §2.1 (hardening AI) e §3 (GDPR, data
minimization): quello che non serve al compito non esce dal server.

## Il principio

Nessun service parla direttamente con un provider AI. Tutto passa da
**`App\Services\Ai\AiGateway`**, che per ogni richiesta, in quest'ordine:

1. verifica che il provider sia configurato;
2. **nega l'accesso al ruolo `client`** — i caricamenti del cliente finiscono
   in coda e li verifica un operatore;
3. se la richiesta riguarda un'azienda, anche con solo testo mascherato, o
   allega un documento, **pretende l'autorizzazione di quell'azienda** (dal
   20/12/2026: chi non accetta il trattamento anche fuori dall'UE non usa l'AI).
   Le domande dello staff all'assistente non sono legate a un'azienda e restano
   fuori da questo controllo;
4. applica il **limite di frequenza** per utente;
5. **maschera i dati personali** nel prompt e nell'istruzione di sistema;
6. chiama il provider;
7. registra in `ai_interactions` **solo il prompt già mascherato**;
8. rimette i valori reali al posto dei segnaposto nella risposta, lato server.

Il test `AiGatewayTest::test_nessun_service_chiama_il_provider_direttamente`
analizza tutti i file di `app/` e fallisce se qualcuno reintroduce una
chiamata HTTP sparsa verso un provider: salterebbe mascheratura, consenso,
limite e registrazione.

## Mascheratura (`PiiRedactor`)

Sostituisce i dati personali con segnaposto reversibili **solo lato server**:
`[CF_1]`, `[EMAIL_1]`, `[IBAN_1]`, `[TEL_1]`, `[INDIRIZZO_1]`, `[DOC_1]`,
`[NOME_1]`.

| Mascherato | Non mascherato |
|---|---|
| Codice fiscale di persona fisica (16 caratteri) | **Partita IVA** (11 cifre) |
| IBAN | **Ragione sociale** |
| Email | Codice fiscale numerico dell'azienda |
| Telefoni (fissi e mobili, con e senza prefisso) | Importi, date, numeri di protocollo |
| Indirizzi (via/piazza/corso + civico) | |
| Numeri di documento (CI, passaporto, patente) | |
| Nomi di persone fisiche **se indicati esplicitamente** | |

Tre scelte di progetto che vale la pena conoscere:

- **La P.IVA resta in chiaro.** Serve al compito e non identifica una persona
  fisica. Il pattern dei telefoni contiene un controllo apposito
  (`(?!\d{11}(?!\d))`) perché senza di esso `partita IVA 03288020732`
  verrebbe mascherata come numero di telefono.
- **I nomi non si indovinano.** Il profilo standard non prova a riconoscere i
  nomi propri: confonderebbe persone e ragioni sociali. Chi chiama passa
  l'elenco dei nomi da mascherare (`RedactionProfile::withoutNames([...])`),
  tipicamente operatori o legale rappresentante.
- **Lo stesso valore riceve sempre lo stesso segnaposto.** Il modello capisce
  che si tratta della stessa persona senza sapere chi sia.

### Profili disponibili

| Profilo | Uso |
|---|---|
| `RedactionProfile::standard()` | Default: maschera tutto il riconoscibile, lascia i nomi |
| `RedactionProfile::withoutNames([...])` | Compiti in cui i nomi non servono (organigrammi, interventi, capitoli di spesa) |
| `RedactionProfile::keepingContacts()` | Compiti che hanno bisogno dei recapiti aziendali; codici fiscali e documenti restano mascherati |

## Documenti interi e consenso

Visure, bilanci e fatture in PDF **non si possono mascherare**: partono così
come sono. Per questo il gateway richiede
`clients.ai_processing_consent = true`.

Il consenso si registra con **data e autore** (`ai_processing_consent_at`,
`ai_processing_consent_by`, più una nota): senza quei dati non sarebbe
dimostrabile. Si raccoglie dalla scheda cliente e si può revocare; anche la
revoca è un evento tracciato, non la semplice cancellazione di un flag.

Conseguenza pratica: **l'estrazione automatica della visura alla creazione di
un cliente non parte se il consenso non è stato dato.** L'interfaccia lo dice
esplicitamente invece di fallire in silenzio.

Il consenso parte sempre negato, anche su un'istanza appena creata e non
ricaricata (`$attributes` sul modello): il comportamento in caso di dubbio è
non inviare.

### Il consenso prestato dal cliente (fase 4.B)

Dall'Area Cliente il consenso lo presta **il cliente stesso**, non lo studio
in sua vece. Il meccanismo è lo stesso flag, ma cambia chi lo accende:
`ai_processing_consent_by` contiene l'id dell'**utente cliente**, e la nota
dice da dove arriva e quale versione del testo è stata mostrata.

La differenza fra «lo studio ha registrato il consenso» e «il cliente lo ha
dato» è esattamente quello che serve dimostrare, e con una colonna sola si
distingue solo guardando chi è l'autore.

Il testo del consenso vive in `client_area_texts` (kind `consenso_ai`),
versionato, e la decisione in `client_area_text_acceptances` con data,
versione e utente.

**Il consenso non può bloccare l'accesso all'Area Cliente**, e il middleware
`EnsurePrivacyAcknowledged` blocca solo l'informativa. La ragione è
giuridica, non tecnica: un consenso necessario per usare il servizio non è
liberamente prestato, e quindi non è un consenso valido. Chi dice no usa
l'area esattamente come prima, e un test lo verifica.

Per lo stesso motivo `requires_acceptance` non è un campo che l'operatore
può impostare dal form: lo decide il tipo di testo. Lasciarlo modificabile
permetterebbe di rendere obbligatorio il consenso AI, invalidandolo.

### Cosa non registriamo, e perché

Indirizzo IP e user agent dell'accettazione **non** sono registrati. Il
committente ha chiesto data, versione e utente, e sono registrati: IP e user
agent sono dati personali ulteriori, raccolti su iniziativa di chi scrive il
codice invece che su decisione del titolare.

Se il DPO li vuole come prova, sono due colonne e una migrazione. Il
contrario — raccoglierli e poi doverli giustificare — non si disfa.

## Fatture elettroniche: nessuna AI

`App\Services\Invoices\FatturaPaParser` legge le fatture FatturaPA
**interamente in locale**, XML e `.p7m` firmati inclusi (sbustamento CAdES con
OpenSSL, con ritaglio del frammento XML come riserva).

Una fattura è un documento strutturato: leggerla con un parser è più preciso,
più rapido e gratuito. L'AI, se serve, interviene soltanto per **suggerire il
capitolo di spesa** partendo da descrizione e importi, senza dati personali.
Un XML valido che non sia una FatturaPA viene rifiutato, per non produrre una
fattura di soli campi vuoti.

## Provider e regione

`fianca.ai.provider` vale `gemini_api` oppure `vertex_ai`. **Entrambi sono
implementati** (18/11/2026).

La differenza non e' la qualita' delle risposte — il modello e' lo stesso — ma
**dove viene elaborata la richiesta**: su Vertex la regione sta nell'host
dell'endpoint (`europe-west8-aiplatform.googleapis.com`), e quindi e' una cosa
che si puo' sapere. Con l'API Gemini pubblica l'host e' globale e quella
garanzia non c'e'.

Finche' il provider attivo resta `gemini_api`, la regione UE dichiarata in
questo documento descrive **un'intenzione, non il comportamento**. Per
attivarlo servono un progetto Google Cloud con Vertex AI abilitato e un service
account **distinto da quello di Drive** con il ruolo «Utente Vertex AI»: una
chiave sola per leggere i documenti dei clienti e per parlare col modello
significa che chi la compromette ottiene entrambe le cose.

L'interfaccia `App\Services\Ai\Contracts\AiProvider` resta il punto in cui
si aggiunge un provider: una classe, non una riscrittura.

La chiave Claude è configurabile dall'Area Configurazioni ma **non è ancora
usata** per generare contenuti: oggi il provider attivo è Gemini.

## Registrazione e retention

In `ai_interactions` finiscono: prompt **mascherato**, risposta, modello,
provider, scopo, se c'è stata mascheratura e **quante** occorrenze per
categoria (`redaction_summary`), token, durata, esito. **Il contenuto dei
documenti allegati non viene salvato: solo contato.**

Il comando `fianca:prune-ai-data` (schedulato ogni notte alle 03:15) elimina:

- le interazioni oltre `fianca.ai.retention_months` (default 12);
- i file intermedi oltre `fianca.ai.intermediate_files_retention_days`
  (default 90 giorni), nelle sole cartelle `private/contract-plans`,
  `private/org-charts`, `private/interventions`.

**I documenti dei clienti non sono file intermedi e non vengono toccati**
(coperto da test). `--dry-run` mostra cosa verrebbe eliminato.

## Limiti di frequenza

| Dove | Limite |
|---|---|
| `AiGateway`, per utente | `fianca.ai.rate_limit_per_minute` (default 20/minuto) |
| Rotte che innescano AI | 30/minuto |
| Rotte di export | 60/minuto |
| Prova email e verifica chiavi (Configurazioni) | 6/minuto |

Il limite sul gateway e quello sulle rotte sono complementari: il secondo
evita anche il lavoro di preparazione del prompt.

## Aggiungere una nuova elaborazione AI

```php
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRequest;
use App\Services\Ai\RedactionProfile;

$response = $gateway->generate(new AiRequest(
    purpose: 'suggerimento_capitolo_spesa',   // finisce in ai_interactions
    prompt: $prompt,                          // in chiaro: lo maschera il gateway
    project: $project,                        // per risalire al cliente
    redaction: RedactionProfile::withoutNames($nomiOperatori),
    expectsJson: true,
));

$dati = $response->json();
```

Nei job si usa `tryGenerate()`, che ritorna `null` invece di sollevare:
un errore AI non deve fare fallire l'intera elaborazione.

**Non aggiungere documenti a una richiesta senza aver pensato al consenso**:
il gateway rifiuta, ma il messaggio all'operatore è più chiaro se la verifica
avviene anche a monte.

## Cosa resta da fare

- **Claude**: la chiave si configura ma non viene ancora usata per generare.
  Serve un `ClaudeProvider` che implementi `AiProvider` (l'SDK PHP ufficiale è
  `anthropic-ai/sdk`).
- **Vertex AI**: interfaccia pronta, implementazione da scrivere quando si
  vuole l'elaborazione in regione UE.
- **Suggerimento del capitolo di spesa** sulle fatture: previsto in Fase 3.4,
  con conferma manuale obbligatoria da parte di un editor.
