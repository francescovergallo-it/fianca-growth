import re
import sqlite3

DB_PATH = r"c:\PIATTAFORMA4A\pan4a\database\database.sqlite"
PROJECT_ID = 1


def flow_type(name: str) -> str:
    n = (name or "").lower()
    if "scadenz" in n or "pagament" in n:
        return "scadenze_pagamenti"
    if "fatture attive" in n or "ciclo attivo" in n:
        return "ciclo_attivo"
    if "fatture passive" in n or "ddt" in n or "credito" in n:
        return "ciclo_passivo"
    if "riconciliazione" in n:
        return "riconciliazione"
    if "configurazione" in n or "anagrafic" in n or "piano dei conti" in n:
        return "configurazione"
    return "generico"


def clean_text(text: str) -> str:
    text = re.sub(r"\s+", " ", (text or "").strip())
    if text and text[-1] not in ".!?":
        text += "."
    return text


def business_criticalities(code: str, name: str) -> str:
    area = "Contabilita' Generale" if code.startswith("CGE") else "Contabilita' Cantieri"
    t = flow_type(name)
    tail = {
        "scadenze_pagamenti": "Rischio prioritario: ritardi di pagamento e disallineamento tra pianificazione ed esecuzione.",
        "ciclo_attivo": "Rischio prioritario: ritardi di emissione e slittamento degli incassi.",
        "ciclo_passivo": "Rischio prioritario: errori di imputazione e aumento dei tempi di riallineamento documentale.",
        "riconciliazione": "Rischio prioritario: partite aperte non giustificate e differenze contabili non presidiate.",
        "configurazione": "Rischio prioritario: propagazione di errori strutturali su registrazioni e report.",
        "generico": "Rischio prioritario: incremento errori ricorrenti e riduzione della tracciabilita' operativa.",
    }[t]
    return clean_text(
        f"{code} - {name} ({area}): processo con dipendenze operative e passaggi manuali che richiede presidi formali. {tail}"
    )


def business_observations(code: str, name: str) -> str:
    t = flow_type(name)
    tail = {
        "scadenze_pagamenti": "Azione consigliata: calendario condiviso con alert automatici e stato avanzamento pagamenti.",
        "ciclo_attivo": "Azione consigliata: registro unico SAL/fatture con segnalazione blocchi e scadenze.",
        "ciclo_passivo": "Azione consigliata: controllo standard DDT-fattura-cantiere con gestione eccezioni tracciata.",
        "riconciliazione": "Azione consigliata: riconciliazione periodica guidata con evidenza partite anomale.",
        "configurazione": "Azione consigliata: validazioni preventive e doppia verifica prima del rilascio.",
        "generico": "Azione consigliata: review settimanale condivisa su criticita' aperte e decisioni.",
    }[t]
    return clean_text(
        f"{code} - {name}: formalizzare checklist operativa, responsabilita' per step, tempi target e verifica finale. {tail}"
    )


def main() -> None:
    con = sqlite3.connect(DB_PATH)
    con.row_factory = sqlite3.Row
    cur = con.cursor()

    rows = cur.execute(
        """
        select id, code, name, criticalities, consultant_observations
        from processes
        where project_id = ?
        order by process_number
        """,
        (PROJECT_ID,),
    ).fetchall()

    crit_count = 0
    obs_count = 0

    for row in rows:
        code = (row["code"] or "").strip()
        name = (row["name"] or "Attivita'").strip()
        crit = (row["criticalities"] or "").strip()
        obs = (row["consultant_observations"] or "").strip()

        # Rifinisci solo i testi generati automaticamente in precedenza.
        if crit.startswith("Nel flusso ") or crit.startswith("Per "):
            cur.execute(
                "update processes set criticalities = ? where id = ?",
                (business_criticalities(code, name), row["id"]),
            )
            crit_count += 1

        if obs.startswith("Per "):
            cur.execute(
                "update processes set consultant_observations = ? where id = ?",
                (business_observations(code, name), row["id"]),
            )
            obs_count += 1

    con.commit()
    print(f"criticalities editorialmente rifinite: {crit_count}")
    print(f"consultant_observations editorialmente rifinite: {obs_count}")
    con.close()


if __name__ == "__main__":
    main()
