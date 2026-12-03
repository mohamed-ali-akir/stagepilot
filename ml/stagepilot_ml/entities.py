"""Builds raw/known_entities.json: the names the anonymiser must remove for sure, taken from the student's own
files (tracking sheet of the 2026 search, email domains of the replies, the student's name).
This file contains personal data: it lives in raw/ and is never versioned.

    python -m stagepilot_ml.entities --sheet ../stage-bts/prospects_chalon.xlsx --student "Prénom Nom"
"""

import argparse
import re
import sys
from pathlib import Path

from stagepilot_ml.anonymize import ENTITIES_FILE, KnownEntities, save_entities
from stagepilot_ml.config import RAW_DIR
from stagepilot_ml.io import read_jsonl

# Rows of the sheet that were never contacted are not in any reply: leaving them out keeps the dictionary small
# and avoids removing common words that happen to be a company name.
NOT_CONTACTED = {"à contacter", ""}


def from_sheet(path: Path, entities: KnownEntities) -> int:
    from openpyxl import load_workbook

    sheet = load_workbook(path, read_only=True).active
    if sheet is None:
        return 0
    rows = sheet.iter_rows(values_only=True)
    header = [str(h or "") for h in next(rows)]
    column = {name: header.index(name) for name in ("Entreprise", "Email", "Contact (nom)", "Statut")}
    count = 0
    for row in rows:
        status = str(row[column["Statut"]] or "").strip().lower()
        if status in NOT_CONTACTED:
            continue
        count += 1
        company = str(row[column["Entreprise"]] or "").strip()
        if len(company) >= 3:
            entities.companies.add(company)
        contact = str(row[column["Contact (nom)"]] or "").strip()
        if len(contact) >= 3:
            entities.add_person(contact)
        email = str(row[column["Email"]] or "").strip()
        if "@" in email:
            entities.add_domain(email)
    return count


def from_replies(entities: KnownEntities) -> int:
    rows = [r for path in sorted(RAW_DIR.glob("*.jsonl")) for r in read_jsonl(path)]
    for row in rows:
        for key in ("from_domain", "company_email"):
            if row.get(key):
                entities.add_domain(str(row[key]))
    return len(rows)


def common_words() -> set[str]:
    """Ordinary words, which must not be removed even when a company is named like them ("Courant", "Action").
    Taken from the synthetic texts (no real name in them) and spaCy's French stop words."""
    from spacy.lang.fr.stop_words import STOP_WORDS

    from stagepilot_ml.anonymize import fold
    from stagepilot_ml.config import SYNTHETIC_DIR

    words = {fold(w) for w in STOP_WORDS}
    for row in read_jsonl(SYNTHETIC_DIR / "replies.jsonl"):
        words.update(fold(w) for w in re.findall(r"[^\W\d_]+", f"{row['subject']} {row['text']}"))
    return words


def drop_common_words(entities: KnownEntities, words: set[str]) -> int:
    from stagepilot_ml.anonymize import fold

    dropped = {t for t in entities.companies | entities.persons if " " not in t.strip() and fold(t.strip()) in words}
    entities.companies -= dropped
    entities.persons -= dropped
    return len(dropped)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Construit le dictionnaire d'entités à anonymiser.")
    parser.add_argument(
        "--sheet", type=Path, help="tableau de suivi .xlsx (colonnes Entreprise, Email, Contact (nom), Statut)"
    )
    parser.add_argument("--student", action="append", default=[], help="nom de l'étudiant (répétable)")
    args = parser.parse_args(argv)

    entities = KnownEntities()
    contacted = from_sheet(args.sheet, entities) if args.sheet else 0
    replies = from_replies(entities)
    dropped = drop_common_words(entities, common_words())
    for name in args.student:
        entities.add_student(name)
    save_entities(entities)
    print(f"{dropped} noms écartés car ce sont aussi des mots courants")
    print(
        f"Dictionnaire : {len(entities.companies)} entreprises/domaines, {len(entities.persons)} contacts, "
        f"{len(entities.student)} formes du nom de l'étudiant ({contacted} lignes du tableau, {replies} réponses) "
        f"-> {ENTITIES_FILE.relative_to(ENTITIES_FILE.parents[2])}"
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
