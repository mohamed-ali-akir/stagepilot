"""Dataset split, rules, metrics, baseline and display (made-up or synthetic data only)."""

from pathlib import Path

import pytest

from stagepilot_ml import rules
from stagepilot_ml.anonymize import published_leaks
from stagepilot_ml.baseline import build_pipeline, cross_validate, top_features
from stagepilot_ml.config import LABELS
from stagepilot_ml.dataset import fold_roles, groups, load_synthetic, make_splits, text_of
from stagepilot_ml.display import MASK, show_examples, visible_text
from stagepilot_ml.evaluate import bootstrap_macro_f1, choose_threshold, coverage_curve, report


def test_same_thread_or_same_text_share_a_group() -> None:
    rows = [
        {"id": "a", "subject": "Re", "text": "Votre courriel attend en file : validez-le ici <URL> merci beaucoup"},
        {
            "id": "b",
            "subject": "Autre objet",
            "text": "Votre courriel attend en file : validez-le ici <EMAIL> merci beaucoup",
        },
        {"id": "c", "subject": "Re", "text": "Non merci"},
        {"id": "d", "subject": "Re", "text": "Merci, à bientôt"},
        {"id": "e", "subject": "Re", "text": "Autre chose"},
    ]
    group = dict(zip("abcde", groups(rows, {"c": "t1", "d": "t1", "e": "t2"}), strict=True))
    assert group["a"] == group["b"]  # same text
    assert group["c"] == group["d"]  # same thread
    assert len({group["a"], group["c"], group["e"]}) == 3


def test_splits_are_reproducible_and_keep_groups_together() -> None:
    rows = [{**r, "group": f"g{i // 2}"} for i, r in enumerate(load_synthetic()[:100])]
    first, second = make_splits(rows), make_splits(rows)
    assert first == second
    assert set(first.values()) == {0, 1, 2, 3, 4}
    for i in range(0, 100, 2):
        assert first[rows[i]["id"]] == first[rows[i + 1]["id"]]


def test_fold_roles() -> None:
    assert fold_roles(0) == (0, 1)
    assert fold_roles(4) == (4, 0)


@pytest.mark.parametrize(
    ("subject", "text", "expected"),
    [
        ("Réponse automatique : absent", "Je suis absent jusqu'au 3.", "auto_reply"),
        ("Re: Candidature", "Malheureusement, nous ne prenons pas de stagiaire.", "refus"),
        ("Re: Candidature", "Nous ne sommes pas en mesure de donner suite.", "refus"),
        ("Re: Candidature", "Seriez-vous disponible mardi ?", "autre"),
    ],
)
def test_rules(subject: str, text: str, expected: str) -> None:
    assert rules.predict(subject, text) == expected


def test_report_counts_every_class_the_same() -> None:
    truth = ["refus"] * 8 + ["entretien", "positive"]
    always_refus = report(truth, ["refus"] * 10)
    assert always_refus["accuracy"] == pytest.approx(0.8)
    # high accuracy, low macro-F1: the rare classes are never found
    assert always_refus["macro_f1"] == pytest.approx((2 * 0.8 / 1.8) / len(LABELS))
    assert always_refus["par_classe"]["entretien"]["support"] == 1


def test_bootstrap_interval_is_stable_and_surrounds_the_score() -> None:
    truth = ["refus"] * 30 + ["auto_reply"] * 10 + ["entretien"]
    pred = ["refus"] * 27 + ["autre"] * 3 + ["auto_reply"] * 8 + ["refus"] * 2 + ["entretien"]
    low, high = bootstrap_macro_f1(truth, pred, n=300)
    assert (low, high) == bootstrap_macro_f1(truth, pred, n=300)
    score = report(truth, pred, labels=sorted(set(truth)))["macro_f1"]
    assert low <= score <= high


def test_threshold_is_the_lowest_reaching_the_target() -> None:
    probabilities = [0.9, 0.8, 0.7, 0.3, 0.25]
    correct = [True, True, True, False, False]
    curve = coverage_curve(probabilities, correct)
    assert choose_threshold(curve, 0.9) == pytest.approx(0.35)
    assert curve[0]["couverture"] == 1.0


def test_baseline_learns_the_synthetic_classes() -> None:
    synthetic = load_synthetic()
    model = build_pipeline(1.0).fit([text_of(r) for r in synthetic], [r["label"] for r in synthetic])
    assert (
        model.predict(["Re: Candidature\nSeriez-vous disponible jeudi à 14 h pour un entretien en visio ?"])[0]
        == "entretien"
    )
    assert (
        model.predict(["Re: Candidature\nMalheureusement nous ne prenons pas de stagiaire cette année."])[0] == "refus"
    )
    tops = top_features(model, 5)
    assert set(tops) == set(LABELS) and all(len(words) == 5 for words in tops.values())


