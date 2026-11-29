# Standard operativo per generare nuove schede di Mappatura Processi/Procedure

Questo documento va passato a Claude per produrre nuove schede compatibili con il software FIANCA Growth (modulo `processes`).

Obiettivo: ottenere output coerente, completo e importabile senza reinterpretazioni.

## 1) Regole generali obbligatorie

- Lingua: italiano professionale, chiaro, sintetico, operativo.
- Non inventare aziende, persone, strumenti o codici non presenti nei dati sorgente.
- Se un dato non e' disponibile, usare: `Non specificato`.
- Non lasciare campi vuoti.
- Evitare frasi generiche: ogni campo deve essere contestuale alla scheda.
- Distinguere sempre `processo` (macro-flusso) e `procedura` (istruzione operativa puntuale).

## 2) Distinzione formale tra Processo e Procedura

- `kind = process`
  - Macro flusso end-to-end.
  - Non ha `parent_code`.
- `kind = procedure`
  - Sotto-flusso operativo dettagliato.
  - Deve avere `parent_code` valorizzato con codice di un processo esistente (es. `CGE.P03`).

## 3) Convenzione codici

- Processi: `CGE.PNN` (es. `CGE.P01`) oppure altra famiglia coerente gia' presente nel progetto.
- Procedure: `CGE.PRNN`, `CCA.PRNN`, ecc., in continuita' con la nomenclatura del progetto.
- `code` deve essere univoco nel progetto.

## 4) Mappa campi software (target DB `processes`)

Compilare SEMPRE i seguenti campi funzionali:

- `kind` -> `process` | `procedure`
- `code` -> codice scheda
- `parent_code` -> obbligatorio se `kind=procedure`, altrimenti `null`
- `area` -> uno tra:
  - `direzione`
  - `commerciale`
  - `marketing`
  - `operativo`
  - `amministrazione`
  - `hr`
  - `qualita`
  - `it_sicurezza`
  - `logistica`
  - `other`
- `name` -> nome processo/procedura
- `operator_name` -> nome operatore
- `owner_role` -> ruolo/figura di riferimento
- `functional_area` -> funzione/reparto
- `geographic_area` -> area geografica/sede/cantiere
- `target_customers` -> destinatari interni/esterni
- `requests_summary` -> richieste tipiche
- `recurring_tasks` -> compiti ricorrenti
- `trigger_event` -> cosa attiva il processo
- `participants_by_step` -> chi e' coinvolto per step
- `description` -> obiettivo del processo
- `input_description` -> input
- `output_description` -> output
- `tools_used` -> strumenti/sistemi utilizzati
- `documents_modules` -> documenti/moduli compilati
- `criticalities` -> criticita' e rischi rilevati
- `consultant_observations` -> osservazioni consulente/prossimi passi
- `improvement_opportunities` -> miglioramenti proposti
- `has_written_procedure` -> `yes` | `partial` | `no`
- `is_centralized` -> `true` | `false`

## 5) Qualita' contenuti per campo (linee guida)

- `description`: massimo focus su scopo di business e risultato atteso.
- `trigger_event`: evento iniziale verificabile (non generico).
- `participants_by_step`: elencare step in sequenza (Step 1, Step 2, ...).
- `criticalities`: rischi concreti con impatto operativo.
- `consultant_observations`: azioni pratiche e prossimi passi.
- `improvement_opportunities`: miglioramenti implementabili (breve/medio termine).

## 6) Formato output richiesto a Claude

Claude deve restituire **solo JSON valido**, senza commenti fuori JSON.

```json
{
  "records": [
    {
      "kind": "process",
      "code": "CGE.P06",
      "parent_code": null,
      "area": "amministrazione",
      "name": "Nome processo",
      "operator_name": "Nome Cognome",
      "owner_role": "Ruolo",
      "functional_area": "Area funzionale",
      "geographic_area": "Area geografica",
      "target_customers": "Target clienti",
      "requests_summary": "Richieste tipiche",
      "recurring_tasks": "Compiti ricorrenti",
      "trigger_event": "Evento di attivazione",
      "participants_by_step": "Step 1 - ... Step 2 - ...",
      "description": "Descrizione / obiettivo",
      "input_description": "Input del processo",
      "output_description": "Output del processo",
      "tools_used": "Strumenti / sistemi utilizzati",
      "documents_modules": "Documenti / moduli compilati",
      "criticalities": "Criticita' e rischi rilevati",
      "consultant_observations": "Osservazioni consulente / prossimi passi",
      "improvement_opportunities": "Cosa puo' essere migliorato",
      "has_written_procedure": "partial",
      "is_centralized": false
    }
  ]
}
```

## 7) Vincoli di validazione prima della consegna

Claude deve autocontrollare:

1. Nessun campo obbligatorio vuoto.
2. `kind=procedure` -> `parent_code` valorizzato.
3. `kind=process` -> `parent_code=null`.
4. `area` ammessa dalla whitelist.
5. `has_written_procedure` ammesso (`yes|partial|no`).
6. `is_centralized` booleano.
7. `code` univoco nel batch.
8. Testi coerenti con il contesto della scheda (no copia/incolla generico).

## 8) Prompt pronto all'uso (da incollare a Claude)

Usa questo blocco come istruzione iniziale:

```text
Genera nuove schede di mappatura processi/procedure seguendo rigorosamente lo standard allegato.
Requisiti:
- output SOLO JSON valido
- nessun campo vuoto (usa "Non specificato" se manca una fonte)
- distinzione obbligatoria tra process e procedure
- parent_code obbligatorio per procedure
- area solo da whitelist
- contenuti concreti e operativi, non generici
Restituisci la chiave root "records" con array di oggetti.
```
