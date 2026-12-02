"""The datasets used by every model, and the fixed split of the real replies.

- real replies: anonymized text + resolved label (data/anonymized, data/labels; never versioned);
- synthetic replies: data/synthetic/replies.jsonl (versioned), used for training only;
- split: data/splits.json (versioned), one fold number per real reply, computed once.

    python -m stagepilot_ml.dataset splits    # (re)computes data/splits.json
    python -m stagepilot_ml.dataset bundle    # private file for Colab (CamemBERT notebook)
    python -m stagepilot_ml.dataset stats     # aggregated statistics -> reports/donnees_reelles.json
"""

import hashlib
import json
import re
import sys
from collections import Counter
from pathlib import Path
from typing import Final

from stagepilot_ml.config import ANONYMIZED_DIR, DATA_DIR, LABELS, LABELS_DIR, RAW_DIR, REPORTS_DIR, SEED, SYNTHETIC_DIR
from stagepilot_ml.io import Row, read_jsonl, write_jsonl
from stagepilot_ml.label import LABELS_FILE, resolve

SPLITS_FILE: Final = DATA_DIR / "splits.json"
BUNDLE_FILE: Final = LABELS_DIR / "colab_bundle.jsonl"
N_FOLDS: Final = 5


def text_of(row: Row) -> str:
    """What a model reads: the subject, then the text."""
    return f"{row.get('subject', '')}\n{row.get('text', '')}".strip()


def load_synthetic() -> list[Row]:
    return read_jsonl(SYNTHETIC_DIR / "replies.jsonl")


def load_real() -> list[Row]:
    """Real anonymized replies that have a text and a label, with the group used by the split (see groups())."""
    labels = resolve(read_jsonl(LABELS_FILE))
    rows = []
    for row in read_jsonl(ANONYMIZED_DIR / "replies.jsonl"):
        if row["text"].strip() and row["id"] in labels:
            rows.append({**row, "label": labels[row["id"]]["label"]})
    threads = {
        str(r["id"]): str(r.get("thread", r["id"])) for path in RAW_DIR.glob("*.jsonl") for r in read_jsonl(path)
    }
    for row, group in zip(rows, groups(rows, threads), strict=True):
        row["group"] = group
    return rows


def _normalized(text: str) -> str:
    """Body only, placeholders removed (before lower-casing, they are upper-case), punctuation and case ignored."""
    without_placeholders = re.sub(r"<[A-Z]+>", " ", text)
    return " ".join(re.sub(r"\W+", " ", without_placeholders).lower().split())


def _shingles(text: str, size: int = 3) -> set[str]:
    words = text.split()
    return {" ".join(words[i : i + size]) for i in range(max(1, len(words) - size + 1))}


NEAR_DUPLICATE: Final = 0.6  # Jaccard similarity of 3-word shingles above which two bodies are "the same template"


def groups(rows: list[Row], threads: dict[str, str]) -> list[str]:
    """Replies that must stay on the same side of the split: same email thread, or the same template (the same
    automatic message received from ten companies, with a different subject or link each time). Otherwise the model
    would be tested on a near-copy of what it learnt, and the score would be too good."""
    parent = {r["id"]: r["id"] for r in rows}

    def find(x: str) -> str:
        while parent[x] != x:
            parent[x] = parent[parent[x]]
            x = parent[x]
        return x

    def union(a: str, b: str) -> None:
        parent[find(a)] = find(b)

    by_thread: dict[str, str] = {}
    for row in rows:
        thread = str(threads.get(str(row["id"]), row["id"]))
        if thread in by_thread:
            union(row["id"], by_thread[thread])
        else:
            by_thread[thread] = row["id"]
    bodies = [_shingles(_normalized(str(r.get("text", "")))) for r in rows]
    for i in range(len(rows)):
        for j in range(i + 1, len(rows)):
            common = len(bodies[i] & bodies[j])
            if common and common / len(bodies[i] | bodies[j]) >= NEAR_DUPLICATE:
                union(rows[i]["id"], rows[j]["id"])
    return [hashlib.sha256(find(r["id"]).encode()).hexdigest()[:10] for r in rows]