def test_cross_validation_predicts_each_reply_once() -> None:
    synthetic = load_synthetic()
    fake_real = [{**r, "id": f"r{i}"} for i, r in enumerate(synthetic[::6])]
    folds = {r["id"]: i % 5 for i, r in enumerate(fake_real)}
    cv = cross_validate(fake_real, [], folds, "reel")
    assert sorted(cv.ids) == sorted(r["id"] for r in fake_real)
    assert len(cv.chosen_c) == 5


def test_real_text_is_masked(monkeypatch: pytest.MonkeyPatch) -> None:
    real = {"id": "g_1", "subject": "Re", "text": "texte d'une vraie entreprise", "label": "refus", "source": "real"}
    synthetic = {"id": "s_1", "subject": "Re", "text": "texte inventé", "label": "refus", "source": "synthetic"}
    monkeypatch.delenv("SHOW_REAL_TEXT", raising=False)
    assert visible_text(real) == MASK
    assert "texte inventé" in visible_text(synthetic)
    assert show_examples([real])[0] == {"id": "g_1", "label": "refus", "texte": MASK}
    monkeypatch.setenv("SHOW_REAL_TEXT", "1")
    assert "vraie entreprise" in visible_text(real)


def test_published_files_are_scanned_for_real_text(tmp_path: Path) -> None:
    real = "Bonjour, notre atelier de Villefictive ferme ses portes en décembre, désolé pour votre stage."
    boilerplate = "Nous avons bien reçu votre candidature et nous vous en remercions vivement."
    (tmp_path / "reports").mkdir()
    (tmp_path / "reports" / "ok.json").write_text(f'{{"x": "{boilerplate}"}}', encoding="utf-8")
    (tmp_path / "notes.md").write_text(f"exemple : {real}", encoding="utf-8")
    found = dict(published_leaks([real, boilerplate], tmp_path, boilerplate=[boilerplate]))
    assert "notes.md" in found
    assert "reports/ok.json" not in found


def test_placeholders_do_not_split_a_template() -> None:
    from stagepilot_ml.dataset import _normalized

    assert _normalized("Merci <PERSONNE>, à bientôt") == _normalized("Merci <ENTREPRISE> à bientôt !")


def test_replies_labelled_after_the_split_get_a_fold() -> None:
    from stagepilot_ml.dataset import complete_splits

    rows = [{"id": "old", "group": "aa"}, {"id": "same_group", "group": "aa"}, {"id": "new", "group": "0f"}]
    completed = complete_splits(rows, {"old": 3})
    assert completed["old"] == 3
    assert completed["same_group"] == 3  # stays with its group
    assert completed["new"] in range(5)
    assert complete_splits(rows, {"old": 3}) == completed


def test_a_sentence_cut_over_two_notebook_lines_is_found(tmp_path: Path) -> None:
    import json

    real = "Notre atelier de Villefictive ferme ses portes en décembre, désolé pour votre stage."
    cell = {
        "cell_type": "markdown",
        "metadata": {},
        "source": ["Notre atelier de Villefictive ferme ses\n", "portes en décembre, désolé pour votre stage."],
    }
    (tmp_path / "notebooks").mkdir()
    (tmp_path / "notebooks" / "n.ipynb").write_text(json.dumps({"cells": [cell]}), encoding="utf-8")
    (tmp_path / "notebooks" / "n.py").write_text(
        "# Notre atelier de Villefictive ferme ses\n# portes en décembre, désolé pour votre stage.\n", encoding="utf-8"
    )
    found = dict(published_leaks([real], tmp_path))
    assert "notebooks/n.ipynb" in found and "notebooks/n.py" in found


def test_mcnemar() -> None:
    from stagepilot_ml.evaluate import mcnemar

    truth = ["refus"] * 10
    same = mcnemar(truth, ["refus"] * 10, ["refus"] * 10)
    assert same["p_value"] == 1.0
    # the second model is right on 8 replies where the first is wrong, never the reverse: p = 2 / 2^8
    result = mcnemar(truth, ["autre"] * 8 + ["refus"] * 2, ["refus"] * 10)
    assert (result["seul_le_premier"], result["seul_le_second"]) == (0, 8)
    assert result["p_value"] == pytest.approx(2 / 256)
