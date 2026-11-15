import re
import zipfile
from pathlib import Path


DOCX_PATH = Path(r"c:\Users\User\Downloads\Schede_CGE_CCA_Unified.docx")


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


def main() -> None:
    text = read_docx_text(DOCX_PATH)

    rows = re.findall(
        r"\b(CGE\.(?:P|PR)\d{2}|CCA\.PR\d{2})\s+(PROCESSO|PROCEDURA)\s+(.+?)\s+(R\.\s*Lupoli|F\.\s*Castaldo)\s+(Parziale|NO)\b",
        text,
        flags=re.IGNORECASE,
    )

    print(f"Rows parsed from index: {len(rows)}")
    for code, kind, name, owner, written in rows:
        print(f"{code} | {kind} | {name} | {owner} | {written}")


if __name__ == "__main__":
    main()
