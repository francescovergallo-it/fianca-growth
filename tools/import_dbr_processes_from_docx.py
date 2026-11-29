import re
import sqlite3
import zipfile
from datetime import datetime
from pathlib import Path


DOCX_PATH = Path(r"c:\Users\User\Downloads\Schede_CGE_CCA_Unified.docx")
DB_PATH = Path(r"C:\FIANCA\GROWTH\pan4a\database\database.sqlite")
PROJECT_ID = 1


def read_docx_text(path: Path) -> str:
    with zipfile.ZipFile(path) as archive:
        xml = archive.read("word/document.xml").decode("utf-8", "ignore")

    xml = re.sub(r"</w:p>", "\n", xml)
    xml = re.sub(r"<[^>]+>", " ", xml)
    xml = (
        xml.replace("&amp;", "&")
        .replace("&quot;", '"')
        .replace("&apos;", "'")
        .replace(" ", " ")
    )
    xml = re.sub(r"[ \t]+", " ", xml)
    xml = re.sub(r"\n+", "\n", xml)
    return xml.strip()


def parse_index_rows(text: str):
    pattern = re.compile(
        r"\b(CGE\.(?:P|PR)\d{2}|CCA\.PR\d{2})\s+(PROCESSO|PROCEDURA)\s+(.+?)\s+(R\.\s*Lupoli|F\.\s*Castaldo)\s+(Parziale|NO)\b",
        flags=re.IGNORECASE,
    )
    rows = []
    for code, kind, name, owner_short, written in pattern.findall(text):
        owner = "Raffaella Lupoli" if "Lupoli" in owner_short else "Francesca Castaldo"
        rows.append(
            {
                "code": code.strip(),
                "kind": "process" if kind.upper() == "PROCESSO" else "procedure",
                "name": name.strip(),
                "operator_name": owner,
                "has_written_procedure": "partial" if written.lower().startswith("parz") else "no",
            }
        )
    return rows


def split_sections(text: str):
    header_pattern = re.compile(r"(?:^|\n)(PROCESSO|PROCEDURA)\s+(CGE\.(?:P|PR)\d{2}|CCA\.PR\d{2})\b", flags=re.IGNORECASE)
    matches = list(header_pattern.finditer(text))
    sections = {}
    for idx, match in enumerate(matches):
        start = match.start()
        end = matches[idx + 1].start() if idx + 1 < len(matches) else len(text)
        chunk = text[start:end].strip()
        if "Descrizione / Obiettivo" not in chunk:
            continue
        code = match.group(2).strip()
        sections[code] = chunk
    return sections


def extract_between(section: str, label_pattern: str, next_patterns: list[str]) -> str | None:
    next_group = "|".join(next_patterns)
    regex = re.compile(label_pattern + r"\s*(.*?)\s*(?=" + next_group + r"|$)", flags=re.IGNORECASE | re.DOTALL)
    match = regex.search(section)
    if not match:
        return None
    value = re.sub(r"\s+", " ", match.group(1)).strip(" -\n")
    return value or None


def parse_detail_fields(section: str):
    end_markers = [
        r"Nome processo\b",
        r"Nome procedura\b",
        r"Processo padre\b",
        r"Operatore\b",
        r"Figura di riferimento\b",
        r"Reparto di riferimento\b",
        r"Area geografica\b",
        r"Target clienti / destinatari\b",
        r"Richieste tipiche\b",
        r"Compiti pi(?:u|ù)\s+ricorrenti\b",
        r"Cosa attiva il processo\?",
        r"Chi [eè] coinvolto in ciascuno step\?",
        r"DIPENDENZE\b",
        r"Procedura scritta\?",
        r"Sede\b",
        r"Processo centralizzato\?",
        r"Descrizione / Obiettivo\b",
        r"Input del processo\b",
        r"Output del processo\b",
        r"Strumenti / Sistemi utilizzati\b",
        r"Documenti / Moduli compilati\b",
        r"Criticit(?:a|à) e rischi rilevati\b",
        r"Osservazioni consulente / prossimi passi\b",
        r"Cosa pu(?:o|ò)\s+essere migliorato\?",
    ]

    return {
        "name": extract_between(section, r"(?:Nome processo|Nome procedura)\b", end_markers),
        "owner_role": extract_between(section, r"Figura di riferimento\b", end_markers),
        "functional_area": extract_between(section, r"Reparto di riferimento\b", end_markers),
        "geographic_area": extract_between(section, r"Area geografica\b", end_markers),
        "target_customers": extract_between(section, r"Target clienti / destinatari\b", end_markers),
        "requests_summary": extract_between(section, r"Richieste tipiche\b", end_markers),
        "recurring_tasks": extract_between(section, r"Compiti pi(?:u|ù)\s+ricorrenti\b", end_markers),
        "trigger_event": extract_between(section, r"Cosa attiva il processo\?", end_markers),
        "participants_by_step": extract_between(section, r"Chi [eè] coinvolto in ciascuno step\?", end_markers),
        "description": extract_between(section, r"Descrizione / Obiettivo\b", end_markers),
        "input_description": extract_between(section, r"Input del processo\b", end_markers),
        "output_description": extract_between(section, r"Output del processo\b", end_markers),
        "tools_used": extract_between(section, r"Strumenti / Sistemi utilizzati\b", end_markers),
        "documents_modules": extract_between(section, r"Documenti / Moduli compilati\b", end_markers),
        "criticalities": extract_between(section, r"Criticit(?:a|à) e rischi rilevati\b", end_markers),
        "consultant_observations": extract_between(section, r"Osservazioni consulente / prossimi passi\b", end_markers),
        "improvement_opportunities": extract_between(section, r"Cosa pu(?:o|ò)\s+essere migliorato\?", end_markers),
    }


