import sqlite3

DB_PATH = r"c:\PIATTAFORMA4A\pan4a\database\database.sqlite"
PROJECT_ID = 1
PLACEHOLDER = "Non specificato nel documento sorgente."


def build_criticalities(row: sqlite3.Row) -> str:
    code = row["code"] or "N/D"
    name = row["name"] or "attivita'"
    return (
        f"Per {code} - {name}, il rischio operativo principale e' la variabilita' "
        "dei passaggi manuali e delle dipendenze tra ruoli. In assenza di controlli "
        "strutturati su tempi, completezza e passaggi di consegna, possono verificarsi "
        "ritardi, riallineamenti contabili e perdita di tracciabilita'."
    )


def build_consultant_notes(row: sqlite3.Row) -> str:
    code = row["code"] or "N/D"
    name = row["name"] or "attivita'"
    return (
        f"Per {code} - {name}, si suggerisce di formalizzare una mini procedura operativa "
        "(checklist input/output, responsabile, tempi target e verifica finale) e introdurre "
        "un punto di controllo periodico condiviso tra amministrazione e operativita' per "
        "ridurre errori ricorrenti e migliorare la continuita' del flusso."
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

    updated_criticalities = 0
    updated_notes = 0

    for row in rows:
        if (row["criticalities"] or "").strip() == PLACEHOLDER:
            cur.execute(
                "update processes set criticalities = ? where id = ?",
                (build_criticalities(row), row["id"]),
            )
            updated_criticalities += 1

        if (row["consultant_observations"] or "").strip() == PLACEHOLDER:
            cur.execute(
                "update processes set consultant_observations = ? where id = ?",
                (build_consultant_notes(row), row["id"]),
            )
            updated_notes += 1

    con.commit()
    print(f"criticalities aggiornate: {updated_criticalities}")
    print(f"consultant_observations aggiornate: {updated_notes}")
    con.close()


if __name__ == "__main__":
    main()
