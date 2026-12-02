"""Labelling of the real replies, in the terminal.

Several annotators can label the same reply; the label used is the one of the most trusted annotator:
    humain (the student, with this tool) > claude (pre-labelling following docs/guide_annotation.md)
    > tableau_2026 (status the student gave the company in the 2026 tracking sheet, a weak label).
Agreement between annotators is measured with Cohen's kappa (`--stats`).

    python -m stagepilot_ml.label             # label what the student has not labelled yet
    python -m stagepilot_ml.label --review    # go through every reply again
    python -m stagepilot_ml.label --stats     # counts and agreement
    python -m stagepilot_ml.label prelabel --sheet ../stage-bts/prospects_chalon.xlsx
    python -m stagepilot_ml.label import-corrections   # corrections made in StagePilot (ml:export-replies)
"""

import argparse
import sys
from collections import Counter
from collections.abc import Callable, Iterable
from datetime import UTC, datetime
from pathlib import Path
from typing import Final

from stagepilot_ml.config import ANONYMIZED_DIR, LABELS, LABELS_DIR, RAW_DIR
from stagepilot_ml.io import Row, read_jsonl, write_jsonl

LABELS_FILE: Final = LABELS_DIR / "labels.jsonl"
ANNOTATORS: Final = ("humain", "claude", "tableau_2026")  # most trusted first

# Status of the 2026 tracking sheet -> label of the last reply of the thread.
SHEET_STATUS: Final = {
    "réponse -": "refus",
    "réponse +": "positive",
    "entretien": "entretien",
    "stage obtenu": "entretien",
}


def resolve(entries: Iterable[Row]) -> dict[str, Row]:
    """One label per reply: the latest entry of the most trusted annotator."""
    best: dict[str, Row] = {}
    for entry in entries:
        current = best.get(entry["id"])
        rank = ANNOTATORS.index(entry["annotator"])
        if current is None or rank <= ANNOTATORS.index(current["annotator"]):
            best[entry["id"]] = entry
    return best


def by_annotator(entries: Iterable[Row], annotator: str, independent_only: bool = False) -> dict[str, str]:
    """Labels of one annotator. independent_only leaves out suggestions accepted with Enter: they copy another
    annotator and would inflate the agreement."""
    return {
        e["id"]: e["label"]
        for e in entries
        if e["annotator"] == annotator and not (independent_only and e.get("accepted_suggestion"))
    }


def cohen_kappa(first: dict[str, str], second: dict[str, str]) -> tuple[float, int]:
    """Agreement beyond chance between two annotators, on the replies both labelled: (kappa, count).
    1 = always agree, 0 = no better than chance."""
    common = sorted(set(first) & set(second))
    if not common:
        return float("nan"), 0
    n = len(common)
    observed = sum(first[i] == second[i] for i in common) / n
    count_a = Counter(first[i] for i in common)
    count_b = Counter(second[i] for i in common)
    expected = sum(count_a[label] * count_b[label] for label in set(count_a) | set(count_b)) / (n * n)
    if expected == 1:
        return 1.0, n
    return (observed - expected) / (1 - expected), n


KEYS: Final = {str(i + 1): label for i, label in enumerate(LABELS)}


def parse_answer(answer: str, suggestion: str | None) -> str | None:
    """Key typed by the annotator -> label. Enter accepts the suggestion; anything else -> None (skip)."""
    answer = answer.strip().lower()
    if answer == "" and suggestion:
        return suggestion
    if answer in KEYS:
        return KEYS[answer]
    return answer if answer in LABELS else None


def entry(row_id: str, label: str, annotator: str, accepted_suggestion: bool = False) -> Row:
    row: Row = {
        "id": row_id,
        "label": label,
        "annotator": annotator,
        "at": datetime.now(UTC).isoformat(timespec="seconds"),
    }
    if accepted_suggestion:
        row["accepted_suggestion"] = True
    return row


def interactive(review: bool, ask: Callable[[str], str] = input, show: Callable[[str], None] = print) -> int:
    rows = [r for r in read_jsonl(ANONYMIZED_DIR / "replies.jsonl") if r["text"].strip()]
    entries = read_jsonl(LABELS_FILE)
    human = by_annotator(entries, "humain")
    resolved = resolve(entries)
    todo = [r for r in rows if review or r["id"] not in human]
    menu = "  ".join(f"[{k}] {v}" for k, v in KEYS.items()) + "  [Entrée] suggestion  [s] passer  [q] quitter"
    done = 0
    for number, row in enumerate(todo, start=1):
        suggestion = resolved.get(row["id"], {}).get("label")
        show(f"\n── {number}/{len(todo)} · {row['id']} ──────────────────────────────")
        show(f"Objet : {row['subject']}")
        show(row["text"][:2000])
        show(f"\nSuggestion : {suggestion or '—'}   {menu}")
        answer = ask("> ")
        if answer.strip().lower() == "q":
            break
        label = parse_answer(answer, suggestion)
        if label is None:
            continue
        entries.append(entry(row["id"], label, "humain", accepted_suggestion=answer.strip() == ""))
        write_jsonl(LABELS_FILE, entries)  # saved after each answer: nothing is lost if the tool is closed
        done += 1
    show(f"\n{done} étiquette(s) enregistrée(s) dans {LABELS_FILE.name}.")
    return 0


