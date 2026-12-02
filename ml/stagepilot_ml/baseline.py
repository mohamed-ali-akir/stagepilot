"""Reference model: TF-IDF (words and character n-grams) + logistic regression, evaluated by cross-validation
on the real replies only.

For each fold k: test = real fold k, validation = real fold k+1 (choice of C), training = the other real folds
(and/or the synthetic replies, depending on the experiment). After the choice of C, the model is trained again on
training + validation, then predicts the test fold. Every real reply is thus predicted exactly once, by a model that
never saw it ("out-of-fold" predictions).
"""

from collections.abc import Sequence
from dataclasses import dataclass, field
from typing import Any, Literal

import numpy as np

from stagepilot_ml.config import SEED
from stagepilot_ml.dataset import N_FOLDS, complete_splits, fold_roles, text_of
from stagepilot_ml.io import Row

C_GRID: tuple[float, ...] = (0.3, 1.0, 3.0, 10.0)
Training = Literal["synthetique", "reel", "synthetique+reel"]


def build_pipeline(c: float = 1.0) -> Any:
    from sklearn.feature_extraction.text import TfidfVectorizer
    from sklearn.linear_model import LogisticRegression
    from sklearn.pipeline import FeatureUnion, Pipeline

    features = FeatureUnion(
        [
            # words and pairs of words: "pas de stage", "bien reçu"
            ("mots", TfidfVectorizer(ngram_range=(1, 2), sublinear_tf=True, strip_accents="unicode", min_df=1)),
            # 3 to 5 letters inside words: robust to typos and to word endings ("recrut-ons", "recrut-ement")
            (
                "lettres",
                TfidfVectorizer(analyzer="char_wb", ngram_range=(3, 5), sublinear_tf=True, strip_accents="unicode"),
            ),
        ]
    )
    # class_weight="balanced": a mistake on a rare class costs more, so that the model does not answer "refus" to all
    model = LogisticRegression(C=c, class_weight="balanced", max_iter=5000, random_state=SEED)
    return Pipeline([("features", features), ("clf", model)])


def _fit(rows: Sequence[Row], c: float) -> Any:
    pipeline = build_pipeline(c)
    pipeline.fit([text_of(r) for r in rows], [r["label"] for r in rows])
    return pipeline


def _macro_f1(pipeline: Any, rows: Sequence[Row]) -> float:
    """Same definition as the reported score (evaluate.report): the 5 classes, 0 for a class never found."""
    from stagepilot_ml.evaluate import report

    return float(report([r["label"] for r in rows], list(pipeline.predict([text_of(r) for r in rows])))["macro_f1"])


@dataclass
class CrossValidation:
    training: Training
    ids: list[str] = field(default_factory=list)
    truth: list[str] = field(default_factory=list)
    predicted: list[str] = field(default_factory=list)
    probability: list[float] = field(default_factory=list)  # probability of the predicted class
    chosen_c: list[float] = field(default_factory=list)


def cross_validate(
    real: Sequence[Row], synthetic: Sequence[Row], folds: dict[str, int], training: Training
) -> CrossValidation:
    result = CrossValidation(training)
    folds = complete_splits(list(real), folds)  # replies labelled after the split was frozen
    for fold in range(N_FOLDS):
        test_fold, val_fold = fold_roles(fold)
        test = [r for r in real if folds[r["id"]] == test_fold]
        val = [r for r in real if folds[r["id"]] == val_fold]
        train_real = [r for r in real if folds[r["id"]] not in (test_fold, val_fold)]
        if not test:
            continue
        extra = list(synthetic) if training != "reel" else []
        base = train_real if training != "synthetique" else []
        best_c = max(C_GRID, key=lambda c: _macro_f1(_fit(extra + base, c), val)) if val else 1.0
        # retrained on training + validation once C is chosen (only real data for the "reel" experiment)
        final_rows = extra + (base + val if training != "synthetique" else [])
        model = _fit(final_rows, best_c)
        probabilities = model.predict_proba([text_of(r) for r in test])
        classes = list(model.classes_)
        for row, probs in zip(test, probabilities, strict=True):
            best = int(np.argmax(probs))
            result.ids.append(row["id"])
            result.truth.append(row["label"])
            result.predicted.append(classes[best])
            result.probability.append(float(probs[best]))
        result.chosen_c.append(best_c)
    return result


def top_features(pipeline: Any, n: int = 8) -> dict[str, list[str]]:
    """The n-grams that weigh most for each class: what the model "looks at" (explainability)."""
    names = pipeline.named_steps["features"].get_feature_names_out()
    clf = pipeline.named_steps["clf"]
    tops: dict[str, list[str]] = {}
    for index, label in enumerate(clf.classes_):
        words: list[str] = []
        for i in np.argsort(clf.coef_[index])[::-1]:  # heaviest first; letter n-grams are skipped (unreadable)
            if str(names[i]).startswith("mots__"):
                words.append(str(names[i]).split("__", 1)[1])
                if len(words) == n:
                    break
        tops[str(label)] = words
    return tops


def train_final(real: Sequence[Row], synthetic: Sequence[Row], c: float) -> Any:
    """The production model: every real reply and every synthetic reply."""
    return _fit(list(synthetic) + list(real), c)