def complete_splits(rows: list[Row], folds: dict[str, int], n_folds: int = N_FOLDS) -> dict[str, int]:
    """Folds for replies labelled after the split was frozen, without moving the others: a reply goes to the fold of
    its group when the group is already there, otherwise to a fold derived from the group (stable from run to run)."""
    fold_of_group = {str(r.get("group", r["id"])): folds[r["id"]] for r in rows if r["id"] in folds}
    completed = dict(folds)
    for row in rows:
        if row["id"] not in completed:
            group = str(row.get("group", row["id"]))
            stable = int(hashlib.sha256(group.encode()).hexdigest(), 16) % n_folds
            completed[row["id"]] = fold_of_group.setdefault(group, stable)
    return completed


def make_splits(rows: list[Row], n_folds: int = N_FOLDS, seed: int = SEED) -> dict[str, int]:
    """Stratified (each fold gets its share of each class, when there are enough examples) and grouped
    (see groups()) folds. Computed once and saved: every model is evaluated on exactly the same folds."""
    import warnings

    from sklearn.model_selection import StratifiedGroupKFold

    splitter = StratifiedGroupKFold(n_splits=n_folds, shuffle=True, random_state=seed)
    labels = [r["label"] for r in rows]
    folds: dict[str, int] = {}
    with warnings.catch_warnings():
        # "The least populated class has only 1 member": known and reported (docs/donnees.md)
        warnings.simplefilter("ignore", UserWarning)
        for fold, (_, test_index) in enumerate(splitter.split(rows, labels, [r["group"] for r in rows])):
            for i in test_index:
                folds[rows[i]["id"]] = fold
    return folds


def save_splits(folds: dict[str, int], path: Path = SPLITS_FILE) -> None:
    payload = {
        "seed": SEED,
        "n_folds": N_FOLDS,
        "method": "StratifiedGroupKFold (groupes : même fil ou même texte)",
        "folds": dict(sorted(folds.items())),
    }
    path.write_text(json.dumps(payload, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")


def load_splits(path: Path = SPLITS_FILE) -> dict[str, int]:
    folds: dict[str, int] = json.loads(path.read_text(encoding="utf-8"))["folds"]
    return folds


def fold_roles(fold: int, n_folds: int = N_FOLDS) -> tuple[int, int]:
    """(test fold, validation fold): the next fold is the validation fold (choice of hyper-parameters, early
    stopping). The other folds and the synthetic replies are for training."""
    return fold, (fold + 1) % n_folds


def statistics(rows: list[Row]) -> dict[str, object]:
    """Aggregated figures only (safe to version)."""
    lengths = sorted(len(text_of(r).split()) for r in rows)
    return {
        "reponses": len(rows),
        "par_classe": {label: sum(r["label"] == label for r in rows) for label in LABELS},
        "mots_par_reponse": {
            "min": lengths[0] if lengths else 0,
            "mediane": lengths[len(lengths) // 2] if lengths else 0,
            "max": lengths[-1] if lengths else 0,
        },
        "groupes": len({r["group"] for r in rows}),
        "par_mois": dict(sorted(Counter(r.get("date", "")[:7] for r in rows).items())),
    }


def main(argv: list[str] | None = None) -> int:
    command = (argv or sys.argv[1:] or ["stats"])[0]
    real = load_real()
    if not real:
        print("Aucune vraie réponse étiquetée (voir docs/donnees.md).")
        return 1
    if command == "splits":
        save_splits(make_splits(real))
        print(f"{len(real)} réponses réparties en {N_FOLDS} plis -> data/splits.json")
    elif command == "bundle":
        from stagepilot_ml.baseline import cross_validate

        folds = complete_splits(real, load_splits())
        # the baseline's out-of-fold predictions travel with the data: the comparison is made reply by reply
        baseline = cross_validate(real, load_synthetic(), folds, "synthetique+reel")
        predicted = dict(zip(baseline.ids, baseline.predicted, strict=True))
        rows = [
            {
                "id": r["id"],
                "text": text_of(r),
                "label": r["label"],
                "fold": folds[r["id"]],
                "baseline": predicted[r["id"]],
            }
            for r in real
        ]
        write_jsonl(BUNDLE_FILE, rows)
        print(f"{len(rows)} réponses -> {BUNDLE_FILE} (privé : à téléverser dans Colab, jamais dans Git)")
    elif command == "stats":
        REPORTS_DIR.mkdir(exist_ok=True)
        path = REPORTS_DIR / "donnees_reelles.json"
        path.write_text(json.dumps(statistics(real), indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
        print(f"statistiques agrégées -> {path.name}")
    else:
        print(f"commande inconnue : {command}")
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
