import re
import sqlite3
import unicodedata
import zipfile
import xml.etree.ElementTree as ET
from pathlib import Path

DOCX_PATH = Path(r"c:\Users\User\Downloads\Schede_CGE_CCA_Unified.docx")
DB_PATH = Path(r"C:\FIANCA\GROWTH\pan4a\database\database.sqlite")
PROJECT_ID = 1
NS = {"w": "http://schemas.openxmlformats.org/wordprocessingml/2006/main"}


def normalize(text: str) -> str:
    value = unicodedata.normalize("NFKD", text)
    value = "".join(ch for ch in value if not unicodedata.combining(ch))
    value = value.lower().strip()
    value = re.sub(r"[`´’'\"“”]", "", value)
    value = re.sub(r"[^a-z0-9/? ]+", " ", value)
    value = re.sub(r"\s+", " ", value)
    return value.strip()


def extract_paragraphs(path: Path) -> list[str]:
    with zipfile.ZipFile(path) as archive:
        xml = archive.read("word/document.xml")
    root = ET.fromstring(xml)
    paragraphs: list[str] = []
    for p in root.findall(".//w:p", NS):
        texts = [t.text or "" for t in p.findall(".//w:t", NS)]
        line = "".join(texts).strip()
        if line:
            paragraphs.append(re.sub(r"\s+", " ", line))
    return paragraphs


def collect_sections(paragraphs: list[str]) -> dict[str, list[str]]:
    code_only_re = re.compile(r"^((?:CGE\.(?:P|PR)\d{2})|(?:CCA\.PR\d{2}))$", re.IGNORECASE)
    inline_header_re = re.compile(r"^(?:PROCESSO|PROCEDURA)\s+((?:CGE\.(?:P|PR)\d{2})|(?:CCA\.PR\d{2}))\b", re.IGNORECASE)
    candidates: list[tuple[int, str]] = []
    for idx, line in enumerate(paragraphs):
        line_trim = line.strip()
        inline = inline_header_re.match(line_trim)
        if inline:
            candidates.append((idx, inline.group(1).upper()))
            continue

        code_only = code_only_re.match(line_trim)
        if code_only:
            candidates.append((idx, code_only.group(1).upper()))
            continue

        marker = normalize(line_trim)
        if marker in {"processo", "procedura"} and idx + 1 < len(paragraphs):
            next_line = paragraphs[idx + 1].strip()
            m_next = code_only_re.match(next_line)
            if m_next:
                candidates.append((idx + 1, m_next.group(1).upper()))

    normalized_labels = {normalize(k) for k in LABEL_TO_FIELD.keys()}
    best_by_code: dict[str, tuple[int, list[str]]] = {}

    for pos, (start_idx, code) in enumerate(candidates):
        end_idx = candidates[pos + 1][0] if pos + 1 < len(candidates) else len(paragraphs)
        chunk = paragraphs[start_idx + 1 : end_idx]
        score = sum(1 for line in chunk if normalize(line) in normalized_labels)
        if score == 0:
            continue
        prev = best_by_code.get(code)
        if prev is None or score > prev[0]:
            best_by_code[code] = (score, chunk)

    return {code: chunk for code, (_, chunk) in best_by_code.items()}


LABEL_TO_FIELD = {
    "area geografica": "geographic_area",
    "target clienti / destinatari": "target_customers",
    "richieste tipiche": "requests_summary",
    "compiti piu ricorrenti": "recurring_tasks",
    "cosa attiva il processo?": "trigger_event",
    "chi e coinvolto in ciascuno step?": "participants_by_step",
    "descrizione / obiettivo": "description",
    "input del processo": "input_description",
    "output del processo": "output_description",
    "strumenti / sistemi utilizzati": "tools_used",
    "documenti / moduli compilati": "documents_modules",
    "criticita e rischi rilevati": "criticalities",
    "osservazioni consulente / prossimi passi": "consultant_observations",
    "cosa puo essere migliorato?": "improvement_opportunities",
}


def parse_section(lines: list[str]) -> dict[str, str]:
    normalized_labels = {normalize(k): v for k, v in LABEL_TO_FIELD.items()}
    result: dict[str, str] = {}

    i = 0
    while i < len(lines):
        line_norm = normalize(lines[i])
        field = normalized_labels.get(line_norm)
        if not field:
            i += 1
            continue

        values: list[str] = []
        j = i + 1
        while j < len(lines):
            next_norm = normalize(lines[j])
            if next_norm in normalized_labels:
                break
            if next_norm.startswith("processo ") or next_norm.startswith("procedura "):
                break
            values.append(lines[j].strip())
            j += 1

        value = " ".join(v for v in values if v).strip()
        if value:
            result[field] = re.sub(r"\s+", " ", value)
        i = j

    return result


def main() -> None:
    paragraphs = extract_paragraphs(DOCX_PATH)
    sections = collect_sections(paragraphs)

    con = sqlite3.connect(DB_PATH)
    cur = con.cursor()

    updated = 0
    missing_codes = []

    for code, lines in sections.items():
        parsed = parse_section(lines)
        if not parsed:
            continue

        exists = cur.execute(
            "select id from processes where project_id = ? and code = ? limit 1",
            (PROJECT_ID, code),
        ).fetchone()
        if not exists:
            missing_codes.append(code)
            continue

        assignments = ", ".join(f"{field} = ?" for field in parsed.keys())
        values = list(parsed.values()) + [PROJECT_ID, code]
        cur.execute(
            f"update processes set {assignments} where project_id = ? and code = ?",
            values,
        )
        updated += 1

    con.commit()
    print(f"Sezioni aggiornate: {updated}")
    if missing_codes:
        print("Codici non trovati nel DB:", ", ".join(sorted(set(missing_codes))))

    # quick completeness check
    fields = list(LABEL_TO_FIELD.values())
    print("\nMissing by field:")
    for field in fields:
        missing = cur.execute(
            f"select count(*) from processes where project_id=? and ({field} is null or trim({field})='')",
            (PROJECT_ID,),
        ).fetchone()[0]
        print(f"- {field}: {missing}")

    con.close()


if __name__ == "__main__":
    main()
