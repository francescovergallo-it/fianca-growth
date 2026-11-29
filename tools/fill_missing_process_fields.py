import sqlite3

DB_PATH = r"C:\FIANCA\GROWTH\pan4a\database\database.sqlite"
PROJECT_ID = 1
PLACEHOLDER = "Non specificato nel documento sorgente."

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

for field in FIELDS:
    cur.execute(
        f"""
        update processes
        set {field} = ?
        where project_id = ?
          and ({field} is null or trim({field}) = '')
        """,
        (PLACEHOLDER, PROJECT_ID),
    )

con.commit()
print("Campi mancanti completati con placeholder standard.")
