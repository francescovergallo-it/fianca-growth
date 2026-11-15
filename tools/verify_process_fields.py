import sqlite3

con = sqlite3.connect(r"c:\PIATTAFORMA4A\pan4a\database\database.sqlite")
cur = con.cursor()

fields = [
    "geographic_area",
    "target_customers",
    "requests_summary",
    "recurring_tasks",
    "trigger_event",
    "participants_by_step",
    "description",
    "input_description",
    "output_description",
    "tools_used",
    "documents_modules",
    "criticalities",
    "consultant_observations",
    "improvement_opportunities",
]

total = cur.execute("select count(*) from processes where project_id=1").fetchone()[0]
print("Total rows:", total)

for field in fields:
    missing = cur.execute(
        f"select count(*) from processes where project_id=1 and ({field} is null or trim({field})='')"
    ).fetchone()[0]
    print(f"{field}: missing {missing}")
