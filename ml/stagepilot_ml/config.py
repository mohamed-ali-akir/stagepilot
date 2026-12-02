"""Shared constants: paths, labels and the random seed (the same everywhere, for reproducible results)."""

from pathlib import Path
from typing import Final

ML_DIR: Final = Path(__file__).resolve().parent.parent
DATA_DIR: Final = ML_DIR / "data"
RAW_DIR: Final = DATA_DIR / "raw"
ANONYMIZED_DIR: Final = DATA_DIR / "anonymized"
LABELS_DIR: Final = DATA_DIR / "labels"
SYNTHETIC_DIR: Final = DATA_DIR / "synthetic"
MODELS_DIR: Final = ML_DIR / "models"
REPORTS_DIR: Final = ML_DIR / "reports"

SEED: Final = 42

# Order used in every table and confusion matrix. Priority when a message mixes several cases: first one wins.
LABELS: Final[tuple[str, ...]] = ("entretien", "positive", "refus", "auto_reply", "autre")

# Folders that hold personal data or trained models: they must never be versioned (public repository).
PRIVATE_DIRS: Final[tuple[Path, ...]] = (RAW_DIR, ANONYMIZED_DIR, LABELS_DIR, MODELS_DIR)
