"""Fine-tuning of CamemBERT (or any encoder of Hugging Face Transformers) for the 5 classes, with the protections
needed on a small dataset:

- class weights in the loss (rare classes count more);
- frozen layers: the embeddings and the lower layers of the encoder keep what they learnt on French text, only the
  upper layers and the classification head move (fewer parameters to fit on a few hundred examples);
- weight decay and a short warm-up of the learning rate;
- early stopping on the macro-F1 of the validation fold, keeping the best epoch;
- several random seeds: the score of a fine-tuned model moves from one seed to another, the mean and the spread
  are reported.

A plain PyTorch loop is used rather than the Trainer of Transformers: every step is visible (and explainable), and it
does not depend on the Trainer's arguments, which change between versions. torch and transformers are imported only
here: the rest of the package does not need them. Meant to run on a GPU (Google Colab); see notebooks/02_camembert.
"""

import copy
import time
from collections.abc import Callable, Sequence
from dataclasses import dataclass, field
from typing import Any

import numpy as np

from stagepilot_ml.config import LABELS, SEED
from stagepilot_ml.dataset import N_FOLDS, fold_roles, text_of
from stagepilot_ml.evaluate import report
from stagepilot_ml.io import Row


@dataclass(frozen=True)
class FinetuneConfig:
    model_name: str = "almanach/camembert-base"  # CamemBERT on the Hugging Face hub (formerly "camembert-base")
    # commit of that model on the hub (read on https://huggingface.co/api/models/almanach/camembert-base, "sha"):
    # the weights and the tokenizer stay the ones the scores were measured with, even if the repository changes
    model_revision: str = "a75967561c78f2aa81cc41045378d3b4ee25af9e"
    max_length: int = 256  # tokens; a reply is about 70 words, the signature is cut first when it is longer
    learning_rate: float = 2e-5
    batch_size: int = 16
    max_epochs: int = 10
    patience: int = 2  # epochs without progress on the validation fold before stopping
    weight_decay: float = 0.01
    warmup_ratio: float = 0.1
    frozen_layers: int = 6  # of the 12 layers of camembert-base; 0 = everything is trained
    seeds: tuple[int, ...] = (SEED, SEED + 1, SEED + 2)


def class_weights(labels: Sequence[str]) -> list[float]:
    """Balanced weights, as in scikit-learn: n / (classes x count of the class); 1.0 for an absent class."""
    counts = {label: labels.count(label) for label in LABELS}
    total = len(labels)
    return [total / (len(LABELS) * counts[label]) if counts[label] else 1.0 for label in LABELS]


def freeze(model: Any, layers: int) -> int:
    """Freezes the embeddings and the `layers` lowest layers of the encoder. Returns the number of trainable
    parameters left."""
    base = model.base_model
    if layers > 0:
        for parameter in base.embeddings.parameters():
            parameter.requires_grad = False
        for layer in base.encoder.layer[:layers]:
            for parameter in layer.parameters():
                parameter.requires_grad = False
    return int(sum(p.numel() for p in model.parameters() if p.requires_grad))


@dataclass
class Epoch:
    epoch: int
    train_loss: float
    val_loss: float
    val_macro_f1: float


@dataclass
class TrainedModel:
    model: Any
    tokenizer: Any
    history: list[Epoch] = field(default_factory=list)
    best_epoch: int = 0
    seconds: float = 0.0


def _text(row: Row) -> str:
    # rows of the Colab bundle already hold the full text; dataset rows hold subject and text apart
    return str(row["text"]) if "subject" not in row else text_of(row)


def _encode(tokenizer: Any, rows: Sequence[Row], config: FinetuneConfig) -> Any:
    return tokenizer(
        [_text(r) for r in rows], truncation=True, max_length=config.max_length, padding=True, return_tensors="pt"
    )


def predict_proba(trained: TrainedModel, rows: Sequence[Row], config: FinetuneConfig, device: str) -> np.ndarray:
    import torch

    trained.model.eval()
    chunks = []
    with torch.no_grad():
        for start in range(0, len(rows), config.batch_size * 2):
            batch = _encode(trained.tokenizer, rows[start : start + config.batch_size * 2], config).to(device)
            chunks.append(torch.softmax(trained.model(**batch).logits, dim=-1).cpu().numpy())
    return np.concatenate(chunks) if chunks else np.zeros((0, len(LABELS)))


