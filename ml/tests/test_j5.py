"""CamemBERT notebook and fine-tuning helpers that need neither torch nor a GPU."""

import ast
import json
import re

import pytest

from stagepilot_ml.config import LABELS, ML_DIR
from stagepilot_ml.finetune import FinetuneConfig, class_weights

NOTEBOOK = ML_DIR / "notebooks" / "02_camembert.ipynb"


def test_class_weights_are_balanced() -> None:
    labels = ["refus"] * 6 + ["entretien"] * 2 + ["autre"] * 2
    weights = dict(zip(LABELS, class_weights(labels), strict=True))
    assert weights["refus"] == pytest.approx(10 / (5 * 6))
    assert weights["entretien"] == pytest.approx(10 / (5 * 2))
    assert weights["positive"] == 1.0  # absent class


def test_default_config_protects_against_overfitting() -> None:
    config = FinetuneConfig()
    assert config.frozen_layers > 0 and config.patience >= 1 and config.weight_decay > 0
    assert len(config.seeds) >= 3


def _from_pretrained_calls(source: str) -> list[ast.Call]:
    tree = ast.parse("\n".join(line for line in source.splitlines() if not line.lstrip().startswith("%")))
    return [
        node
        for node in ast.walk(tree)
        if isinstance(node, ast.Call) and isinstance(node.func, ast.Attribute) and node.func.attr == "from_pretrained"
    ]


def test_the_pretrained_model_is_pinned_to_one_commit_of_the_hub() -> None:
    """Without a revision, from_pretrained takes whatever the repository holds that day: other weights, other
    tokenizer, or a file changed by whoever controls the repository."""
    assert re.fullmatch(r"[0-9a-f]{40}", FinetuneConfig().model_revision)
    sources = {
        "finetune.py": (ML_DIR / "stagepilot_ml" / "finetune.py").read_text(encoding="utf-8"),
        "02_camembert.ipynb": "\n".join(_code_cells()),
    }
    for name, source in sources.items():
        calls = _from_pretrained_calls(source)
        assert calls, name
        for call in calls:
            revision = [k.value for k in call.keywords if k.arg == "revision"]
            assert revision and ast.unparse(revision[0]) == "config.model_revision", f"{name}:{call.lineno}"


def _code_cells() -> list[str]:
    cells = json.loads(NOTEBOOK.read_text(encoding="utf-8"))["cells"]
    return ["".join(c["source"]) for c in cells if c["cell_type"] == "code"]


def test_notebook_code_is_valid_python() -> None:
    for source in _code_cells():
        # "%pip" lines are Jupyter magics, not Python
        ast.parse("\n".join(line for line in source.splitlines() if not line.lstrip().startswith("%")))


def test_notebook_uses_the_same_split_and_metrics_as_the_baseline() -> None:
    code = "\n".join(_code_cells())
    assert 'folds = {r["id"]: r["fold"] for r in real}' in code  # folds of data/splits.json, carried by the bundle
    assert "from stagepilot_ml.evaluate import" in code
    assert "from stagepilot_ml.finetune import" in code


def test_notebook_is_committed_without_outputs() -> None:
    cells = json.loads(NOTEBOOK.read_text(encoding="utf-8"))["cells"]
    assert all(not c.get("outputs") for c in cells if c["cell_type"] == "code")


def test_notebook_matches_its_source() -> None:
    import jupytext

    expected = jupytext.reads((ML_DIR / "notebooks" / "02_camembert.py").read_text(encoding="utf-8"), fmt="py:percent")
    wanted = ["".join(c.source) for c in expected.cells if c.cell_type == "code"]
    assert _code_cells() == wanted, "02_camembert.ipynb est en retard sur le .py : make notebooks"


def test_decision_rule() -> None:
    from stagepilot_ml.evaluate import choose_production_model

    assert choose_production_model(0.60, 0.70, 0.01) == "candidat"
    assert choose_production_model(0.60, 0.70, 0.20) == "reference"  # gain not significant
    assert choose_production_model(0.60, 0.64, 0.001) == "reference"  # significant but too small
    assert choose_production_model(0.60, 0.50, 0.001) == "reference"


def test_ensemble_averages_the_seeds() -> None:
    from stagepilot_ml.finetune import SeedResult, ensemble

    a = SeedResult(
        1, ids=["x", "y"], truth=["refus", "autre"], probabilities=[[0, 0, 0.6, 0, 0.4], [0, 0, 0.9, 0, 0.1]]
    )
    b = SeedResult(
        2, ids=["y", "x"], truth=["autre", "refus"], probabilities=[[0, 0, 0.1, 0, 0.9], [0, 0, 0.2, 0, 0.8]]
    )
    merged = ensemble([a, b])
    assert merged.ids == ["x", "y"]
    assert merged.predicted == ["autre", "refus"]  # x: refus 0.4 / autre 0.6 ; y: refus 0.5 / autre 0.5 -> first max
    assert merged.probability[0] == pytest.approx(0.6)


def test_training_loop_with_a_tiny_model() -> None:
    """End to end on CPU with a tiny random BERT (no download): every reply predicted once, early stopping, retrain."""
    pytest.importorskip("torch", reason="torch absent (installé seulement sur Colab)")
    transformers = pytest.importorskip("transformers")
    from tokenizers import Tokenizer, models, pre_tokenizers, trainers

    from stagepilot_ml.dataset import load_synthetic, text_of
    from stagepilot_ml.finetune import cross_validate

    synthetic = load_synthetic()
    texts = [text_of(r) for r in synthetic]
    raw = Tokenizer(models.WordLevel(unk_token="[UNK]"))
    raw.pre_tokenizer = pre_tokenizers.Whitespace()
    raw.train_from_iterator(texts, trainers.WordLevelTrainer(special_tokens=["[PAD]", "[UNK]", "[CLS]", "[SEP]"]))
    tokenizer = transformers.PreTrainedTokenizerFast(tokenizer_object=raw, pad_token="[PAD]", unk_token="[UNK]")
    bert = transformers.BertConfig(
        vocab_size=tokenizer.vocab_size,
        hidden_size=16,
        num_hidden_layers=2,
        num_attention_heads=2,
        intermediate_size=32,
        num_labels=len(LABELS),
    )
    real = [{"id": f"r{i}", "text": text_of(r), "label": r["label"]} for i, r in enumerate(synthetic[::10])]
    folds = {r["id"]: i % 5 for i, r in enumerate(real)}
    config = FinetuneConfig(model_name="tiny", max_epochs=2, patience=1, frozen_layers=1, learning_rate=1e-3)
    result = cross_validate(
        real,
        synthetic[1::10],
        folds,
        config,
        "cpu",
        42,
        load_model=lambda: transformers.BertForSequenceClassification(bert),
        load_tokenizer=lambda: tokenizer,
    )
    assert sorted(result.ids) == sorted(folds)
    assert all(1 <= e <= 2 for e in result.best_epochs)
    assert all(abs(sum(p) - 1) < 1e-4 for p in result.probabilities)
