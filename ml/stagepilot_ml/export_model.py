"""Trains the production model and exports it to JSON for the service (prediction in pure Python, no scikit-learn).

The JSON holds, for each of the two TF-IDF vectorizers, its settings, vocabulary and IDF weights, then the
coefficients of the logistic regression. Its vocabulary comes from the training texts: trained on real replies, it
is personal data and is never versioned (models/ is ignored by Git). Only the metadata (version, date, data, metrics,
fingerprint of the file) is versioned, in reports/model_metadata.json.

    python -m stagepilot_ml.export_model                     # synthetic + real -> models/model.json
    python -m stagepilot_ml.export_model --synthetic-only    # -> models/model-synthetique.json (CI, demo)
"""

import argparse
import hashlib
import json
import sys
from datetime import UTC, datetime
from pathlib import Path
from typing import Any, Final

from stagepilot_ml.config import LABELS, MODELS_DIR, REPORTS_DIR

FORMAT_VERSION: Final = 1


def _vectorizer(name: str, vectorizer: Any) -> dict[str, Any]:
    return {
        "nom": name,
        "analyzer": vectorizer.analyzer,
        "ngram_range": list(vectorizer.ngram_range),
        "lowercase": vectorizer.lowercase,
        "strip_accents": vectorizer.strip_accents,
        "token_pattern": vectorizer.token_pattern,
        "sublinear_tf": vectorizer.sublinear_tf,
        "norm": vectorizer.norm,
        "vocabulary": {term: int(index) for term, index in sorted(vectorizer.vocabulary_.items())},
        "idf": [float(x) for x in vectorizer.idf_],
    }


def to_json(pipeline: Any) -> dict[str, Any]:
    """The fitted pipeline of baseline.build_pipeline, as plain data."""
    features = pipeline.named_steps["features"]
    clf = pipeline.named_steps["clf"]
    vectorizers = [_vectorizer(name, vectorizer) for name, vectorizer in features.transformer_list]
    # columns of the coefficient matrix: the vectorizers one after the other, in this order
    classes = [str(c) for c in clf.classes_]
    return {
        "format": FORMAT_VERSION,
        "vectorizers": vectorizers,
        "classes": classes,
        "coef": [[float(x) for x in row] for row in clf.coef_],
        "intercept": [float(x) for x in clf.intercept_],
    }


def fingerprint(path: Path) -> str:
    return hashlib.sha256(path.read_bytes()).hexdigest()


def main(argv: list[str] | None = None) -> int:
    import sklearn

    from stagepilot_ml.baseline import train_final
    from stagepilot_ml.dataset import SPLITS_FILE, load_real, load_synthetic

    parser = argparse.ArgumentParser(description="Entraîne et exporte le modèle de production.")
    parser.add_argument("--synthetic-only", action="store_true", help="sans vraies réponses (CI, démonstration)")
    parser.add_argument("--out", type=Path, help="défaut : models/model.json, ou model-synthetique.json")
    args = parser.parse_args(argv)
    # never the same file: a synthetic test must not replace the production model described in model_metadata.json
    out: Path = args.out or MODELS_DIR / ("model-synthetique.json" if args.synthetic_only else "model.json")

    report_path = REPORTS_DIR / "baseline.json"
    if not report_path.exists() and not args.synthetic_only:
        print("reports/baseline.json absent : exécuter d'abord le notebook 01 (make notebooks).")
        return 1
    baseline = json.loads(report_path.read_text(encoding="utf-8")) if report_path.exists() else {}
    c = float(baseline.get("C_final", 1.0))
    synthetic = load_synthetic()
    real = [] if args.synthetic_only else load_real()
    if not args.synthetic_only and not real:
        print("Pas de vraies réponses étiquetées : utiliser --synthetic-only, ou voir docs/donnees.md.")
        return 1

    pipeline = train_final(real, synthetic, c)
    trained_at = datetime.now(UTC)
    version = f"tfidf-lr-{trained_at:%Y%m%d-%H%M}" + ("-synthetique" if args.synthetic_only else "")
    payload = {**to_json(pipeline), "model_version": version}
    out.parent.mkdir(parents=True, exist_ok=True)
    out.write_text(json.dumps(payload, ensure_ascii=False, separators=(",", ":")), encoding="utf-8")

    main_experiment = baseline.get("experiences", {}).get("synthetique+reel", {})
    metadata = {
        "model_version": version,
        "date": trained_at.isoformat(timespec="seconds"),
        "fichier": out.name,
        "sha256": fingerprint(out),
        "taille_octets": out.stat().st_size,
        "algorithme": "TF-IDF (mots 1-2 + lettres 3-5) + régression logistique, class_weight=balanced",
        "C": c,
        "classes": payload["classes"],
        "donnees": {
            "synthetiques": len(synthetic),
            "reelles": len(real),
            "repartition_reelles": {label: sum(r["label"] == label for r in real) for label in LABELS},
            "sha256_decoupage": fingerprint(SPLITS_FILE) if SPLITS_FILE.exists() else None,
        },
        "scikit_learn": sklearn.__version__,
        "evaluation": None
        if args.synthetic_only
        else {
            "protocole": baseline.get("protocole"),
            "macro_f1": main_experiment.get("macro_f1"),
            "ic95_macro_f1": main_experiment.get("ic95_macro_f1"),
            "macro_f1_sans_entretien": baseline.get("macro_f1_sans_entretien", {}).get("synthetique+reel"),
            "accuracy": main_experiment.get("accuracy"),
        },
        "seuil_a_verifier": baseline.get("seuil_a_verifier"),
    }
    metadata_path = out.with_suffix(".meta.json")
    metadata_path.write_text(json.dumps(metadata, indent=1, ensure_ascii=False) + "\n", encoding="utf-8")
    if not args.synthetic_only:
        # the versioned copy: no vocabulary, no text, only the description of the model in production
        (REPORTS_DIR / "model_metadata.json").write_text(metadata_path.read_text(encoding="utf-8"), encoding="utf-8")
    size = out.stat().st_size / 1e6
    print(f"{version} : {size:.1f} Mo -> {out} (+ {metadata_path.name})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