def prelabel_from_sheet(sheet: Path) -> int:
    """Weak labels: the sheet status of the company, given to the last reply of each thread."""
    from openpyxl import load_workbook

    ws = load_workbook(sheet, read_only=True).active
    if ws is None:
        return 0
    rows_iter = ws.iter_rows(values_only=True)
    header = [str(h or "") for h in next(rows_iter)]
    email_col, status_col = header.index("Email"), header.index("Statut")
    status_by_email = {
        str(r[email_col]).strip().lower(): str(r[status_col] or "").strip().lower() for r in rows_iter if r[email_col]
    }

    raw = [r for path in sorted(RAW_DIR.glob("gmail_*.jsonl")) for r in read_jsonl(path)]
    last_of_thread: dict[str, Row] = {}
    for row in sorted(raw, key=lambda r: (r["date"], r["id"])):
        if row["body"].strip():
            last_of_thread[row["thread"]] = row
    entries = [e for e in read_jsonl(LABELS_FILE) if e["annotator"] != "tableau_2026"]
    added = 0
    for row in last_of_thread.values():
        label = SHEET_STATUS.get(status_by_email.get(row.get("company_email", ""), ""))
        if label:
            entries.append(entry(row["id"], label, "tableau_2026"))
            added += 1
    write_jsonl(LABELS_FILE, entries)
    print(f"{added} étiquettes faibles tirées du tableau ({len(last_of_thread)} fils avec une réponse).")
    return 0


def import_corrections(export: Path) -> int:
    """The categories the students corrected in StagePilot become labels of the "humain" annotator (the most
    trusted). The export comes from `php artisan ml:export-replies` (raw/replies.jsonl, never versioned)."""
    entries = read_jsonl(LABELS_FILE)
    known = {(e["id"], e["label"]) for e in entries if e["annotator"] == "humain"}
    added = 0
    for row in read_jsonl(export):
        label = row.get("corrected_label")
        if label in LABELS and (str(row["id"]), label) not in known:
            entries.append(entry(str(row["id"]), str(label), "humain"))
            added += 1
    write_jsonl(LABELS_FILE, entries)
    print(f"{added} correction(s) importée(s) depuis {export.name}")
    return 0


def stats() -> int:
    entries = read_jsonl(LABELS_FILE)
    for annotator in ANNOTATORS:
        labels = by_annotator(entries, annotator)
        print(f"{annotator:13} {len(labels):4d}  {dict(Counter(labels.values()))}")
    final = resolve(entries)
    print(f"{'retenu':13} {len(final):4d}  {dict(Counter(e['label'] for e in final.values()))}")
    for i, a in enumerate(ANNOTATORS):
        for b in ANNOTATORS[i + 1 :]:
            kappa, n = cohen_kappa(by_annotator(entries, a, True), by_annotator(entries, b, True))
            if n:
                print(f"accord {a} / {b} : kappa = {kappa:.2f} sur {n} réponses")
    return 0


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Étiquetage des vraies réponses.")
    parser.add_argument(
        "command",
        nargs="?",
        choices=["prelabel", "import-corrections"],
        help="prelabel : étiquettes faibles du tableau ; import-corrections : corrections faites dans StagePilot",
    )
    parser.add_argument("--export", type=Path, default=RAW_DIR / "replies.jsonl", help="export de ml:export-replies")
    parser.add_argument("--sheet", type=Path, help="tableau de suivi .xlsx (pour prelabel)")
    parser.add_argument("--review", action="store_true", help="revoir toutes les réponses")
    parser.add_argument("--stats", action="store_true", help="comptes et accord entre annotateurs")
    args = parser.parse_args(argv)
    if args.command == "import-corrections":
        return import_corrections(args.export)
    if args.command == "prelabel":
        if not args.sheet:
            parser.error("--sheet est obligatoire pour prelabel")
        return prelabel_from_sheet(args.sheet)
    if args.stats:
        return stats()
    return interactive(args.review)


if __name__ == "__main__":
    sys.exit(main())
