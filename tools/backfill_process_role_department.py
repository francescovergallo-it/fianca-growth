import sqlite3

DB_PATH = r"C:\FIANCA\GROWTH\pan4a\database\database.sqlite"
PROJECT_ID = 1


def is_blank(value) -> bool:
    return value is None or str(value).strip() == ""


def main() -> None:
    con = sqlite3.connect(DB_PATH)
    con.row_factory = sqlite3.Row
    cur = con.cursor()

    # Discover operator columns safely.
    cols = [row["name"] for row in cur.execute("pragma table_info(client_operators)").fetchall()]
    role_col = "role" if "role" in cols else None
    dept_col = "department" if "department" in cols else ("functional_area" if "functional_area" in cols else None)

    if role_col is None and dept_col is None:
        print("Nessuna colonna ruolo/reparto trovata in client_operators.")
        return

    role_updates = 0
    dept_updates = 0

    rows = cur.execute(
        """
        select p.id, p.client_operator_id, p.operator_name, p.owner_role, p.functional_area
        from processes p
        where p.project_id = ?
        order by p.process_number
        """,
        (PROJECT_ID,),
    ).fetchall()

    for row in rows:
        owner_role = row["owner_role"]
        functional_area = row["functional_area"]
        operator_id = row["client_operator_id"]

        source_role = None
        source_dept = None

        if operator_id is not None:
            select_bits = ["id"]
            if role_col:
                select_bits.append(role_col)
            if dept_col:
                select_bits.append(dept_col)
            op = cur.execute(
                f"select {', '.join(select_bits)} from client_operators where id = ? limit 1",
                (operator_id,),
            ).fetchone()
            if op is not None:
                if role_col:
                    source_role = op[role_col]
                if dept_col:
                    source_dept = op[dept_col]

        if is_blank(owner_role) and not is_blank(source_role):
            cur.execute("update processes set owner_role = ? where id = ?", (str(source_role).strip(), row["id"]))
            role_updates += 1

        if is_blank(functional_area) and not is_blank(source_dept):
            cur.execute("update processes set functional_area = ? where id = ?", (str(source_dept).strip(), row["id"]))
            dept_updates += 1

    con.commit()

    missing_role = cur.execute(
        "select count(*) as c from processes where project_id = ? and (owner_role is null or trim(owner_role) = '')",
        (PROJECT_ID,),
    ).fetchone()["c"]
    missing_dept = cur.execute(
        "select count(*) as c from processes where project_id = ? and (functional_area is null or trim(functional_area) = '')",
        (PROJECT_ID,),
    ).fetchone()["c"]

    print(f"owner_role aggiornati: {role_updates}")
    print(f"functional_area aggiornati: {dept_updates}")
    print(f"owner_role mancanti: {missing_role}")
    print(f"functional_area mancanti: {missing_dept}")

    con.close()


if __name__ == "__main__":
    main()
