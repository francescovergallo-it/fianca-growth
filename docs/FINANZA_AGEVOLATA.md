# Finanza agevolata — schema dati e impianto

Questo documento è la fonte di verità sul dominio della finanza agevolata:
schema ER, piano di migrazione dei dati esistenti, ciclo di vita della pratica
e punti che **devono essere validati da Serena** prima del go-live.

> **Principio che regge tutto il capitolo.** Nessuna regola normativa è scritta
> nel codice. Percentuali, massimali, intensità di aiuto, plafond de minimis,
> finestre e scadenze sono **dati** nel catalogo dei bandi o in
> `config/finanza.php`. Il codice sa *come* verificare una regola, non *quale*
> regola valga. Ogni regola nasce in stato `da_validare` e l'interfaccia la
> mostra con l'avviso «Regola da validare» finché una persona non la conferma.

---

## 1. Decisione: `grant_references` → `grant_programs`

La tabella esistente `grant_references` descrive già un bando: nome, ente
erogatore, descrizione, cartelle Drive. Le opzioni erano due.

| Opzione | Valutazione |
| --- | --- |
| Creare `grant_programs` e migrare i dati | Lascia due cataloghi vivi insieme. Ogni query esistente andrebbe decisa caso per caso, e i riferimenti alle cartelle Drive (`google_drive_folder_id`, `awarded_practice_drive_file_id`, `closed_practice_drive_file_id`) andrebbero re-incollati a mano se qualcosa va storto. |
| **Rinominare la tabella e aggiungere colonne** ✅ | L'entità è la stessa, cambia solo il nome. `Schema::rename` è una sola operazione reversibile, i dati e le chiavi esterne restano al loro posto, e non esiste un istante in cui due cataloghi coesistono. |

**Scelta: rinominare.** `grant_references` diventa `grant_programs`, il modello
`GrantReference` diventa `GrantProgram`. La colonna `projects.grant_reference_id`
**resta** (vedi §3: si rimuove solo dopo la validazione della fase).

---

## 2. Schema ER

### 2.1 Catalogo del bando

```mermaid
erDiagram
    grant_programs ||--o{ grant_expense_categories : "capitoli di spesa"
    grant_programs ||--o{ grant_aid_intensities : "intensità per dimensione"
    grant_programs ||--o{ grant_rules : "regole parametriche"
    grant_programs ||--o{ grant_document_requirements : "documenti richiesti"
    grant_programs ||--o{ grant_report_templates : "modelli di export"
    document_types ||--o{ grant_document_requirements : "tipo richiesto"
    grant_expense_categories ||--o{ grant_aid_intensities : "intensità per capitolo"
```

**`grant_programs`** — il bando o la misura.
Identità: `name`, `slug`, `funding_entity`, `measure` (misura/linea),
`description`, `official_url`, `territory`.
Regime: `aid_scheme` (`de_minimis` | `exemption` | `other` | `not_applicable`),
`aid_forms` (JSON, più di una: `grant`, `tax_credit`, `subsidized_loan`,
`guarantee`, `mixed`), `cumulation_notes` (testo libero: la cumulabilità è
materia da leggere, non da calcolare).
Finestra: `window_opens_at`, `window_closes_at`, `status`
(`upcoming` | `open` | `closed`), derivabile dalle date ma **impostabile a
mano** perché gli sportelli chiudono anche per esaurimento fondi.
Destinatari: `eligible_company_sizes` (JSON), `ateco_included`,
`ateco_excluded` (JSON), `need_categories` (JSON, tag per il matcher),
`tags` (JSON: `esg`, `circular_economy`, `crisis` — solo dati, §11).
Drive: le tre colonne esistenti, invariate.
Validazione: `validation_state`, `validated_by`, `validated_at`.

**`grant_expense_categories`** — i capitoli di spesa.
`code`, `name`, `description`, `min_share_percent`, `max_share_percent`,
`max_amount`, `counts_toward_threshold` (bool), `threshold_group` (stringa: più
capitoli possono concorrere alla stessa soglia — è così che «innovazione +
marketing ≥ 10%» diventa un dato e non un `if`), `sort_order`.

**`grant_aid_intensities`** — quanto copre il bando.
`grant_program_id`, `grant_expense_category_id` (nullable = vale per tutto il
bando), `company_size` (nullable = tutte), `percentage`, `max_amount`, `notes`,
campi di validazione. Tabella separata e non colonne sul bando perché
l'intensità varia per dimensione d'impresa **e** per capitolo.

