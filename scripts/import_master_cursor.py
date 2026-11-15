#!/usr/bin/env python3
"""Import MASTER_CURSOR_IMPORT.md records into PAN4A SQLite database."""

from __future__ import annotations

import json
import re
import sqlite3
from datetime import datetime, timezone
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DB_PATH = ROOT / "database" / "database.sqlite"
JSON_PATH = ROOT / "database" / "data" / "master_cursor_import_records.json"

PROJECT_ID = 1
CLIENT_ID = 1
ORG_CHART_ID = 4

OPERATORS_TO_ENSURE = [
    {
        "full_name": "Marco Aprea",
        "role": "Tecnico Architetto Senior / Quality Gate Offerte Tecniche",
        "department": "Tecnico / Gestione Commesse e Gare",
    },
    {
        "full_name": "Federica Trianni",
        "role": "RSPP / Consulente Sicurezza Esterno",
        "department": "Sicurezza e Compliance",
    },
    {
        "full_name": "Piero Dell'Erba",
        "role": "Responsabile Commesse Restauri e Scavi / Legale Rappresentante FBI",
        "department": "Operativo / Restauri e Scavi Archeologici",
    },
    {
        "full_name": "Alessandra De Bartolomeo",
        "role": "Amministratore DBR / Resp. Progettazione Privata",
        "department": "PRG — Progettazione e Pratiche Edilizie",
    },
]

OPERATOR_ALIASES = {
    "gaia battino": 10,
    "dott.ssa gaia battino": 4,
    "nicola bellavista": 11,
    "ing. nicola bellavista": 5,
    "marco aprea": "Marco Aprea",
    "federica trianni": "Federica Trianni",
    "domenico strada": 7,
    "piero dell'erba": "Piero Dell'Erba",
    "alberto picciarelli": 12,
    "ing. alberto picciarelli": 6,
    "francesco d'arcangelo": 16,
    "alessandra de bartolomeo": "Alessandra De Bartolomeo",
    "arch. alessandra de bartolomeo": "Alessandra De Bartolomeo",
}


def now_iso() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


def normalize_key(value: str) -> str:
    return re.sub(r"\s+", " ", (value or "").strip().lower())


def connect() -> sqlite3.Connection:
    con = sqlite3.connect(DB_PATH)
    con.row_factory = sqlite3.Row
    return con


def ensure_operators(con: sqlite3.Connection) -> dict[str, int]:
    cur = con.cursor()
    mapping: dict[str, int] = {}

    for row in cur.execute(
        "SELECT id, full_name FROM client_operators WHERE client_id = ?", (CLIENT_ID,)
    ):
        mapping[normalize_key(row["full_name"])] = row["id"]

    for op in OPERATORS_TO_ENSURE:
        key = normalize_key(op["full_name"])
        if key in mapping:
            continue
        cur.execute(
            """
            INSERT INTO client_operators
            (client_id, source_org_chart_id, full_name, role, department, is_active, notes, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)
            """,
            (
                CLIENT_ID,
                ORG_CHART_ID,
                op["full_name"],
                op["role"],
                op["department"],
                "Import MASTER_CURSOR_IMPORT Aprile 2026",
                now_iso(),
                now_iso(),
            ),
        )
        mapping[key] = cur.lastrowid

    con.commit()
    return mapping


def resolve_operator_id(operator_name: str, op_map: dict[str, int]) -> int:
    name = (operator_name or "").strip()
    key = normalize_key(name.split("/")[0].strip())
    if key in OPERATOR_ALIASES:
        target = OPERATOR_ALIASES[key]
        if isinstance(target, int):
            return target
        return op_map[normalize_key(target)]

    for part in re.split(r"/|,| e ", name):
        part_key = normalize_key(part.strip())
        if part_key in OPERATOR_ALIASES:
            target = OPERATOR_ALIASES[part_key]
            if isinstance(target, int):
                return target
            return op_map[normalize_key(target)]
        if part_key in op_map:
            return op_map[part_key]

    if "gaia" in normalize_key(name):
        return op_map.get(normalize_key("Gaia Battino"), 10)
    if "nicola" in normalize_key(name):
        return op_map.get(normalize_key("Nicola Bellavista"), 11)
    if "marco" in normalize_key(name):
        return op_map.get(normalize_key("Marco Aprea"))
    if "federica" in normalize_key(name):
        return op_map.get(normalize_key("Federica Trianni"))
    if "piero" in normalize_key(name):
        return op_map.get(normalize_key("Piero Dell'Erba"))
    if "alberto" in normalize_key(name):
        return op_map.get(normalize_key("Alberto Picciarelli"), 12)
    if "domenico" in normalize_key(name):
        return 7
    if "alessandra" in normalize_key(name):
        return op_map.get(normalize_key("Alessandra De Bartolomeo"))

    raise ValueError(f"Operatore non mappato: {operator_name}")


