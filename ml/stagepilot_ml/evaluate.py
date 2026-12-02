"""Metrics, computed the same way for every model (rules, TF-IDF, CamemBERT)."""

from collections.abc import Sequence
from typing import Any

import numpy as np

from stagepilot_ml.config import LABELS, SEED


def report(y_true: Sequence[str], y_pred: Sequence[str], labels: Sequence[str] = LABELS) -> dict[str, Any]:
    """Precision, recall, F1 and support per class, macro-F1 (plain average of the per-class F1: every class counts
    the same, however rare) and accuracy (share of correct answers, dominated by the frequent class)."""
    from sklearn.metrics import accuracy_score, f1_score, precision_recall_fscore_support

    precision, recall, f1, support = precision_recall_fscore_support(
        y_true, y_pred, labels=list(labels), zero_division=0
    )
    per_class = {
        label: {"precision": float(p), "rappel": float(r), "f1": float(f), "support": int(s)}
        for label, p, r, f, s in zip(labels, precision, recall, f1, support, strict=True)
    }
    present = [label for label in labels if per_class[label]["support"] > 0]
    return {
        "macro_f1": float(f1_score(y_true, y_pred, labels=list(labels), average="macro", zero_division=0)),
        "macro_f1_classes_presentes": float(f1_score(y_true, y_pred, labels=present, average="macro", zero_division=0)),
        "accuracy": float(accuracy_score(y_true, y_pred)),
        "par_classe": per_class,
    }


def bootstrap_macro_f1(
    y_true: Sequence[str], y_pred: Sequence[str], n: int = 2000, seed: int = SEED
) -> tuple[float, float]:
    """95 % confidence interval of the macro-F1, by resampling the replies with replacement (with 87 replies, the
    score itself moves a lot from one sample to another).

    The resampling is stratified: each class keeps its number of replies. Otherwise the only "entretien" reply is
    missing from about a third of the samples, and the score of those samples no longer measures the same thing."""
    from sklearn.metrics import f1_score

    rng = np.random.default_rng(seed)
    truth, pred = np.asarray(y_true), np.asarray(y_pred)
    labels = sorted(set(truth))
    by_class = [np.flatnonzero(truth == label) for label in labels]
    scores = []
    for _ in range(n):
        index = np.concatenate([rng.choice(members, size=len(members), replace=True) for members in by_class])
        scores.append(f1_score(truth[index], pred[index], labels=labels, average="macro", zero_division=0))
    low, high = np.percentile(scores, [2.5, 97.5])
    return float(low), float(high)


def confusion(y_true: Sequence[str], y_pred: Sequence[str], labels: Sequence[str] = LABELS) -> list[list[int]]:
    """Rows: true class; columns: predicted class (order of LABELS)."""
    from sklearn.metrics import confusion_matrix

    matrix: list[list[int]] = confusion_matrix(y_true, y_pred, labels=list(labels)).tolist()
    return matrix


def coverage_curve(probabilities: Sequence[float], correct: Sequence[bool]) -> list[dict[str, float]]:
    """For each threshold: share of replies the model keeps (probability >= threshold) and accuracy on them.
    Below the threshold, the reply is shown "à vérifier" in StagePilot."""
    probs, ok = np.asarray(probabilities), np.asarray(correct)
    curve = []
    for threshold in np.round(np.arange(0.2, 0.96, 0.05), 2):
        kept = probs >= threshold
        curve.append(
            {
                "seuil": float(threshold),
                "couverture": float(kept.mean()),
                "exactitude": float(ok[kept].mean()) if kept.any() else float("nan"),
            }
        )
    return curve


def choose_threshold(curve: list[dict[str, float]], target: float = 0.9) -> float:
    """Lowest threshold whose accuracy reaches the target: as few replies to check by hand as possible."""
    for point in curve:
        if point["exactitude"] >= target:
            return point["seuil"]
    return curve[-1]["seuil"]


def mcnemar(truth: Sequence[str], first: Sequence[str], second: Sequence[str]) -> dict[str, float]:
    """Exact McNemar test: are two models really different on the same replies? Only the replies where exactly one of
    them is right count (b: only the first is right, c: only the second). Under "no difference", b follows a
    binomial law of parameter 1/2 over b + c tries; p-value = probability of a split at least this uneven."""
    from math import comb

    b = sum(t == x and t != y for t, x, y in zip(truth, first, second, strict=True))
    c = sum(t != x and t == y for t, x, y in zip(truth, first, second, strict=True))
    n = b + c
    if n == 0:
        return {"seul_le_premier": 0, "seul_le_second": 0, "p_value": 1.0}
    tail = sum(comb(n, k) for k in range(0, min(b, c) + 1)) / 2**n
    return {"seul_le_premier": b, "seul_le_second": c, "p_value": min(1.0, 2 * tail)}


MIN_GAIN = 0.05  # macro-F1 points
MAX_P_VALUE = 0.05


def choose_production_model(baseline_macro_f1: float, candidate_macro_f1: float, p_value: float) -> str:
    """Decision rule fixed before seeing the results: the bigger model replaces the light one only if it gains more
    than MIN_GAIN of macro-F1 AND the difference is significant (McNemar p-value below MAX_P_VALUE), both measured on
    the same predictions."""
    if candidate_macro_f1 - baseline_macro_f1 > MIN_GAIN and p_value < MAX_P_VALUE:
        return "candidat"
    return "reference"
