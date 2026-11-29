import sqlite3

db_path = r"C:\FIANCA\GROWTH\pan4a\database\database.sqlite"
con = sqlite3.connect(db_path)
cur = con.cursor()

print("Projects")
for row in cur.execute(
    "select p.id, p.name, c.company_name from projects p left join clients c on c.id = p.client_id order by p.id"
):
    print(row)

print("\nProcesses by operator")
for row in cur.execute(
    "select coalesce(operator_name, '') as op, count(*) from processes group by op order by count(*) desc"
):
    print(row)

print("\nSample process rows")
for row in cur.execute(
    "select id, project_id, process_number, name, operator_name, area, has_written_procedure from processes order by id limit 20"
):
    print(row)
