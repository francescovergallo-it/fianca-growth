#!/usr/bin/env python3
"""Genera database/data/master_cursor_import_records.json (43 schede)."""

import json
from pathlib import Path

OUT = Path(__file__).resolve().parents[1] / "database" / "data" / "master_cursor_import_records.json"


def P(code, name, area, op, role, func, geo, **kw):
    return {
        "kind": "process",
        "code": code,
        "parent_code": None,
        "area": area,
        "name": name,
        "operator_name": op,
        "owner_role": role,
        "functional_area": func,
        "geographic_area": geo,
        **kw,
    }


def R(code, parent, name, area, op, role, func, geo, **kw):
    return {
        "kind": "procedure",
        "code": code,
        "parent_code": parent,
        "area": area,
        "name": name,
        "operator_name": op,
        "owner_role": role,
        "functional_area": func,
        "geographic_area": geo,
        **kw,
    }


def base(**kw):
    defaults = {
        "target_customers": "Non specificato",
        "requests_summary": "Non specificato",
        "recurring_tasks": "Non specificato",
        "trigger_event": "Non specificato",
        "participants_by_step": "Non specificato",
        "description": "Non specificato",
        "input_description": "Non specificato",
        "output_description": "Non specificato",
        "tools_used": "Non specificato",
        "documents_modules": "Non specificato",
        "criticalities": "Non specificato",
        "consultant_observations": "Non specificato",
        "improvement_opportunities": "Non specificato",
        "has_written_procedure": "no",
        "is_centralized": False,
    }
    defaults.update(kw)
    if defaults.get("description") == "Non specificato" and "name" in kw:
        defaults["description"] = f"Gestire in modo strutturato: {kw.get('name', '')}."
    return defaults


records = []

# --- UGA Gaia Battino (13) ---
records.append(base(**P(
    "UGA.P01", "Gestione del Processo di Gara", "commerciale", "Gaia Battino",
    "Responsabile Ufficio Gare e Appalti", "Ufficio Gare e Appalti",
    "Sede centrale DBR/FBI/2F — Puglia",
    target_customers="Stazioni appaltanti pubbliche e private; Fabio De Bartolomeo; team tecnico (Michele, Nicola, Marco)",
    requests_summary="Ricercare bandi, valutarne la convenienza, produrre documentazione amministrativa e inviare offerta entro scadenza",
    recurring_tasks="Monitoraggio piattaforme bandi\nAnalisi disciplinare\nSopralluogo obbligatorio\nDocumentazione gara\nPolizza provvisoria\nInvio piattaforma",
    trigger_event="Identificazione gara in cartella server o su piattaforme monitorate",
    participants_by_step="Step 1 – Gaia/Fabio/Piero: identificano gara\nStep 2 – Fabio: decide partecipazione\nStep 3 – Gaia: check-list documentazione\nStep 4 – Team tecnico: offerta tecnica\nStep 5 – Gaia: sopralluogo e polizza\nStep 6 – Gaia: invio piattaforma",
    description="Gestire il ciclo completo di partecipazione a gara dalla ricerca bando all'invio offerta.",
    input_description="Bando, decisione Fabio, offerta tecnica, ribasso economico",
    output_description="Offerta inviata, ricevuta consegna, polizza provvisoria attiva",
    tools_used="Piattaforme gara (TuttoGare, QP, MEPA), server/cartella gare, email, firma digitale, Excel",
    documents_modules="Disciplinare, domanda, dichiarazioni, DGUE, polizza provvisoria, offerte",
    criticalities="Nessuna notifica automatica cartella gare; tempi compressi; problemi MEPA; ribasso solo verbale",
    consultant_observations="Priorità: alert automatico caricamento gara + check-list per tipo gara.",
    improvement_opportunities="Alert email/WhatsApp su nuova gara; calendario milestone; template SA ricorrenti; registro esiti",
    has_written_procedure="partial",
    is_centralized=True,
)))

