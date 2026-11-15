import re
import zipfile
import xml.etree.ElementTree as ET
from pathlib import Path

DOCX_PATH = Path(r"c:\Users\User\Downloads\Schede_CGE_CCA_Unified.docx")
NS = {"w": "http://schemas.openxmlformats.org/wordprocessingml/2006/main"}


def extract_paragraphs(path: Path):
    with zipfile.ZipFile(path) as archive:
        xml = archive.read("word/document.xml")
    root = ET.fromstring(xml)
    paragraphs = []
    for p in root.findall(".//w:p", NS):
        texts = [t.text or "" for t in p.findall(".//w:t", NS)]
        line = "".join(texts).strip()
        if line:
            paragraphs.append(re.sub(r"\s+", " ", line))
    return paragraphs


if __name__ == "__main__":
    paras = extract_paragraphs(DOCX_PATH)
    print("Paragraphs:", len(paras))
    for i, p in enumerate(paras[:400], start=1):
        if (
            "PROCESSO CGE" in p
            or "PROCEDURA CGE" in p
            or "PROCEDURA CCA" in p
            or p.startswith("Area geografica")
            or p.startswith("Target clienti")
            or p.startswith("Richieste tipiche")
            or p.startswith("Compiti più ricorrenti")
            or p.startswith("Compiti piu` ricorrenti")
            or p.startswith("Descrizione / Obiettivo")
            or p.startswith("Input del processo")
            or p.startswith("Output del processo")
            or p.startswith("Strumenti / Sistemi utilizzati")
            or p.startswith("Documenti / Moduli compilati")
            or p.startswith("Criticità e rischi rilevati")
            or p.startswith("Criticita` e rischi rilevati")
            or p.startswith("Osservazioni consulente / prossimi passi")
            or p.startswith("Cosa può essere migliorato?")
            or p.startswith("Cosa puo` essere migliorato nel processo?")
        ):
            print(f"{i:04d} | {p}")