def parent_code_for(code: str) -> str | None:
    if code.startswith("CGE.PR"):
        n = int(code[-2:])
        if 1 <= n <= 4:
            return "CGE.P01"
        if 5 <= n <= 7:
            return "CGE.P02"
        if 8 <= n <= 11:
            return "CGE.P03"
        if 12 <= n <= 14:
            return "CGE.P04"
        if 15 <= n <= 17:
            return "CGE.P05"
    return None


def main() -> None:
    text = read_docx_text(DOCX_PATH)
    index_rows = parse_index_rows(text)
    detail_sections = split_sections(text)

    if len(index_rows) < 20:
        raise RuntimeError("Parsing indice incompleto: meno di 20 righe trovate.")

    con = sqlite3.connect(DB_PATH)
    cur = con.cursor()

    operator_ids = {
        name: op_id
        for op_id, name in cur.execute(
            "select id, full_name from client_operators where client_id = (select client_id from projects where id = ?) order by id",
            (PROJECT_ID,),
        ).fetchall()
    }

    now = datetime.now().strftime("%Y-%m-%d %H:%M:%S")
    cur.execute(
        "delete from processes where project_id = ? and operator_name in (?, ?)",
        (PROJECT_ID, "Raffaella Lupoli", "Francesca Castaldo"),
    )

    inserted = []
    for idx, row in enumerate(index_rows, start=1):
        section = detail_sections.get(row["code"], "")
        details = parse_detail_fields(section) if section else {}
        name = details.get("name") or row["name"]
        operator_name = row["operator_name"]
        operator_id = operator_ids.get(operator_name)
        parent_code = parent_code_for(row["code"]) if row["kind"] == "procedure" else None

        cur.execute(
            """
            insert into processes (
                project_id, process_number, org_chart_id, client_operator_id, kind, code, parent_process_id,
                area, name, operator_name, functional_area, geographic_area, target_customers, requests_summary,
                recurring_tasks, trigger_event, participants_by_step, documents_modules, improvement_opportunities,
                description, owner_role, has_written_procedure, input_description, output_description, tools_used,
                criticalities, site_id, is_centralized, consultant_observations, created_at, updated_at
            ) values (?, ?, (select id from project_org_charts where project_id = ? order by id desc limit 1), ?, ?, ?, null,
                      ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, null, 1, ?, ?, ?)
            """,
            (
                PROJECT_ID,
                idx,
                PROJECT_ID,
                operator_id,
                row["kind"],
                row["code"],
                "amministrazione",
                name,
                operator_name,
                details.get("functional_area"),
                details.get("geographic_area"),
                details.get("target_customers"),
                details.get("requests_summary"),
                details.get("recurring_tasks"),
                details.get("trigger_event"),
                details.get("participants_by_step"),
                details.get("documents_modules"),
                details.get("improvement_opportunities"),
                details.get("description"),
                details.get("owner_role"),
                row["has_written_procedure"],
                details.get("input_description"),
                details.get("output_description"),
                details.get("tools_used"),
                details.get("criticalities"),
                details.get("consultant_observations"),
                now,
                now,
            ),
        )
        inserted.append((cur.lastrowid, row["code"], row["kind"], parent_code))

    id_by_code = {code: row_id for row_id, code, _, _ in inserted}
    for row_id, _, kind, parent_code in inserted:
        if kind != "procedure" or not parent_code:
            continue
        parent_id = id_by_code.get(parent_code)
        if parent_id:
            cur.execute("update processes set parent_process_id = ? where id = ?", (parent_id, row_id))

    con.commit()
    print(f"Import completato. Schede inserite: {len(inserted)}")
    counts = cur.execute(
        "select kind, count(*) from processes where project_id = ? group by kind order by kind",
        (PROJECT_ID,),
    ).fetchall()
    print("Conteggi per tipo:", counts)
    con.close()


if __name__ == "__main__":
    main()
