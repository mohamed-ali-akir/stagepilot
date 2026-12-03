"""Builds the synthetic dataset: data/synthetic/parts/<label>.txt (written by an assistant, block format)
-> data/synthetic/replies.jsonl, with checks (no real personal data, known placeholders only, no duplicates).

Why and how this data was written, and its limits: ml/docs/donnees.md.

    python -m stagepilot_ml.synthetic
"""

import re
import sys
from collections import Counter
from pathlib import Path
from typing import Final

from stagepilot_ml.anonymize import EMAIL_RE, PHONE_RE, PLACEHOLDERS, URL_RE
from stagepilot_ml.config import LABELS, SYNTHETIC_DIR
from stagepilot_ml.io import Row, count_unfinished, parse_blocks, write_jsonl

PLACEHOLDER_RE: Final = re.compile(r"<[A-Za-zÀ-ÿ_]+>")


def problems(row: Row) -> list[str]:
    """What makes a synthetic example unusable (empty, real-looking contact data, unknown placeholder)."""
    text = f"{row['subject']}\n{row['text']}"
    found: list[str] = []
    if not row["text"].strip():
        found.append("corps vide")
    for name, pattern in (("email", EMAIL_RE), ("url", URL_RE), ("téléphone", PHONE_RE)):
        if pattern.search(text):
            found.append(f"{name} en clair")
    unknown = set(PLACEHOLDER_RE.findall(text)) - set(PLACEHOLDERS)
    if unknown:
        found.append(f"balises inconnues {sorted(unknown)}")
    return found


def build(parts_dir: Path) -> tuple[list[Row], list[str]]:
    rows: list[Row] = []
    errors: list[str] = []
    seen: set[str] = set()
    for label in LABELS:
        path = parts_dir / f"{label}.txt"
        if not path.exists():
            errors.append(f"{path.name} manquant")
            continue
        text = path.read_text("utf-8")
        if unfinished := count_unfinished(text, "=== EXEMPLE ==="):
            errors.append(f"{path.name} : {unfinished} bloc(s) sans « === END === »")
        for number, block in enumerate(parse_blocks(text, "=== EXEMPLE ==="), start=1):
            row: Row = {
                "id": f"s_{label}_{number:03d}",
                "subject": block.get("subject", "").strip(),
                "text": block.get("body", "").strip(),
                "label": label,
                "source": "synthetic",
            }
            key = " ".join(row["text"].lower().split())
            if key in seen:
                errors.append(f"{row['id']}: doublon")
                continue
            seen.add(key)
            for problem in problems(row):
                errors.append(f"{row['id']}: {problem}")
            rows.append(row)
    return rows, errors


def main(directory: Path = SYNTHETIC_DIR) -> int:
    rows, errors = build(directory / "parts")
    for error in errors:
        print("ERREUR", error)
    if errors:
        return 1
    count = write_jsonl(directory / "replies.jsonl", rows)
    print(f"{count} exemples synthétiques : {dict(Counter(r['label'] for r in rows))}")
    return 0


if __name__ == "__main__":
    sys.exit(main())