uga_pr = [
    ("UGA.PR01", "UGA.P01", "Monitoraggio e Ricerca Bandi",
     "Identificare bandi e segnalarli a Fabio",
     "NESSUN TIMING STRUTTURATO; nessuna notifica quando Fabio carica bando; nessun registro gare scartate"),
    ("UGA.PR02", "UGA.P01", "Valutazione Disciplinare e Decisione Partecipazione",
     "Analizzare disciplinare e supportare decisione go/no-go",
     "Decisione spesso urgente; criteri non formalizzati; dipendenza da disponibilità Fabio"),
    ("UGA.PR03", "UGA.P01", "Gestione Sopralluogo Obbligatorio",
     "Organizzare e documentare sopralluogo di gara",
     "Sopralluoghi ravvicinati; costi/logistica non sempre preventivati"),
    ("UGA.PR04", "UGA.P01", "Produzione Documentazione Amministrativa di Gara",
     "Assemblare domanda, dichiarazioni e allegati amministrativi",
     "Check-list non standardizzata per ogni piattaforma"),
    ("UGA.PR05", "UGA.P01", "Invio Offerta su Piattaforma e Chiusura Gara",
     "Caricare offerta e ottenere ricevuta di consegna",
     "MEPA e altre piattaforme con errori tecnici ricorrenti"),
    ("UGA.PR06", "UGA.P02", "Emissione Polizza Provvisoria di Gara",
     "Richiedere ed attivare polizza provvisoria",
     "Email non standardizzate; tempi assicuratori variabili"),
    ("UGA.PR07", "UGA.P02", "Emissione Polizza Definitiva e CAR",
     "Attivare polizza definitiva e CAR post-aggiudicazione",
     "Massimali assicurativi esauriti su alcune compagnie"),
    ("UGA.PR08", "UGA.P02", "Gestione Svincolo e Monitoraggio Scadenze Polizze",
     "Monitorare scadenze e svincolare polizze a completamento",
     "CRITICITÀ ALTA: rischio excursione polizze; Excel senza alert; caso Martina Franca"),
    ("UGA.PR09", "UGA.P03", "Monitoraggio PEC e Smistamento Comunicazioni",
     "Leggere PEC istituzionali e smistare azioni",
     "PEC urgenti senza SLA; alcune restano settimane senza risposta"),
    ("UGA.PR10", "UGA.P03", "Gestione Bollette e Utenze Cantieri",
     "Pagare bollette cantieri e imputare costi",
     "CRITICITÀ ALTA: diffide per bollette non pagate; utenze attivate senza comunicazione"),
]

for code, parent, name, summary, crit in uga_pr:
    records.append(base(**R(
        code, parent, name, "commerciale", "Gaia Battino",
        "Responsabile Ufficio Gare e Appalti", "Ufficio Gare e Appalti", "Sede centrale",
        requests_summary=summary,
        description=f"Procedura operativa: {name}.",
        criticalities=crit,
        is_centralized=code in ("UGA.PR08", "UGA.PR10"),
    )))

records[1].update({  # UGA.PR01 dettaglio
    "trigger_event": "Controllo quotidiano piattaforme o aggiornamento cartella server",
    "participants_by_step": "Step 1 – Fabio/Piero: ricerca estesa\nStep 2 – Gaia: piattaforme e cartella\nStep 3 – Gaia: segnalazione a Fabio\nStep 4 – Fabio: decisione",
    "consultant_observations": "Intervento rapido: notifica automatica al salvataggio file in cartella gare.",
    "improvement_opportunities": "Notifica automatica; calendario settimanale controllo; registro gare valutate",
})

records[8].update({  # UGA.PR08
    "recurring_tasks": "Aggiornamento Excel scadenze\nSollecito svincolo\nVerifica bozze polizze\nComunicazione bonifici a Fabio",
    "trigger_event": "Scadenza in Excel o ricezione CRE",
    "consultant_observations": "AZIONE IMMEDIATA: alert email 30/15/7 giorni prima scadenza.",
    "improvement_opportunities": "Alert automatici; registro polizze centralizzato; svincolo entro 5 gg da CRE",
    "has_written_procedure": "no",
})

records[9].update({  # UGA.PR10
    "recurring_tasks": "Ricezione bollette PEC\nIdentificazione cantiere\nCoordinamento pagamento con Fabio\nComunicazione a Francesca",
    "trigger_event": "Arrivo bolletta o diffida via PEC",
    "consultant_observations": "Creare registro utenze per cantiere con responsabile e alert scadenza.",
    "improvement_opportunities": "Registro utenze; regola attivazione entro 24h; alert fine cantiere",
})

records.append(base(**P(
    "UGA.P02", "Gestione Polizze Assicurative Cantieri", "commerciale", "Gaia Battino",
    "Responsabile Ufficio Gare e Appalti", "Ufficio Gare e Appalti", "Sede centrale",
    description="Gestire polizze provvisorie, definitive, CAR e svincoli per tutti i cantieri del gruppo.",
    criticalities="Scadenze su Excel; massimali assicurativi; comunicazione lenta con Generali",
    is_centralized=True,
)))

