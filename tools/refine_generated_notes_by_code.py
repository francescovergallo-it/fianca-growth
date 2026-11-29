import sqlite3

DB_PATH = r"C:\FIANCA\GROWTH\pan4a\database\database.sqlite"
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


def build_criticalities(code: str, name: str) -> str:
    area = "contabilita' generale" if code.startswith("CGE") else "contabilita' cantieri"
    t = flow_type(name)
    common = (
        f"Nel flusso {code} ({name}) dell'area {area}, i rischi principali riguardano "
        "passaggi manuali, dipendenze tra figure e assenza di checkpoint formali."
    )
    specific = {
        "scadenze_pagamenti": "Questo puo' generare ritardi nei pagamenti, priorita' non allineate e disallineamenti tra pianificato ed eseguito.",
        "ciclo_attivo": "Questo puo' causare ritardi di emissione, blocchi di incasso e perdita di visibilita' sullo stato SAL/fatturazione.",
        "ciclo_passivo": "Questo puo' causare errori di imputazione, contestazioni fornitore e tempi lunghi di riallineamento documentale.",
        "riconciliazione": "Questo puo' lasciare partite aperte non giustificate e differenze contabili non rilevate tempestivamente.",
        "configurazione": "Questo puo' propagare errori strutturali nei dati master con impatto su reportistica e registrazioni successive.",
        "generico": "Questo puo' aumentare errori ricorrenti, tempi di lavorazione e perdita di tracciabilita' operativa.",
    }[t]
    return f"{common} {specific}"


def build_observations(code: str, name: str) -> str:
    t = flow_type(name)
    base = (
        f"Per {code} ({name}) si raccomanda di formalizzare checklist operative, "
        "responsabilita' per step e tempi target con verifica finale."
    )
    specific = {
        "scadenze_pagamenti": "Introdurre inoltre un calendario condiviso con alert automatici e stato avanzamento pagamenti.",
        "ciclo_attivo": "Introdurre inoltre un registro unico SAL/fatture con notifiche su blocchi e scadenze di emissione.",
        "ciclo_passivo": "Introdurre inoltre controlli standard su coerenza DDT-fattura-cantiere e tracciamento delle eccezioni.",
        "riconciliazione": "Introdurre inoltre riconciliazione periodica guidata con evidenza delle partite anomale da chiudere.",
        "configurazione": "Introdurre inoltre validazioni preventive e doppia verifica prima della pubblicazione in produzione.",
        "generico": "Introdurre inoltre una review settimanale tra amministrazione e operativita' sui punti critici aperti.",
    }[t]
    return f"{base} {specific}"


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

    updated_crit = 0
    updated_obs = 0

    for row in rows:
        code = row["code"] or ""
        name = row["name"] or "attivita'"

        crit = (row["criticalities"] or "").strip()
        obs = (row["consultant_observations"] or "").strip()

        if crit.startswith("Per ") or crit.startswith("Nel flusso "):
            cur.execute(
                "update processes set criticalities = ? where id = ?",
                (build_criticalities(code, name), row["id"]),
            )
            updated_crit += 1

        if obs.startswith("Per "):
            cur.execute(
                "update processes set consultant_observations = ? where id = ?",
                (build_observations(code, name), row["id"]),
            )
            updated_obs += 1

    con.commit()
    print(f"criticalities rifinite: {updated_crit}")
    print(f"consultant_observations rifinite: {updated_obs}")
    con.close()


if __name__ == "__main__":
    main()
