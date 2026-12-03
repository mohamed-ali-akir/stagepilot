"""Prediction with the exported model (stagepilot_ml.export_model), in pure Python: no numpy, no scikit-learn.

It reproduces exactly what scikit-learn does (a test compares both on hundreds of texts):
    text -> lower case, accents removed -> word n-grams and character n-grams inside words
    -> TF-IDF (1 + log(count)) x idf, L2-normalised per vectorizer -> linear scores -> softmax.
"""

import json
import math
import re
import unicodedata
from collections import Counter
from collections.abc import Iterator
from dataclasses import dataclass
from pathlib import Path
from typing import Any

_WHITE_SPACES = re.compile(r"\s\s+")


def strip_accents_unicode(text: str) -> str:
    """As sklearn.feature_extraction.text.strip_accents_unicode."""
    try:
        text.encode("ASCII", errors="strict")
        return text
    except UnicodeEncodeError:
        normalized = unicodedata.normalize("NFKD", text)
        return "".join(c for c in normalized if not unicodedata.combining(c))


@dataclass
class Vectorizer:
    analyzer: str
    ngram_range: tuple[int, int]
    lowercase: bool
    strip_accents: str | None
    token_pattern: re.Pattern[str]
    sublinear_tf: bool
    vocabulary: dict[str, int]
    idf: list[float]
    offset: int  # position of this vectorizer's first column in the coefficient matrix

    def _preprocess(self, text: str) -> str:
        if self.lowercase:
            text = text.lower()
        if self.strip_accents == "unicode":
            text = strip_accents_unicode(text)
        return text

    def _terms(self, text: str) -> Iterator[str]:
        low, high = self.ngram_range
        if self.analyzer == "word":
            tokens = self.token_pattern.findall(text)
            for n in range(low, high + 1):
                for i in range(len(tokens) - n + 1):
                    yield " ".join(tokens[i : i + n])
        elif self.analyzer == "char_wb":
            for word in _WHITE_SPACES.sub(" ", text).split():
                padded = f" {word} "
                for n in range(low, high + 1):
                    offset = 0
                    yield padded[offset : offset + n]
                    while offset + n < len(padded):
                        offset += 1
                        yield padded[offset : offset + n]
                    if offset == 0:  # the word is shorter than n: one n-gram only
                        break
        else:
            raise ValueError(f"analyseur non pris en charge : {self.analyzer}")

    def transform(self, text: str) -> dict[int, float]:
        counts = Counter(self.vocabulary[t] for t in self._terms(self._preprocess(text)) if t in self.vocabulary)
        weights = {
            index: ((1 + math.log(count)) if self.sublinear_tf else count) * self.idf[index]
            for index, count in counts.items()
        }
        norm = math.sqrt(sum(w * w for w in weights.values()))
        return {self.offset + i: w / norm for i, w in weights.items()} if norm else {}


@dataclass(frozen=True)
class Prediction:
    label: str
    probability: float
    probabilities: dict[str, float]


class Model:
    def __init__(self, data: dict[str, Any]) -> None:
        if data.get("format") != 1:
            raise ValueError(f"format de modèle inconnu : {data.get('format')}")
        version = data.get("model_version")
        # StagePilot refuses a prediction whose version is empty or longer than 100 characters
        if not isinstance(version, str) or not 0 < len(version) <= 100:
            raise ValueError("version du modèle absente ou trop longue")
        self.version: str = version
        self.classes: list[str] = list(data["classes"])
        self.coef: list[list[float]] = data["coef"]
        self.intercept: list[float] = data["intercept"]
        self.vectorizers: list[Vectorizer] = []
        offset = 0
        for v in data["vectorizers"]:
            # only what is reproduced here is accepted: anything else would load and then silently mispredict
            if (
                v["analyzer"] not in ("word", "char_wb")
                or v["norm"] != "l2"
                or v["strip_accents"] not in (None, "unicode")
            ):
                raise ValueError(
                    f"réglage de vectoriseur non pris en charge : {v['analyzer']}, {v['norm']}, {v['strip_accents']}"
                )
            if len(v["idf"]) != len(v["vocabulary"]):
                raise ValueError("modèle incohérent : vocabulaire et idf de tailles différentes")
            self.vectorizers.append(
                Vectorizer(
                    analyzer=v["analyzer"],
                    ngram_range=(int(v["ngram_range"][0]), int(v["ngram_range"][1])),
                    lowercase=bool(v["lowercase"]),
                    strip_accents=v["strip_accents"],
                    token_pattern=re.compile(v["token_pattern"]),
                    sublinear_tf=bool(v["sublinear_tf"]),
                    vocabulary=v["vocabulary"],
                    idf=v["idf"],
                    offset=offset,
                )
            )
            offset += len(v["idf"])
        if any(len(row) != offset for row in self.coef):
            raise ValueError("modèle incohérent : coefficients et vocabulaires de tailles différentes")
        if not len(self.classes) == len(self.coef) == len(self.intercept) or len(self.classes) < 3:
            # 3 classes or more: one row of coefficients per class, softmax (multinomial logistic regression)
            raise ValueError("modèle incohérent : classes, coefficients et constantes en nombres différents")

    @classmethod
    def load(cls, path: Path) -> "Model":
        return cls(json.loads(path.read_text(encoding="utf-8")))

    def predict_proba(self, text: str) -> dict[str, float]:
        features: dict[int, float] = {}
        for vectorizer in self.vectorizers:
            features.update(vectorizer.transform(text))
        scores = [
            b + sum(row[i] * x for i, x in features.items()) for row, b in zip(self.coef, self.intercept, strict=True)
        ]
        top = max(scores)
        exps = [math.exp(s - top) for s in scores]
        total = sum(exps)
        return {label: e / total for label, e in zip(self.classes, exps, strict=True)}

    def predict(self, text: str) -> Prediction:
        probabilities = self.predict_proba(text)
        label = max(probabilities, key=lambda k: probabilities[k])
        return Prediction(label, probabilities[label], probabilities)