records.append(base(**P(
    "UGA.P03", "Gestione PEC e Comunicazioni Istituzionali", "commerciale", "Gaia Battino",
    "Responsabile Ufficio Gare e Appalti", "Ufficio Gare e Appalti", "Sede centrale",
    description="Gestire PEC, bollette cantieri e comunicazioni istituzionali con tracciamento e SLA.",
    criticalities="PEC senza protocollo; utenze cantieri non censite",
    is_centralized=True,
)))

# --- TEC (13) ---
records.append(base(**P(
    "TEC.P01", "Gestione Commessa", "operativo", "Nicola Bellavista / Marco Aprea",
    "Responsabile Commesse / Tecnico Architetto Senior", "Tecnico / Gestione Cantieri", "Puglia — cantieri attivi",
    target_customers="DL, Stazione Appaltante, Fabio De Bartolomeo, Francesca Castaldo",
    requests_summary="Gestire commessa da aggiudicazione a chiusura: avvio, SAL, varianti, as-built",
    recurring_tasks="Studio progetto\nSopralluogo avvio\nCoordinamento squadre\nSAL e varianti\nChiusura documentale",
    trigger_event="Aggiudicazione gara o assegnazione diretta da Fabio",
    participants_by_step="Step 1 – Fabio/Gaia: comunicano aggiudicazione\nStep 2 – Tecnico: pianifica\nStep 3 – Sopralluogo e cantierizzazione\nStep 4 – Federica: sicurezza (se notificata)\nStep 5 – SAL e fatturazione via Francesca",
    description="Dirigere tecnicamente la commessa fino alla consegna con documentazione completa.",
    input_description="Elaborati progettuali, computo, personale e mezzi",
    output_description="Cantiere chiuso, SAL fatturati, as-built e verbali",
    tools_used="Primus, AI, server aziendale, email, WhatsApp, Edilconnect",
    documents_modules="Verbali, SAL, CP, varianti, as-built",
    criticalities="Comunicazione interna caotica (caso Massafra); server disorganizzato; SAL informali verso Francesca",
    consultant_observations="Azioni urgenti: regola spostamento mezzi, template SAL, check-list chiusura.",
    improvement_opportunities="Regola mezzi; template email SAL; naming file conmotione; check-list chiusura",
)))

records.append(base(**P(
    "TEC.P02", "Gestione Forniture e Approvvigionamenti", "operativo", "Nicola Bellavista",
    "Responsabile Commesse/Impianti", "Tecnico / Gestione Commesse", "Cantieri attivi",
    description="Gestire richieste preventivi, ordini, consegne e DDT materiali in cantiere.",
    criticalities="Negoziazione prezzi informale; storico fornitori non centralizzato",
    improvement_opportunities="Registro fornitori con storico prezzi e condizioni pagamento",
)))

tec_pr = [
    ("TEC.PR01", "TEC.P01", "Nicola Bellavista", "Studio Preliminare Cantiere e Pianificazione Lavorazioni"),
    ("TEC.PR02", "TEC.P01", "Nicola Bellavista", "Avvio Cantiere: Sopralluogo, Cantierizzazione e Comunicazione DL"),
    ("TEC.PR03", "TEC.P01", "Nicola Bellavista", "Gestione SAL e Documentazione Contabile Cantiere"),
    ("TEC.PR04", "TEC.P01", "Nicola Bellavista", "Gestione Varianti e Non Conformità Progettuali"),
    ("TEC.PR05", "TEC.P01", "Nicola Bellavista", "Chiusura Cantiere e Documentazione Finale (As-Built)"),
    ("TEC.PR06", "TEC.P02", "Nicola Bellavista", "Richiesta e Valutazione Preventivi Fornitori"),
    ("TEC.PR07", "TEC.P02", "Nicola Bellavista", "Gestione Ordini, Consegne e DDT Materiali in Cantiere"),
    ("TEC.PR08", "TEC.P01", "Nicola Bellavista", "Analisi Economica per Gare al Minimo Ribasso"),
    ("TEC.PR09", "TEC.P01", "Marco Aprea", "Revisione Finale Offerta Tecnica (Quality Gate pre-consegna)"),
    ("TEC.PR10", "TEC.P01", "Marco Aprea", "Produzione Elaborati Tecnici e Grafici per Varianti (Primus)"),
    ("TEC.PR11", "TEC.P01", "Marco Aprea", "Gestione Computo Metrico per Controllo Marginalità Cantiere"),
]

for code, parent, op, name in tec_pr:
    records.append(base(**R(
        code, parent, name, "operativo", op,
        "Tecnico cantieri", "Tecnico / Gestione Commesse", "Puglia",
        description=f"Eseguire: {name}.",
        criticalities="Processo prevalentemente informale; dipendenza da competenze individuali",
    )))

