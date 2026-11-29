import sqlite3

DB_PATH = r"C:\FIANCA\GROWTH\pan4a\database\database.sqlite"
PROJECT_ID = 1
FIELDS = [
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

con = sqlite3.connect(DB_PATH)
cur = con.cursor()
rows = cur.execute(
    "select code, name, " + ", ".join(FIELDS) + " from processes where project_id=? order by process_number",
    (PROJECT_ID,),
).fetchall()

for row in rows:
    code, name, *vals = row
    missing = [field for field, val in zip(FIELDS, vals) if val is None or str(val).strip() == ""]
    if missing:
        print(code, "|", name, "| missing:", ", ".join(missing))