def load_records() -> list[dict]:
    if not JSON_PATH.exists():
        raise FileNotFoundError(f"Manca file dati: {JSON_PATH}")
    payload = json.loads(JSON_PATH.read_text(encoding="utf-8"))
    return payload["records"]


def existing_codes(con: sqlite3.Connection) -> set[str]:
    cur = con.cursor()
    return {
        row["code"]
        for row in cur.execute(
            "SELECT code FROM processes WHERE project_id = ? AND code IS NOT NULL",
            (PROJECT_ID,),
        )
    }


def fetch_process_id_by_code(con: sqlite3.Connection, code: str) -> int | None:
    row = con.execute(
        "SELECT id FROM processes WHERE project_id = ? AND code = ?",
        (PROJECT_ID, code),
    ).fetchone()
    return row["id"] if row else None


def next_process_number(con: sqlite3.Connection) -> int:
    row = con.execute(
        "SELECT COALESCE(MAX(process_number), 0) + 1 AS n FROM processes WHERE project_id = ?",
        (PROJECT_ID,),
    ).fetchone()
    return int(row["n"])


def insert_record(con: sqlite3.Connection, rec: dict, op_map: dict[str, int]) -> None:
    cur = con.cursor()
    code = rec["code"]
    kind = rec["kind"]
    parent_code = rec.get("parent_code")
    parent_process_id = None
    if kind == "procedure" and parent_code:
        parent_process_id = fetch_process_id_by_code(con, parent_code)
        if not parent_process_id:
            raise ValueError(f"Parent {parent_code} mancante per {code}")

    operator_id = resolve_operator_id(rec.get("operator_name", ""), op_map)
    op_row = con.execute(
        "SELECT full_name, role, department FROM client_operators WHERE id = ?",
        (operator_id,),
    ).fetchone()

    process_number = next_process_number(con)
    ts = now_iso()

    cur.execute(
        """
        INSERT INTO processes (
            project_id, process_number, org_chart_id, client_operator_id, kind, code,
            parent_process_id, area, name, operator_name, functional_area, geographic_area,
            target_customers, requests_summary, recurring_tasks, trigger_event,
            participants_by_step, documents_modules, improvement_opportunities, description,
            owner_role, has_written_procedure, input_description, output_description,
            tools_used, criticalities, site_id, is_centralized, consultant_observations,
            created_at, updated_at
        ) VALUES (
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, ?, ?,
            ?, ?, NULL, ?, ?,
            ?, ?
        )
        """,
        (
            PROJECT_ID,
            process_number,
            ORG_CHART_ID,
            operator_id,
            kind,
            code,
            parent_process_id,
            rec["area"],
            rec["name"],
            rec.get("operator_name") or op_row["full_name"],
            rec.get("functional_area") or op_row["department"] or "Non specificato",
            rec.get("geographic_area") or "Puglia — sede e cantieri attivi",
            rec.get("target_customers") or "Non specificato",
            rec.get("requests_summary") or "Non specificato",
            rec.get("recurring_tasks") or "Non specificato",
            rec.get("trigger_event") or "Non specificato",
            rec.get("participants_by_step") or "Non specificato",
            rec.get("documents_modules") or "Non specificato",
            rec.get("improvement_opportunities") or "Non specificato",
            rec.get("description") or rec["name"],
            rec.get("owner_role") or op_row["role"] or "Non specificato",
            rec.get("has_written_procedure") or "no",
            rec.get("input_description") or "Non specificato",
            rec.get("output_description") or "Non specificato",
            rec.get("tools_used") or "Non specificato",
            rec.get("criticalities") or "Non specificato",
            1 if rec.get("is_centralized") else 0,
            rec.get("consultant_observations") or "Non specificato",
            ts,
            ts,
        ),
    )


def import_records(con: sqlite3.Connection, records: list[dict], op_map: dict[str, int]) -> tuple[int, int]:
    codes = existing_codes(con)
    inserted = 0
    skipped = 0

    processes = [r for r in records if r["kind"] == "process"]
    procedures = [r for r in records if r["kind"] == "procedure"]

    for rec in processes + procedures:
        if rec["code"] in codes:
            skipped += 1
            continue
        insert_record(con, rec, op_map)
        codes.add(rec["code"])
        inserted += 1

    con.commit()
    return inserted, skipped


def main() -> None:
    records = load_records()
    con = connect()
    try:
        op_map = ensure_operators(con)
        inserted, skipped = import_records(con, records, op_map)
        print(f"Operatori attivi: {len(op_map)}")
        print(f"Record importati: {inserted}")
        print(f"Record saltati (gia presenti): {skipped}")
        print(f"Totale record nel batch: {len(records)}")
    finally:
        con.close()


if __name__ == "__main__":
    main()