# --- SIC (8) ---
records.append(base(**P(
    "SIC.P01", "Gestione Sicurezza Cantieri", "qualita", "Federica Trianni",
    "RSPP / Consulente Sicurezza Esterno", "Sicurezza e Compliance", "Cantieri DBR/FBI/2F — Puglia",
    target_customers="~120 dipendenti; capocantieri; Fabio De Bartolomeo; ASL/ISP",
    requests_summary="Garantire conformità D.Lgs.81/08 con sopralluoghi, documentazione e formazione",
    recurring_tasks="Sopralluoghi\nVerifica DPI e cartellonistica\nScadenze visite mediche/corsi\nOnboarding nuovi assunti",
    trigger_event="Programma autonomo Federica o segnalazione tecnico (inizio cantiere spesso non comunicato)",
    participants_by_step="Step 1 – [MANCANTE] notifica vincita da Gaia\nStep 2-4 – Federica: sopralluogo e NC\nStep 5 – Domenico: DPI",
    description="Tutela salute e sicurezza lavoratori sui cantieri in conformità normativa.",
    input_description="Comunicazione inizio cantiere (mancante), elaborati, Excel scadenze",
    output_description="Cantieri conformi, documentazione aggiornata, operai formati",
    tools_used="WhatsApp, app CIO, fotocamera, Excel, server",
    documents_modules="DVR, nomine, attestati, moduli DPI, fogli informativi",
    criticalities="CRITICITÀ LEGALE: nessuna notifica vincita/inizio cantiere; ~120 dipendenti per un solo consulente",
    consultant_observations="Soluzione a costo zero: notifica automatica vincita + inizio cantiere + distacchi.",
    improvement_opportunities="Notifica automatica; informatizzare Excel scadenze; check-list sopralluogo; cronoprogramma condiviso",
    has_written_procedure="partial",
)))

records.append(base(**P(
    "SIC.P02", "Gestione Documentale Sicurezza", "qualita", "Federica Trianni",
    "RSPP / Consulente Sicurezza Esterno", "Sicurezza e Compliance", "Sede e cantieri",
    description="Mantenere archivio documentale sicurezza aggiornato e accessibile.",
    criticalities="Server disorganizzato; cartelle non trovabili dagli altri",
    improvement_opportunities="Tassonomia standard cartelle server sicurezza",
)))

sic_pr = [
    ("SIC.PR01", "SIC.P01", "Sopralluogo di Avvio e Verifica Cantierizzazione", "CRITICITÀ: manca notifica inizio cantiere"),
    ("SIC.PR02", "SIC.P01", "Sopralluoghi Periodici di Controllo e Non Conformità", "Frequenza non standardizzata"),
    ("SIC.PR03", "SIC.P01", "Briefing Sicurezza Settimanale con Operai", "Solo su alcuni cantieri"),
    ("SIC.PR04", "SIC.P02", "Aggiornamento e Manutenzione DVR per Società", "Aggiornamenti non sempre tempestivi"),
    ("SIC.PR05", "SIC.P02", "Gestione Scadenze Visite Mediche e Attestati Formazione", "CRITICITÀ: Excel senza alert automatici"),
    ("SIC.PR06", "SIC.P02", "Onboarding Sicurezza Nuovi Assunti", "Flusso non collegato ad HR"),
]
for code, parent, name, crit in sic_pr:
    records.append(base(**R(
        code, parent, name, "qualita", "Federica Trianni",
        "RSPP / Consulente Esterno", "Sicurezza e Compliance", "Tutti i cantieri",
        description=f"Procedura: {name}.",
        criticalities=crit,
    )))

# --- RES (7) ---
records.append(base(**P(
    "RES.P01", "Gestione Commesse Restauro e Scavi Archeologici", "operativo",
    "Piero Dell'Erba / Alberto Picciarelli",
    "Responsabile Commesse Restauro e Scavi", "Restauri e Scavi Archeologici",
    "Puglia e cantieri specializzati",
    target_customers="Soprintendenza, DL, archeologi, Fabio De Bartolomeo",
    requests_summary="Gestire commesse restauro/scavo con squadre, SAL e relazioni Soprintendenza",
    recurring_tasks="Briefing squadre\nCoordinamento archeologo\nLogistica materiali speciali\nSAL e varianti",
    trigger_event="Avvio o avanzamento cantiere restauro/scavo",
    description="Gestire commesse specialistiche con conformità Soprintendenza e flusso di cassa.",
    criticalities="Imprevedibilità scavi; DL inadeguati (Lecce/Avetrana); sovraccarico Alberto",
    consultant_observations="Priorità Alberto: template comunicazione DL per protezione PNRR.",
    improvement_opportunities="Template sollecito DL; valutazione fattibilità pre-accettazione; registro campioni materiali",
)))