def train(
    train_rows: Sequence[Row],
    val_rows: Sequence[Row],
    config: FinetuneConfig,
    seed: int,
    device: str,
    load_model: Callable[[], Any] | None = None,
    load_tokenizer: Callable[[], Any] | None = None,
    epochs: int | None = None,
) -> TrainedModel:
    """Trains on train_rows.

    - with validation rows and no `epochs`: early stopping on the macro-F1 of val_rows, the best epoch is kept
      (ties go to the later epoch, the more trained one);
    - with `epochs` (or no validation rows): exactly that many epochs (config.max_epochs by default), no validation.
    """
    import torch
    from transformers import (
        AutoModelForSequenceClassification,
        AutoTokenizer,
        get_linear_schedule_with_warmup,
        set_seed,
    )

    set_seed(seed)
    tokenizer = (
        load_tokenizer()
        if load_tokenizer
        else AutoTokenizer.from_pretrained(config.model_name, revision=config.model_revision)
    )
    model = (
        load_model()
        if load_model
        else AutoModelForSequenceClassification.from_pretrained(
            config.model_name, revision=config.model_revision, num_labels=len(LABELS)
        )
    )
    freeze(model, config.frozen_layers)
    model.to(device)

    index = {label: i for i, label in enumerate(LABELS)}
    encoded = _encode(tokenizer, train_rows, config)
    targets = torch.tensor([index[r["label"]] for r in train_rows])
    dataset = torch.utils.data.TensorDataset(encoded["input_ids"], encoded["attention_mask"], targets)
    generator = torch.Generator().manual_seed(seed)
    loader = torch.utils.data.DataLoader(dataset, batch_size=config.batch_size, shuffle=True, generator=generator)

    weights = torch.tensor(class_weights([r["label"] for r in train_rows]), dtype=torch.float, device=device)
    loss_function = torch.nn.CrossEntropyLoss(weight=weights)
    # as in the usual BERT recipe: no weight decay on biases and LayerNorm weights
    decay: list[Any] = []
    no_decay: list[Any] = []
    for name, parameter in model.named_parameters():
        if parameter.requires_grad:
            (no_decay if "bias" in name or "LayerNorm.weight" in name else decay).append(parameter)
    optimizer = torch.optim.AdamW(
        [{"params": decay, "weight_decay": config.weight_decay}, {"params": no_decay, "weight_decay": 0.0}],
        lr=config.learning_rate,
    )
    validate = bool(val_rows) and epochs is None
    max_epochs = epochs or config.max_epochs
    steps = len(loader) * max_epochs
    scheduler = get_linear_schedule_with_warmup(optimizer, int(config.warmup_ratio * steps), steps)

    trained = TrainedModel(model, tokenizer)
    best_state, best_score, waited, best_epoch = None, -1.0, 0, 0
    started = time.perf_counter()
    for epoch in range(1, max_epochs + 1):
        model.train()
        total = 0.0
        for input_ids, attention_mask, labels in loader:
            optimizer.zero_grad()
            logits = model(input_ids=input_ids.to(device), attention_mask=attention_mask.to(device)).logits
            loss = loss_function(logits, labels.to(device))
            loss.backward()
            torch.nn.utils.clip_grad_norm_(model.parameters(), 1.0)
            optimizer.step()
            scheduler.step()
            total += loss.item() * len(labels)
        trained.best_epoch = epoch
        if not validate:
            trained.history.append(Epoch(epoch, total / len(train_rows), float("nan"), float("nan")))
            continue

        probabilities = predict_proba(trained, val_rows, config, device)
        val_truth = torch.tensor([index[r["label"]] for r in val_rows], device=device)
        # same weighted loss as the training one, so that both curves are on the same scale (the training loss is
        # measured with dropout on, the validation loss without: a small gap is expected)
        log_probs = torch.log(torch.tensor(probabilities, device=device).clamp_min(1e-9))
        val_loss = float(torch.nn.functional.nll_loss(log_probs, val_truth, weight=weights))
        predicted = [LABELS[i] for i in probabilities.argmax(axis=1)]
        score = report([r["label"] for r in val_rows], predicted)["macro_f1"]
        trained.history.append(Epoch(epoch, total / len(train_rows), val_loss, score))
        if score >= best_score:
            best_state, best_score, waited, best_epoch = copy.deepcopy(model.state_dict()), score, 0, epoch
        else:
            waited += 1
            if waited >= config.patience:
                break
    if validate and best_state is not None:
        model.load_state_dict(best_state)
        trained.best_epoch = best_epoch
    trained.seconds = time.perf_counter() - started
    return trained


