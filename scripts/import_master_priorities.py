#!/usr/bin/env python3
"""Importa le priorità MASTER nella board azioni (action_plans)."""

from __future__ import annotations

import json
import sqlite3
from datetime import date, timedelta
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
DB_PATH = ROOT / "database" / "database.sqlite"
JSON_PATH = ROOT / "database" / "data" / "master_intervention_priorities.json"

HORIZON_LABEL = {
    "immediate": "Immediato (15 giorni)",
    "short": "Breve termine (30 giorni)",
    "medium": "Medio termine (90 giorni)",
    "structural": "Strutturale (6 mesi)",
}

HORIZON_DAYS = {
    "immediate": 15,
    "short": 30,
    "medium": 90,
    "structural": 180,
}

PRIORITY_MAP = {
    "immediate": "critical",
    "short": "high",
    "medium": "medium",
    "structural": "low",
}


def now_iso() -> str:
    from datetime import datetime, timezone

    return datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


def due_date_for(horizon: str) -> str:
    return (date.today() + timedelta(days=HORIZON_DAYS[horizon])).isoformat()


def main() -> None:
    payload = json.loads(JSON_PATH.read_text(encoding="utf-8"))
    batch = payload["batch"]
    project_id = int(payload["project_id"])
    items = payload["priorities"]

    con = sqlite3.connect(DB_PATH)
    cur = con.cursor()

    existing = {
        row[0]
        for row in cur.execute(
            """
            SELECT title FROM action_plans
            WHERE project_id = ? AND description LIKE ?
            """,
            (project_id, f"%[{batch}]%"),
        )
    }

    inserted = 0
    skipped = 0

    for item in items:
        code = item["code"]
        title = f"[{code}] {item['intervention']}"
        if title in existing:
            skipped += 1
            continue

        horizon = item["horizon"]
        description = (
            f"[{batch}] Priorità aggregata n.{item['n']} — {HORIZON_LABEL[horizon]}\n"
            f"Codice processo/procedura: {code}\n"
            f"Impatto: {item['impact']}\n"
            f"Intervento: {item['intervention']}"
        )

        cur.execute(
            """
            INSERT INTO action_plans (
                project_id, title, description, responsible, role,
                priority, status, progress_percentage,
                due_date, expected_output, contractual_scope, contractual_quote_item,
                is_generated_from_contract, created_at, updated_at
            ) VALUES (?, ?, ?, ?, ?, ?, 'planned', 0, ?, ?, ?, ?, 0, ?, ?)
            """,
            (
                project_id,
                title,
                description,
                "P.A.N. / Da assegnare",
                "Miglioramento processi",
                PRIORITY_MAP[horizon],
                due_date_for(horizon),
                item["impact"],
                code,
                HORIZON_LABEL[horizon],
                now_iso(),
                now_iso(),
            ),
        )
        existing.add(title)
        inserted += 1

    con.commit()
    con.close()

    print(f"Batch: {batch}")
    print(f"Priorità nel file: {len(items)}")
    print(f"Importate: {inserted}")
    print(f"Saltate (già presenti): {skipped}")


if __name__ == "__main__":
    main()
