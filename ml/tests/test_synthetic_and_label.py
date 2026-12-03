"""Synthetic data checks and labelling helpers."""

import math
from pathlib import Path

import pytest

from stagepilot_ml.config import LABELS, SYNTHETIC_DIR
from stagepilot_ml.io import read_jsonl
from stagepilot_ml.label import by_annotator, cohen_kappa, parse_answer, resolve
from stagepilot_ml.synthetic import build, problems


def test_problems_of_a_synthetic_example() -> None:
    good = {"subject": "Re: <ETUDIANT>", "text": "Merci, <PERSONNE> de <ENTREPRISE>"}
    assert problems(good) == []
    assert "email en clair" in problems({"subject": "", "text": "écrire à a.b@c.fr"})
    assert any("balises inconnues" in p for p in problems({"subject": "", "text": "le <date>"}))
    assert "corps vide" in problems({"subject": "x", "text": " "})


def test_build_reports_missing_parts_and_duplicates(tmp_path: Path) -> None:
    block = "=== EXEMPLE ===\nsubject: Re\n--- body ---\nMême texte\n=== END ===\n"
    (tmp_path / "refus.txt").write_text(block * 2, encoding="utf-8")
    rows, errors = build(tmp_path)
    assert len(rows) == 1
    assert any("doublon" in e for e in errors)
    assert any("entretien.txt manquant" in e for e in errors)


def test_versioned_synthetic_set_is_balanced_clean_and_up_to_date() -> None:
    rows = read_jsonl(SYNTHETIC_DIR / "replies.jsonl")
    assert len(rows) == 300
    # 60 per class were written; 6 examples were then moved to the class the guide gives them
    counts = {label: sum(r["label"] == label for r in rows) for label in LABELS}
    assert all(55 <= n <= 65 for n in counts.values()), counts
    assert all(problems(r) == [] for r in rows)
    assert len({r["id"] for r in rows}) == 300
    rebuilt, errors = build(SYNTHETIC_DIR / "parts")
    assert errors == []
    assert rebuilt == rows, "replies.jsonl ne correspond plus à parts/ : python -m stagepilot_ml.synthetic"


def test_most_trusted_annotator_wins() -> None:
    entries = [
        {"id": "a", "label": "refus", "annotator": "tableau_2026"},
        {"id": "a", "label": "positive", "annotator": "claude"},
        {"id": "b", "label": "refus", "annotator": "claude"},
        {"id": "b", "label": "autre", "annotator": "humain"},
        {"id": "b", "label": "entretien", "annotator": "humain"},
    ]
    resolved = resolve(entries)
    assert resolved["a"]["label"] == "positive"
    assert resolved["b"]["label"] == "entretien"  # the latest answer of the human


def test_kappa() -> None:
    same = {"1": "refus", "2": "autre", "3": "positive"}
    assert cohen_kappa(same, same) == (1.0, 3)
    kappa, n = cohen_kappa({"1": "refus", "2": "refus"}, {"1": "refus", "2": "autre"})
    assert n == 2 and kappa == 0.0
    assert math.isnan(cohen_kappa({"1": "refus"}, {"2": "refus"})[0])


def test_answers() -> None:
    assert parse_answer("1", None) == LABELS[0]
    assert parse_answer("", "refus") == "refus"
    assert parse_answer("refus", None) == "refus"
    assert parse_answer("s", "refus") is None
    assert parse_answer("", None) is None


def test_accepted_suggestions_are_left_out_of_the_agreement() -> None:
    from stagepilot_ml.label import by_annotator, entry

    entries = [entry("a", "refus", "humain", accepted_suggestion=True), entry("b", "autre", "humain")]
    assert by_annotator(entries, "humain") == {"a": "refus", "b": "autre"}
    assert by_annotator(entries, "humain", independent_only=True) == {"b": "autre"}