@dataclass
class SeedResult:
    seed: int
    ids: list[str] = field(default_factory=list)
    truth: list[str] = field(default_factory=list)
    predicted: list[str] = field(default_factory=list)
    probability: list[float] = field(default_factory=list)
    probabilities: list[list[float]] = field(default_factory=list)  # all classes, order of LABELS
    histories: list[list[Epoch]] = field(default_factory=list)
    best_epochs: list[int] = field(default_factory=list)
    seconds: float = 0.0


def cross_validate(
    real: Sequence[Row],
    synthetic: Sequence[Row],
    folds: dict[str, int],
    config: FinetuneConfig,
    device: str,
    seed: int,
    load_model: Callable[[], Any] | None = None,
    load_tokenizer: Callable[[], Any] | None = None,
) -> SeedResult:
    """Same protocol as the baseline: test = fold k, validation = fold k+1, training = the other real folds + the
    synthetic replies. As for the baseline (where C is chosen on the validation fold, then the model retrained on
    training + validation), the validation fold chooses the number of epochs (early stopping), then the model is
    retrained from scratch on training + validation for that many epochs. Every real reply is predicted once."""
    result = SeedResult(seed)
    for fold in range(N_FOLDS):
        test_fold, val_fold = fold_roles(fold)
        test = [r for r in real if folds[r["id"]] == test_fold]
        val = [r for r in real if folds[r["id"]] == val_fold]
        train_rows = list(synthetic) + [r for r in real if folds[r["id"]] not in (test_fold, val_fold)]
        if not test:
            continue
        chosen = train(train_rows, val, config, seed, device, load_model, load_tokenizer)
        final = train(train_rows + val, [], config, seed, device, load_model, load_tokenizer, epochs=chosen.best_epoch)
        probabilities = predict_proba(final, test, config, device)
        for row, probs in zip(test, probabilities, strict=True):
            best = int(np.argmax(probs))
            result.ids.append(str(row["id"]))
            result.truth.append(str(row["label"]))
            result.predicted.append(LABELS[best])
            result.probability.append(float(probs[best]))
            result.probabilities.append([float(x) for x in probs])
        result.histories.append(chosen.history)
        result.best_epochs.append(chosen.best_epoch)
        result.seconds += chosen.seconds + final.seconds
    return result


def ensemble(results: Sequence[SeedResult]) -> SeedResult:
    """The seeds together: probabilities averaged reply by reply. One prediction per reply, used both for the gain
    and for the significance test (the same predictions for both)."""
    first = results[0]
    by_id = [{rid: probs for rid, probs in zip(r.ids, r.probabilities, strict=True)} for r in results]
    merged = SeedResult(seed=-1, ids=list(first.ids), truth=list(first.truth))
    for rid in first.ids:
        mean = np.mean([table[rid] for table in by_id], axis=0)
        best = int(np.argmax(mean))
        merged.predicted.append(LABELS[best])
        merged.probability.append(float(mean[best]))
        merged.probabilities.append([float(x) for x in mean])
    merged.seconds = sum(r.seconds for r in results)
    return merged


def seconds_per_reply(model: Any, tokenizer: Any, texts: Sequence[str], config: FinetuneConfig, device: str) -> float:
    """Time to classify one reply alone (as the production service would), after one warm-up call."""
    import torch

    model.to(device).eval()
    with torch.no_grad():
        model(
            **tokenizer(
                list(texts[:2]), truncation=True, max_length=config.max_length, padding=True, return_tensors="pt"
            ).to(device)
        )
        start = time.perf_counter()
        for text in texts:
            model(**tokenizer([text], truncation=True, max_length=config.max_length, return_tensors="pt").to(device))
    return (time.perf_counter() - start) / max(1, len(texts))