**`grant_rules`** — le regole verificabili.
`type` ∈ `min_share`, `max_share`, `max_amount`, `min_total`, `max_total`,
`deadline`, `document_validity`.
`scope` (JSON: elenco di id di capitolo oppure un `threshold_group`),
`params` (JSON: `percent`, `amount`, `months`, `days`, `event`),
`message` (il testo che l'operatore e il cliente leggono),
`severity` ∈ `info`, `warning`, `blocking`,
`is_active`, `validation_state`, `validated_by`, `validated_at`.

**`grant_document_requirements`** — cosa chiede il bando, e quando.
`document_type_id`, `phase` ∈ `evaluation`, `application`, `interim_report`,
`final_report`; `is_mandatory`, `client_instructions` (testo semplice mostrato
nell'Area Cliente), `template_path`, `scope` ∈ `base` (riusabile
dall'archivio azienda) | `specific` (vale solo per quella pratica),
`sort_order`.

### 2.2 Pratica e piano investimenti

```mermaid
erDiagram
    clients ||--o{ grant_applications : "pratiche"
    grant_programs ||--o{ grant_applications : "bando"
    projects |o--o{ grant_applications : "commessa 4A (opzionale)"
    grant_applications ||--o{ grant_application_status_history : "storico stati"
    grant_applications ||--o{ investment_plan_versions : "versioni del piano"
    investment_plan_versions ||--o{ investment_plan_items : "voci"
    grant_expense_categories ||--o{ investment_plan_items : "capitolo"
    suppliers |o--o{ investment_plan_items : "fornitore previsto"
    grant_applications ||--o{ grant_application_cumulations : "altri aiuti sugli stessi costi"
```

**`grant_applications`** — la pratica. Un cliente ne ha quante vuole aperte
insieme.
`client_id`, `project_id` (nullable), `grant_program_id`, `code`, `cup`,
`cig`, `protocol_number`, `owner_user_id` (responsabile interno).
Date: `requested_at`, `submitted_at`, `granted_at`,
`investment_start_date`, `investment_end_date`, `interim_report_due_date`,
`final_reporting_due_date`.
Importi: `planned_investment_amount`, `admitted_investment_amount`,
`requested_aid_amount`, `granted_aid_amount`, `disbursed_aid_amount`.
`status`, `internal_notes` (**mai** esposte al cliente: non entrano in nessuna
API Resource dell'Area Cliente), `tenant_id`, soft delete.

**`investment_plan_versions`** — il piano non si sovrascrive mai.
`version_number`, `kind` ∈ `submitted`, `admitted`, `variant`,
`effective_from`, `reason` (perché la variante), `is_current`,
`source` ∈ `manual`, `ai_extraction`, `excel_import`, `created_by`.
La bussola confronta sempre con la versione `is_current`.

**`investment_plan_items`** — `grant_expense_category_id`, `description`,
`planned_amount`, `supplier_id` (nullable: il fornitore è
un'**informazione di controllo**, non un vincolo), `quote_reference`,
`quote_document_id`, `expected_invoice_date`, `sort_order`.

### 2.3 Spese, pagamenti, fornitori — la bussola

```mermaid
erDiagram
    clients ||--o{ suppliers : "fornitori"
    grant_applications ||--o{ expenses : "spese"
    suppliers |o--o{ expenses : "fornitore"
    grant_expense_categories |o--o{ expenses : "capitolo (obbligatorio per confermare)"
    investment_plan_items |o--o{ expenses : "voce di piano"
    expenses ||--o{ expense_lines : "righe fattura"
    expenses ||--o{ expense_payments : "pagamenti"
    grant_reports ||--o{ grant_report_expenses : "spese rendicontate"
    expenses ||--o{ grant_report_expenses : ""
```

**`suppliers`** — per cliente, deduplicati per partita IVA
(`unique(client_id, vat_number)`), `source` ∈ `manual`, `fatturapa`.

**`expenses`** — `grant_application_id`, `grant_expense_category_id`
(nullable in bozza, **obbligatorio per confermare**), `investment_plan_item_id`,
`supplier_id`, `invoice_number`, `invoice_date`, `taxable_amount`,
`vat_amount`, `total_amount`, `eligible_amount` (modificabile) +
`eligible_amount_note` (obbligatoria se diversa dall'imponibile).
Stato: `caricata` → `da_verificare` → `confermata` → `rendicontata`, oppure
`scartata` + `discard_reason`.
Origine e file: `source` ∈ `staff_upload`, `client_upload`, `drive_import`,
`connector`; `disk`, `path`, `original_filename`, `mime_type`, `file_hash`.
Suggerimento: `suggested_category_id`, `suggestion_confidence`,
`suggestion_reason`, `suggestion_source`. **Il suggerimento non conferma
niente**: `confirmed_by` e `confirmed_at` sono sempre di una persona.
Duplicati: indice su `(grant_application_id, supplier_id, invoice_number,
invoice_year)`.

**`expense_lines`** — le righe della fattura (descrizione, quantità, prezzo).
Servono al suggerimento del capitolo: è la descrizione della riga, non il
totale, che dice se un bonifico è marketing o macchinari.

**`expense_payments`** — `paid_at`, `amount`, `method`, `bank_reference`,
`has_grant_reference` (bool: alcuni bandi pretendono il CUP in causale),
`proof_document_id`.

### 2.4 Archivio documentale unico per azienda

```mermaid
erDiagram
    clients ||--o{ client_documents : "archivio"
    document_types ||--o{ client_documents : "tipo"
    client_documents |o--o{ client_documents : "versione precedente"
    grant_applications ||--o{ grant_application_documents : "documenti della pratica"
    grant_document_requirements |o--o{ grant_application_documents : "requisito"
    client_documents |o--o{ grant_application_documents : "documento collegato"
```

**`document_types`** — catalogo: visura, bilancio, DURC, documento d'identità
del legale rappresentante, statuto, atto costitutivo, dichiarazione dimensione
d'impresa, preventivo, fattura, quietanza… Con `default_validity_days`
(visura e DURC scadono), `is_base_document`, `requires_year`.

**`client_documents`** — `document_type_id`, `title`, `reference_year`,
`document_date`, `expires_at` (**calcolata** da `document_date` +
`default_validity_days`), `version`, `supersedes_id` (le versioni precedenti si
conservano), file sul disco **privato**, `source`, `uploaded_by`,
`verification_status` ∈ `da_verificare`, `verificato`, `rifiutato` +
`verification_note` (il motivo che il cliente legge), `scan_status`.

**`grant_application_documents`** — il raccordo che fa risparmiare lavoro:
quando una pratica chiede un documento `base`, il sistema cerca in archivio un
documento valido e lo collega. DBR con cinque bandi carica la visura **una
volta sola**. Stato: `missing`, `provided`, `verified`, `rejected`, `expired`.

### 2.5 Scheda azienda

```mermaid
erDiagram
    clients ||--o{ client_financials : "dati per anno"
    clients ||--o{ client_state_aids : "aiuti ricevuti"
    grant_applications |o--o{ client_state_aids : "pratica interna"
    clients ||--o{ client_needs : "bisogni"
    clients ||--o{ client_onboardings : "onboarding"
```

**`client_financials`** — `year`, `revenue`, `balance_sheet_total`,
`employees_ula`, `net_profit`, `source` ∈ `manual`, `ai_extraction`,
`extracted_from_document_id`, `confirmed_by`. `unique(client_id, year)`.

**`client_state_aids`** — il registro degli aiuti: `authority`,
`measure_name`, `aid_scheme`, `granted_at`, `amount`, `source` ∈ `manual`,
`rna`, `rna_reference`, `grant_application_id` (se è una nostra pratica).
Da qui si calcola il **plafond de minimis**, con massimale e durata **da
configurazione**. Dal 26/11/2026, con due correzioni validate:

- si conta sull'**impresa unica** — le imprese legate da una relazione di
  controllo, in modo transitivo, le associate no (Reg. UE 2023/2831 art. 2 par.
  2). Contando solo il singolo cliente il consumo risultava più basso del vero:
  capienza dichiarata che non c'era, e il superamento scoperto a revoca, perché
  il RNA il plafond lo calcola a livello di impresa unica. Quando una collegata
  non è in anagrafica il conteggio si dichiara **incompleto** invece di
  restituire un numero rassicurante;
- il **periodo non è lo stesso per tutti**: 36 mesi mobili per generale,
  agricoltura e SIEG; **tre esercizi finanziari dell'impresa** per pesca e
  acquacoltura (Reg. UE 717/2014 art. 3 par. 2). Un aiuto di 38 mesi fa, che il
  conteggio mobile ha già dimenticato, può essere ancora dentro il terzo
  esercizio. La chiusura d'esercizio si dichiara su `clients`; quando manca si
  assume il 31/12 **e lo si dice**.

**Dimensione d'impresa.** `clients.company_size` esistente resta il valore
dichiarato. Si aggiungono `company_size_computed` (dai dati di bilancio e dalle
soglie configurate), `company_size_verified_by_operator`,
`company_size_verified_at`, `company_size_note`.

Dal 26/11/2026 il calcolo **aggrega** associate e collegate, come prescrive
l'Allegato I art. 6: collegate al 100%, associate pro quota. Ma solo quando il
gruppo è **completo** — se manca il bilancio di una collegata la classe resta
quella della singola impresa, dichiarata come tale. Dettagli e le cinque cose
che il calcolo di proposito non fa: [STRUTTURA_SOCIETARIA.md](STRUTTURA_SOCIETARIA.md)
§ 6.

Il calcolo continua a **non decidere**: i rapporti tramite persone fisiche e le
operazioni sulla proprietà non li vede, e l'interfaccia lo dice.

### 2.6 Avvisi, rendicontazione, abbinamento

```mermaid
erDiagram
    clients ||--o{ alerts : ""
    grant_applications |o--o{ alerts : ""
    grant_applications ||--o{ grant_reports : "SAL e finale"
    grant_programs ||--o{ grant_report_templates : ""
    clients ||--o{ grant_opportunities : "opportunità"
    grant_programs ||--o{ grant_opportunities : ""
    grant_opportunities |o--o| grant_applications : "conversione"
    client_needs ||--o{ grant_opportunity_needs : ""
    grant_opportunities ||--o{ grant_opportunity_needs : ""
    technology_partners ||--o{ technology_partner_needs : ""
```

**`alerts`** — `type`, `severity`, `staff_message`, `client_message`
(**nullable: se è vuoto il cliente non vede nulla**), `due_date`, `status` ∈
`aperto`, `preso_in_carico`, `risolto`, `ignorato` + `resolution_note`,
`assigned_to`, `dedupe_key` (unico fra gli avvisi aperti: lo stesso avviso non
nasce due volte).

**`grant_reports`** / **`grant_report_templates`** / **`grant_report_expenses`**
— il generatore prepara elenco spese per capitolo, quadro riepilogativo,
elenco pagamenti e allegati, e impacchetta uno ZIP con nomi file secondo una
convenzione configurabile. La compilazione dei portali regionali resta manuale.

**`client_needs`** — `category`, `title`, `description`, `origin` ∈
`survey_gap`, `intervention`, `tech_census`, `manual` + riferimento
polimorfico all'origine. L'import dai gap dell'Ascolto, dagli Interventi e dal
Censimento è **un'azione esplicita**, non automatica.

**`grant_opportunities`** — `score`, `reasons` (JSON leggibile: perché questo
bando per questa azienda), `status` ∈ `proposta_sistema` → `approvata_staff` |
`scartata` → `inviata_cliente` → `accettata` | `rifiutata`.
**Il cliente vede solo `inviata_cliente` e oltre. Nessun invio automatico.**

**`technology_partners`** — soluzioni e fornitori proponibili per un bisogno
(es. recupero degli scarti produttivi). Solo dati, nessuna logica: serve in
futuro al dossier TecnoNidi.

### 2.7 Onboarding

**`client_onboardings`** — `status` ∈ `richiesta`,
`appuntamento_da_confermare`, `appuntamento_fissato`, `analisi_iniziale`,
`scheda_completata`, `valutazione`, `opportunita_inviate`, `convertito`,
`chiuso`; `appointment_proposed_at` (lo propone il cliente),
`appointment_at` (lo confermano in studio), `google_calendar_event_id`,
`owner_user_id`, `notes` (staff) e `client_notes`.
**`client_onboarding_documents`** — la checklist dei documenti base da
caricare, collegata ai `client_documents` quando arrivano.

---

## 3. Piano di migrazione dei dati esistenti

Tre migrazioni di schema e una di dati, tutte reversibili, tutte idempotenti.

| # | Operazione | Reversibilità |
| --- | --- | --- |
| 1 | `Schema::rename('grant_references', 'grant_programs')` | `down()` rinomina all'indietro. |
| 2 | Aggiunta delle colonne nuove a `grant_programs` | `down()` le elimina. I dati preesistenti (nome, ente, descrizione, i tre id Drive) non vengono toccati. |
| 3 | Creazione delle tabelle nuove | `down()` le elimina in ordine inverso. |
| 4 | **Migrazione dati**: ogni `project` con `grant_reference_id` genera una `grant_application`; ogni `project_grant_checklist` genera un `grant_application_document` | `down()` elimina solo le righe create dalla migrazione, riconosciute da `migrated_from_project_id` / `migrated_from_checklist_id`. |

**Mappatura progetto → pratica.**

| Da `projects` | A `grant_applications` |
| --- | --- |
| `client_id` | `client_id` |
| `id` | `project_id` e `migrated_from_project_id` |
| `grant_reference_id` | `grant_program_id` |
| `total_investment_amount` | `planned_investment_amount` |
| `cig_code` | `cig` |
| `final_reporting_due_date` | `final_reporting_due_date` |
| `start_date` | `requested_at` |
| stato del progetto | `status` iniziale, dedotto in modo prudente: `in_preparazione` se il progetto è aperto, `chiusa` se è chiuso |

**Mappatura checklist → documento di pratica.** `document_name` →
`grant_application_documents.note` e, se esiste un `document_types` con lo
stesso nome, collegamento al tipo. `status` `todo`/`in_progress` → `missing`,
`done` → `provided`. `google_drive_file_id`/`_url` si conservano sul record.

**Le colonne vecchie restano.** `projects.grant_reference_id`,
`total_investment_amount`, `cig_code`, `final_reporting_due_date` e la tabella
`project_grant_checklists` **non vengono eliminate in questa fase**. Si
rimuovono in una migrazione separata, dopo che la fase 3 è stata validata in
esercizio. Motivo: se la mappatura si rivela sbagliata su un dato reale, il
dato originale deve essere ancora lì.

**Idempotenza.** La migrazione dati salta i progetti per cui esiste già una
pratica con quel `migrated_from_project_id`. Rieseguirla non duplica nulla.

---

## 4. Ciclo di vita della pratica

```mermaid
stateDiagram-v2
    [*] --> richiesta
    richiesta --> valutazione_preliminare
    valutazione_preliminare --> in_preparazione
    valutazione_preliminare --> archiviata
    in_preparazione --> presentata
    presentata --> in_istruttoria
    in_istruttoria --> ammessa
    in_istruttoria --> non_ammessa
    ammessa --> in_realizzazione
    in_realizzazione --> sal_in_corso
    sal_in_corso --> in_realizzazione
    in_realizzazione --> rendicontazione_finale
    sal_in_corso --> rendicontazione_finale
    rendicontazione_finale --> erogata
    erogata --> chiusa
    non_ammessa --> archiviata
    chiusa --> [*]
    richiesta --> rinunciata
    in_preparazione --> rinunciata
    presentata --> rinunciata
```

Le transizioni ammesse stanno in una classe dedicata
(`App\Services\Grants\GrantApplicationStateMachine`), non sparse nei
controller. Ogni transizione può avere **precondizioni**: per passare a
`presentata` servono tutti i documenti obbligatori della fase `application`.
Ogni passaggio scrive una riga in `grant_application_status_history` con
utente, data e nota.

Ogni stato ha due testi: uno per lo staff e uno **per il cliente**, in
linguaggio semplice («Abbiamo inviato la domanda alla Regione, ora attendiamo
la valutazione»).

---

## 5. Parametri configurabili

In `config/finanza.php`, non nel codice:

- massimale e durata del periodo mobile **de minimis** (generale, agricoltura,
  pesca, SIEG);
- soglie per la **dimensione d'impresa** (ULA, fatturato, attivo);
- dimensione massima dei file caricati e tipi MIME ammessi;
- convenzione di denominazione dei file negli ZIP di rendicontazione;
- giorni di preavviso per gli avvisi di scadenza;
- giorni dopo i quali una pratica ferma nello stesso stato genera un avviso.

Tutto ciò che riguarda un singolo bando (percentuali, capitoli, regole,
scadenze) sta nel catalogo, non in configurazione.

---

### Cruscotto

| Chiave | Default | Cosa decide |
| --- | --- | --- |
| `finanza.dashboard.deadline_window_days` | 30 | Quanti giorni avanti guarda il widget delle scadenze. Le scadenze passate degli ultimi 30 giorni si mostrano comunque: una scadenza passata e non gestita e' il motivo per cui si guarda un cruscotto. |

## 6. Da validare con Serena

Questi valori sono presenti nei seeder di esempio e nei default, **marcati
`// DA VALIDARE CON SERENA`**, e l'interfaccia li mostra con l'avviso «Regola
da validare». Non sono stati verificati su fonte normativa:

1. La struttura MiniPIA usata nel seeder, in particolare la regola
   «innovazione + marketing ≥ 10% dell'investimento totale».
2. Massimale e periodo mobile del de minimis.
3. Le soglie di dimensione d'impresa.
4. La validità predefinita in giorni di visura e DURC.
5. Le fasi in cui ciascun documento è richiesto.

---

## 7. Domande aperte per il committente

- **Chi gestisce il catalogo dei bandi?** Oggi l'accesso è riservato
  all'`admin`. Serve che anche gli `editor` possano creare e modificare bandi,
  o solo consultarli? *(assunzione provvisoria: admin scrive, editor legge)*
- **Tag ESG / economia circolare / crisi d'impresa:** in questa fase sono solo
  campi dati. Quali categorie esattamente, e chi le assegna?
- **Google Calendar per gli appuntamenti di onboarding:** l'integrazione
  Workspace esiste già. Va attivata la creazione dell'evento?

### Area Cliente (fase 4)

- ~~**Notifiche: quali eventi e con che frequenza?**~~ **Risposto dal
  committente (16/11/2026):** notifiche in piattaforma, **nessuna email per
  evento**, un solo **digest giornaliero**. Implementato in fase 4.B.1.
- ~~**Chi scrive l'informativa privacy?**~~ **Risposto dal committente
  (16/11/2026):** il DPO è il committente stesso. Il testo si scrive
  dall'Area Configurazioni («Testi dell'Area Cliente»), versionato; il gate
  della presa d'atto si accende solo quando esiste una versione pubblicata, e
  nessun testo segnaposto viene mai mostrato come informativa. **Azione a
  carico del committente: scrivere e pubblicare l'informativa prima del
  go-live.**
- ~~**Il `client_owner` invita i colleghi?**~~ **Risposto dal committente
  (16/11/2026):** l'invito resta all'admin e copre entrambe le categorie,
  colleghi interni (editor/viewer) e utenti cliente. Il `client_owner` non
  invita, e i due sotto-ruoli restano equivalenti.


---

## 8. Stato dell'implementazione

| Parte | Stato |
| --- | --- |
| 3.1 Catalogo bandi (capitoli, intensità, regole, documenti richiesti) | fatta |
| 3.2 Pratica, ciclo di vita, migrazione dati | fatta |
| 3.3 Piano investimenti e varianti | fatta (import da Excel e estrazione AI dalla domanda: predisposti `source` e bozze, implementazione nella parte successiva) |
| 3.4 Spese e bussola | fatta (import XML/P7M, suggerimento capitolo, pagamenti, verifica regole; **estrazione AI da PDF** dal 18/11/2026 — il tracciato strutturato resta sempre prima; import massivo da Drive nella parte successiva) |
| 3.5 Archivio documentale | fatta (caricamento con verifica MIME reale, download tracciato, versioni, verifica/rifiuto, riuso fra pratiche, hook antivirus) |
| 3.6 Scheda azienda | fatta (dimensione d impresa, plafond de minimis, registro aiuti, cumulo; **estrazione AI dal bilancio** dal 18/11/2026: due esercizi per documento, e un dato confermato non si sovrascrive) |
| 3.7 Avvisi | fatta (scadenze, stalli, regole, plafond, pagamenti; deduplica, chiusura automatica, digest giornaliero) |
| **3.6-bis** Capienza aiuti di stato | fatta (18/11/2026): il registro si riempie da se' alla concessione, e la capienza dice anche cosa resterebbe concedendo le domande in corso |
| 3.8 Rendicontazione | fatta (quadro spese XLSX, elenco pagamenti, ZIP allegati con convenzione per bando; i moduli dei portali restano manuali) |
| 3.9 Bisogni e abbinamento | fatta (import espliciti, matcher settimanale, flusso con approvazione umana, partner tecnologici come soli dati) |
| 3.10 Onboarding | fatta (percorso, appuntamento con doppia data, checklist documenti base; **evento Google Calendar attivo** dal 18/11/2026: si crea alla conferma, non alla proposta) |
| 3.11 Predisposizioni per integrazioni | fatta (InvoiceSourceConnector, clients.external_ref, technology_partners come soli dati) |
| **4.A** Area Cliente: perimetro, allowlist dei campi, layout mobile-first | fatta |
| **4.B.1** Notifiche in-app e digest giornaliero | fatta (nessuna email per evento, per scelta del committente) |
| **4.B.2** Guida, informativa privacy versionata, consenso AI dal cliente | fatta (i testi li scrive il committente dall'Area Configurazioni) |
| **4.B.3** Richiesta di approfondimento dal cliente | fatta (diventa un avviso per lo studio, non una email) |
| **5** Cruscotto staff per ruolo e filtri dell'elenco pratiche | fatta (otto widget, tutti filtrati su `visibleTo`; carico per operatore solo all'admin) |
| **5-bis.A** PlanVarianceService, ore per azione, inserimento ore | fatta (i conti li fa PHP, non l'AI) |
| **5-bis.B** Catalogo di 12 strumenti di lettura per l'assistente | fatta (il catalogo e' il limite; isolamento verificato su tutti) |
| **5-bis.C** Orchestrazione, chat, cronologia, «dati usati», feedback, export | fatta (scelta JSON validata in PHP invece del function calling nativo: vedi docs/ASSISTENTE_AI.md) |
| **5-bis.D** Livello 2: text-to-SQL su view `ai_v_*` | da fare |
| **5-bis.E** Report settimanale «programmato contro fatto» | fatta (lunedi' 07:30, una mail per operatore; si manda anche quando e' tutto a posto) |

### Come si aggiunge una risorsa legata a un cliente

Due punti vanno aggiornati insieme, e un test lo verifica:

1. `App\Http\Middleware\EnsureProjectAccess::GUARDED_PARAMETERS` — il
   parametro di rotta e la classe del modello;
2. `Tests\Feature\Security\RouteCoverageTest::PARAMETRI_RISORSA` — lo stesso
   parametro.

Se i due elenchi divergono,
`test_i_parametri_sorvegliati_coincidono_con_il_middleware` fallisce. Senza
quel controllo, aggiungere il parametro a uno solo dei due lascerebbe un buco
silenzioso: il test resterebbe verde senza controllare la risorsa nuova.

### Precondizioni delle transizioni

Stanno in `GrantApplicationStateMachine`, non nei controller, perché le
transizioni si attraversano da più punti — pagina pratica, conversione di
un'opportunità, azione del cliente, comando schedulato — e un solo punto
dimenticato basterebbe per avere una pratica «presentata» senza i documenti
obbligatori.

| Transizione | Cosa serve |
| --- | --- |
| → `presentata` | tutti i documenti obbligatori della fase Domanda verificati, e almeno un importo fra investimento previsto e agevolazione richiesta |
| → `ammessa` | data di concessione e agevolazione concessa |
| → `in_realizzazione` | data di inizio investimento o di concessione |
| → `rendicontazione_finale` | documenti obbligatori della rendicontazione finale verificati |
| → `erogata` | importo erogato |

`provided` (documento caricato) **non** soddisfa un requisito: solo
`verified`. Un documento caricato ma non controllato potrebbe essere la pagina
sbagliata.

Lo `status` non è fra i campi accettati dai FormRequest della pratica: si
cambia solo attraverso le transizioni. Accettarlo in un form permetterebbe di
aggirare le precondizioni.

---

## 9. Piano investimenti: perché le versioni

Il piano **non si sovrascrive**. Ogni modifica dopo la presentazione crea una
versione nuova e la precedente resta.

Non è prudenza astratta. In rendicontazione va dimostrato lo scostamento
rispetto al piano **approvato dall'ente**: se a database restasse solo
l'ultima modifica, quel confronto sarebbe impossibile da calcolare, e nessuno
saprebbe più cosa conteneva la domanda presentata.

| Regola | Dove vive | Perché |
| --- | --- | --- |
| Una variante pretende una motivazione | `InvestmentPlanService::createVersion` | A mesi di distanza, «il piano è cambiato» non si ricostruisce. Il motivo serve in rendicontazione. |
| Dopo `submitted_at` il piano non si modifica in loco | `InvestmentPlanService::updateItems` | Modificarlo perderebbe traccia di cosa era stato presentato. |
| Una sola versione `is_current` per pratica | `makeCurrent()` in transazione | Due renderebbero ambiguo ogni confronto fra previsto e speso. |
| Una bozza non è il piano vigente | `is_draft` + `confirmDraft()` | Un'estrazione AI sbagliata falserebbe tutto l'avanzamento. La conferma è di una persona, con nome e data. |
| Solo le bozze si eliminano | `discardDraft()` | Una versione confermata è un documento storico della pratica. |

**Il fornitore è un'informazione di controllo, non un vincolo.** Il criterio
di rendicontazione è il **capitolo di spesa**: cambiare fornitore è ammesso.
Quando arriverà una fattura da un fornitore diverso da quello previsto, il
sistema mostrerà un avviso informativo e non bloccherà nulla.

**Il confronto fra versioni è per capitolo, non per voce.** Una voce che cambia
fornitore restando nello stesso capitolo non è una variazione del piano. Un
capitolo che sparisce compare nel confronto con importo zero, altrimenti la
riga svanirebbe e la differenza non si vedrebbe.

**Deduplica dei fornitori per partita IVA normalizzata.** Le fatture
elettroniche scrivono la ragione sociale ogni volta un po' diversa e la P.IVA
con o senza prefisso `IT`, con spazi e con punti: senza normalizzazione lo
stesso fornitore comparirebbe tre volte sulla bussola. La normalizzazione
rimuove il prefisso `IT` solo quando è seguito da 11 cifre, così una P.IVA
estera come `DE123456789` non viene decapitata.

I fornitori sono **per cliente**, non globali: la stessa P.IVA può servire due
aziende, e un'anagrafica condivisa farebbe trasparire da chi compra un cliente
verso chi guarda l'altro.

**Due controlli di validazione che l'`exists` da solo non darebbe:** il
capitolo di spesa deve appartenere al bando *di questa pratica* (altrimenti la
bussola calcolerebbe quote su categorie estranee) e il fornitore deve essere in
anagrafica *di questa azienda*.

---

## 10. La bussola: come si leggono i numeri

Tre numeri distinti per capitolo, e la distinzione è il punto.

| Numero | Cosa contiene | Perché separato |
| --- | --- | --- |
| **Confermato** | spese in stato `confermata` o `rendicontata` | È l'unico su cui si può contare: una persona le ha verificate. |
| **In verifica** | spese `caricata` o `da_verificare` | Sapere che ci sono cambia la lettura: «siamo al 60%» e «siamo al 60% più un 15% in verifica» portano a decisioni diverse. |
| **Atteso** | quanto resta da fatturare sulle voci di piano | Un preventivo da 70.000 € con una fattura da 20.000 € non è una voce conclusa: ne mancano 50.000. |

Il **residuo** si calcola sul confermato. Se includesse le spese in verifica,
una spesa poi scartata farebbe risultare speso un importo che non è
ammissibile.

L'importo che conta è l'**ammissibile** quando è indicato, altrimenti
l'imponibile. **Il totale documento non si usa mai**: l'IVA di norma non è
ammissibile, e sommare i totali gonfierebbe la bussola di circa un quinto.

Le spese **senza capitolo** — quelle appena importate — non entrano in nessun
capitolo, ma vengono dichiarate a parte: tacerle farebbe sembrare che i totali
non quadrino senza che nessuno capisca perché.

### Gli stessi numeri su tutte le pratiche: i capitoli di spesa

`/capitoli-spesa` risponde a una domanda che la bussola non copre: **su cosa si
sta spendendo**, e dove il pianificato non si sta trasformando in speso. Non si
ricava guardando venti bussole una per una.

Vive nello **stesso servizio** della bussola
(`CompassService::chaptersAcross()`) e non in uno nuovo. Il motivo è che le
definizioni in gioco — quali stati contano, quanto è rendicontabile di una
fattura, cosa resta da fatturare su una voce di piano — erano riscrivibili in un
secondo modo, e due letture che divergono danno due risposte alla stessa
domanda. Il test `test_i_numeri_coincidono_con_la_bussola_della_pratica`
confronta le due su una pratica sola, capitolo per capitolo.

Tre cose si possono leggere male, e la pagina le dichiara invece di tacerle:

- **i capitoli si raggruppano per bando, non per codice.** «IMP» di due bandi
  diversi sono due cose diverse — definizioni, tetti e ammissibilità propri — e
  sommarle darebbe un totale che non significa niente;
- **il tetto per capitolo è per pratica, quindi non si somma.** Confrontarlo con
  il totale di dieci pratiche farebbe risultare sfondato un capitolo che nessuna
  singola pratica ha sforato, e un allarme rosso falso insegna a ignorare quelli
  veri. Si contano le pratiche che sforano, e si dice quante;
- **le pratiche senza piano si dichiarano.** I loro importi pianificati non
  esistono: senza quella riga si leggerebbe «lo studio ha pianificato un
  milione» come se riguardasse tutte le pratiche.

L'aggregato è filtrato da `visibleTo()` come ogni altro elenco: un totale di
studio mostrato a chi non vede quei clienti sarebbe una fuga di dati travestita
da numero.

### Le regole si verificano sulla proiezione, non sul confermato

Al 30% dell'investimento ogni quota minima risulterebbe violata, e l'operatore
si troverebbe allarmi rossi su una pratica che sta andando bene. Il riferimento
è il **massimo fra previsto in piano e confermato** per ciascun capitolo: il
piano quando le spese non sono ancora arrivate, il consuntivo quando il piano
è già stato superato nei fatti.

### Il numero accanto al messaggio

«Innovazione è sotto soglia» non dice cosa fare. «Mancano circa 8.889 €» sì.

Il mancante si calcola sul totale **proiettato**, tenendo conto che aggiungere
spesa alza anche il totale:

```
(importo + x) / (totale + x) = quota   ->   x = (quota * totale - importo) / (1 - quota)
```

Con 2.000 € su 100.000 € e una quota minima del 10% non bastano 8.000 €:
servono 8.888,89 €.

### Dove le regole fermano la pratica, e dove no

| Momento | Comportamento | Perché |
| --- | --- | --- |
| Registrazione di una spesa | **Non blocca mai** | Una spesa si registra sempre, anche se sfora: nasconderla renderebbe la bussola inutile proprio quando serve. |
| Presentazione della domanda | **Non blocca** | Il piano è un'ipotesi e le spese non esistono ancora. |
| Passaggio a rendicontazione finale | **Blocca** se una regola `blocking` è violata | È il momento in cui una quota violata diventa un importo non ammissibile, e l'ultimo utile per rimediare. |

Una regola **senza il suo parametro** non viene ignorata: viene segnalata come
«non verificata». Tacerla la farebbe sembrare rispettata, che è il caso
peggiore.

### Il suggerimento del capitolo propone, non decide

`suggested_category_id` e `grant_expense_category_id` sono colonne distinte: la
prima è ciò che il sistema propone, la seconda ciò che una persona ha
confermato. Tenerle insieme renderebbe impossibile distinguere una
classificazione verificata da una indovinata.

Due segnali, in ordine di affidabilità:

1. **Il fornitore previsto in piano** (confidenza 0,8, configurabile). Nessuna
   AI, nessun dato che esce. Se lo stesso fornitore serve due capitoli diversi,
   non si indovina: meglio nessun suggerimento che uno sbagliato.
2. **Le parole delle descrizioni di riga**, confrontate con il nome del
   capitolo e con le voci di piano. Confidenza limitata a 0,75: una
   corrispondenza testuale non deve mai sembrare tanto sicura quanto il
   fornitore previsto.

Sotto `finanza.expense_suggestion.min_confidence` il suggerimento **non si
mostra**: uno debole porta l'operatore a confermare senza guardare.

Accettare il suggerimento è un'azione esplicita, e **non conferma la spesa**:
assegnare il capitolo e confermare sono due passaggi separati.

### Import FatturaPA: nessuna AI

Il contenuto di una fattura elettronica è già strutturato. Fornitore, numero,
data, righe e totali si leggono dall'XML (il `.p7m` viene scompattato con
OpenSSL dal parser già in uso). Mandare a un modello dati che si leggono con un
parser significherebbe far uscire la contabilità di un'azienda senza alcun
guadagno.

L'**originale si conserva** sul disco privato: in sede di controllo l'ente
chiede il file firmato, non i dati che ne abbiamo estratto.

I **duplicati** si riconoscono per hash del file, oppure per fornitore + numero
+ anno. Si **segnalano senza bloccare**: una nota di credito può portare lo
stesso numero, e impedirne il salvataggio renderebbe impossibile registrarla.

### Pagamenti

Una fattura non pagata non si rendiconta, e scoprirlo in sede di SAL significa
rifare il lavoro. I pagamenti sono una tabella e non un flag «pagata sì/no»
perché i pagamenti rateali sono la norma.

`has_grant_reference` registra se la causale riporta il CUP. Alcuni bandi lo
pretendono, e scoprirlo in rendicontazione è troppo tardi per rifare il
bonifico.

Il confronto «fattura saldata» usa il **totale documento**, non l'imponibile:
il bonifico comprende l'IVA. C'è una tolleranza di un centesimo per gli
arrotondamenti sulle rate.