def test_weak_labels_from_the_sheet(tmp_path: Path, monkeypatch: "pytest.MonkeyPatch") -> None:
    from openpyxl import Workbook

    from stagepilot_ml import label as label_module
    from stagepilot_ml.io import write_jsonl

    sheet = tmp_path / "suivi.xlsx"
    book = Workbook()
    ws = book.active
    assert ws is not None
    ws.append(["Entreprise", "Email", "Statut"])
    ws.append(["Fictivia", "rh@fictivia.test", "réponse -"])
    ws.append(["Zorglub", "contact@zorglub.test", "réponse reçue"])
    book.save(sheet)
    raw = tmp_path / "raw"
    write_jsonl(
        raw / "gmail_2026.jsonl",
        [
            {"id": "g1", "thread": "t1", "date": "2026-10-01", "body": "accusé", "company_email": "rh@fictivia.test"},
            {
                "id": "g2",
                "thread": "t1",
                "date": "2026-10-03",
                "body": "non merci",
                "company_email": "rh@fictivia.test",
            },
            {"id": "g3", "thread": "t2", "date": "2026-10-02", "body": "?", "company_email": "contact@zorglub.test"},
        ],
    )
    monkeypatch.setattr(label_module, "RAW_DIR", raw)
    monkeypatch.setattr(label_module, "LABELS_FILE", tmp_path / "labels.jsonl")

    label_module.prelabel_from_sheet(sheet)

    weak = by_annotator(read_jsonl(tmp_path / "labels.jsonl"), "tableau_2026")
    assert weak == {"g2": "refus"}  # last reply of the thread only; "réponse reçue" says nothing


def test_entities_from_the_sheet(tmp_path: Path, monkeypatch: "pytest.MonkeyPatch") -> None:
    from openpyxl import Workbook

    from stagepilot_ml import entities as entities_module
    from stagepilot_ml.anonymize import KnownEntities

    sheet = tmp_path / "suivi.xlsx"
    book = Workbook()
    ws = book.active
    assert ws is not None
    ws.append(["Entreprise", "Email", "Contact (nom)", "Statut"])
    ws.append(["Fictivia Conseil", "rh@fictivia.test", "Gaëlle Tartempion", "réponse -"])
    ws.append(["Jamais Contactée", "x@jamais.test", "", "à contacter"])
    ws.append(["Courant", "a@courant.test", "", "envoyé"])
    book.save(sheet)
    monkeypatch.setattr(entities_module, "RAW_DIR", tmp_path / "raw")

    known = KnownEntities()
    assert entities_module.from_sheet(sheet, known) == 2
    assert {"Fictivia Conseil", "fictivia"} <= known.companies
    assert "Jamais Contactée" not in known.companies
    assert {"Gaëlle Tartempion", "Tartempion"} <= known.persons
    dropped = entities_module.drop_common_words(known, {"courant"})
    assert dropped == 2 and "Courant" not in known.companies  # "Courant" and the domain "courant"


def test_corrections_from_stagepilot_become_human_labels(tmp_path: Path, monkeypatch: "pytest.MonkeyPatch") -> None:
    from stagepilot_ml import label as label_module
    from stagepilot_ml.io import write_jsonl

    export = tmp_path / "replies.jsonl"
    write_jsonl(
        export,
        [
            {"id": 12, "subject": "Re", "body": "texte", "corrected_label": "entretien", "predicted_label": "autre"},
            {"id": 13, "subject": "Re", "body": "texte", "corrected_label": None, "predicted_label": "refus"},
            {"id": 14, "subject": "Re", "body": "texte", "corrected_label": "inconnue"},
        ],
    )
    monkeypatch.setattr(label_module, "LABELS_FILE", tmp_path / "labels.jsonl")

    label_module.import_corrections(export)
    label_module.import_corrections(export)  # importing twice adds nothing

    human = [e for e in read_jsonl(tmp_path / "labels.jsonl") if e["annotator"] == "humain"]
    assert [(e["id"], e["label"]) for e in human] == [("12", "entretien")]
