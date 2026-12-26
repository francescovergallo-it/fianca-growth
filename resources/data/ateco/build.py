"""Ricostruisce l'archivio ATECO dai file pubblicati da Istat.

Uso, quando Istat pubblica un aggiornamento (servono openpyxl e pdftotext):

    python build.py raccordo.xlsx In.ATECO.xlsx note-esplicative.pdf

Scrive accanto a sé codes.json, index.json e notes.json. Fonte: Istat.
"""

import json
import re
import subprocess
import sys
from pathlib import Path

import openpyxl

HERE = Path(__file__).parent
links_file, index_file, notes_file = sys.argv[1:4]


def rows(path, sheet):
    return list(openpyxl.load_workbook(path, read_only=True, data_only=True)[sheet].iter_rows(values_only=True))[1:]


def clean(text):
    return re.sub(r"\s+", " ", str(text or "").replace("_x000D_", " ")).strip()


def save(name, data):
    (HERE / name).write_text(json.dumps(data, ensure_ascii=False, separators=(",", ":")) + "\n", encoding="utf-8", newline="\n")


new, old, links = {}, {}, []
for r in rows(links_file, "ATECO 2025 vs ATECO 2022"):
    a, b = clean(r[1]), clean(r[5])
    if a:
        new[a] = clean(r[2])
    if b:
        old[b] = clean(r[6])
    if a and b and len(a) > 1 and len(b) > 1:
        links.append([a, b])
save("codes.json", {"2025": dict(sorted(new.items())), "2022": dict(sorted(old.items())), "links": links})

entries = sorted({(clean(r[7]), clean(r[5])) for r in rows(index_file, "In.ATECO") if r[7] and clean(r[5]) in new})
save("index.json", entries)

text = subprocess.run(["pdftotext", "-enc", "UTF-8", "-layout", notes_file, "-"], capture_output=True, check=True).stdout.decode("utf-8")
letters = lambda value: re.sub(r"[^a-z0-9]", "", value.lower())
notes, current = {}, None
for line in text.replace("\f", "\n").splitlines():
    line = line.strip()
    if not line or line.isdigit():
        continue
    head = re.match(r"^(\d\d(?:\.\d{1,2}){0,2})\s+(\S.*)$", line)
    if head and head[1] in new and letters(new[head[1]]).startswith(letters(head[2])[:25]):
        current, rest = head[1], letters(new[head[1]])[len(letters(head[2])):]
        notes[current] = []
        continue
    if current is None or re.match(r"^(SEZIONE\s+)?[A-V]\s+[A-ZÀ-Ý ,']{8,}$", line):
        current = None
        continue
    if rest and not notes[current] and rest.startswith(letters(line)):
        rest = rest[len(letters(line)):]  # il titolo continua a capo
        continue
    if notes[current] and not re.match(r"^([-•]|Son[oa] |È |Quest)", line):
        notes[current][-1] += " " + line
    else:
        notes[current].append(line)
save("notes.json", {code: "\n".join(lines) for code, lines in notes.items() if lines})
print(len(new), len(old), len(links), len(entries), sum(1 for v in notes.values() if v))