res_pr = [
    ("RES.PR01", "RES.P01", "Piero Dell'Erba", "Ricerca Bandi Specialistici (Restauri/Scavi) e Valutazione"),
    ("RES.PR02", "RES.P01", "Piero Dell'Erba", "Organizzazione Squadra e Logistica per Scavi Archeologici"),
    ("RES.PR03", "RES.P01", "Piero Dell'Erba", "Coordinamento con Soprintendenza e Archeologo Interno/Esterno"),
    ("RES.PR04", "RES.P01", "Piero Dell'Erba", "Gestione SAL e Varianti Cantieri Restauro/Scavo"),
    ("RES.PR05", "RES.P01", "Alberto Picciarelli", "Briefing Mattutino Quotidiano con le Squadre"),
    ("RES.PR06", "RES.P01", "Alberto Picciarelli", "Gestione Relazione con Soprintendenza e DL su Cantieri Restauro"),
]
for code, parent, op, name in res_pr:
    crit = "CRITICITÀ PNRR su cantieri Lecce/Avetrana" if code == "RES.PR06" else "Dipendenze da Soprintendenza e tempi approvazione"
    records.append(base(**R(
        code, parent, name, "operativo", op,
        "Responsabile Commesse Restauro", "Restauri e Scavi", "Cantieri regionali",
        description=f"Procedura: {name}.",
        criticalities=crit,
    )))

# --- GOC Domenico (2) ---
records.append(base(**R(
    "GOC.PR19", "GOC.P01", "Coordinamento Logistico e Gestione Magazzino Rondinella", "operativo",
    "Domenico Strada", "Capocantiere Senior / Logistica Operativa", "Operativo / Gestione Cantieri", "Magazzino Rondinella — Taranto",
    target_customers="Capocantieri area Taranto; Francesco D'Arcangelo; autisti",
    requests_summary="Distribuire materiali, attrezzature e mezzi dal magazzino centrale ai cantieri",
    recurring_tasks="Disposizioni mattutine da Francesco\nCoordinamento arrivi\nDistribuzione ai cantieri\nComunicazione DPI con Federica",
    trigger_event="Disposizioni mattutine di Francesco o richiesta urgente capocantiere",
    participants_by_step="Step 1 – Francesco: disposizioni\nStep 2 – Domenico: valuta magazzino\nStep 3 – Comunicazione autisti/capocantieri\nStep 4 – Preavviso arrivo materiali",
    description="Hub logistico area Taranto: materiali e mezzi nei tempi corretti.",
    input_description="Disposizioni Francesco, fabbisogni capocantieri, scorte magazzino",
    output_description="Materiali distribuiti, DDT firmati",
    tools_used="WhatsApp, telefono, conoscenza diretta magazzino",
    documents_modules="DDT scarico; nessun registro movimenti interno",
    criticalities="Tutto a memoria; nessun censimento attrezzature; caso betoniera Massafra",
    consultant_observations="Maturità 1/5: rischio blocco se Domenico assente.",
    improvement_opportunities="Registro movimenti mezzi; censimento attrezzature; regola spostamento mezzi",
    is_centralized=True,
)))

records.append(base(**R(
    "GOC.PR20", "GOC.P01", "Coordinamento Trasporti e Arrivi Materiali sui Cantieri", "operativo",
    "Domenico Strada", "Capocantiere Senior / Logistica Operativa", "Operativo / Gestione Cantieri", "Area Taranto",
    description="Coordinare trasporti e preavvisi arrivo materiali ai capocantieri.",
    criticalities="Preavvisi non strutturati; comunicazione solo WhatsApp",
    improvement_opportunities="Preavviso strutturato autista → Domenico → capocantiere (min 1h)",
)))

# Reorder: processes before procedures for same prefix (import script handles order anyway)
process_codes = {r["code"] for r in records if r["kind"] == "process"}
ordered = [r for r in records if r["kind"] == "process"] + [r for r in records if r["kind"] == "procedure"]

OUT.parent.mkdir(parents=True, exist_ok=True)
OUT.write_text(json.dumps({"records": ordered}, ensure_ascii=False, indent=2), encoding="utf-8")
print(f"Scritti {len(ordered)} record in {OUT}")
