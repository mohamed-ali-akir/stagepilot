"""The foundations: labels and the privacy of the data folders (the repository is public)."""

import subprocess
from pathlib import Path

import pytest

from stagepilot_ml.config import DATA_DIR, LABELS, ML_DIR, PRIVATE_DIRS


def test_five_distinct_labels() -> None:
    assert len(LABELS) == 5
    assert len(set(LABELS)) == 5


def _git(*args: str, stdin: str | None = None) -> str:
    # core.excludesFile is emptied: only the repository's own .gitignore files count, as in the CI
    result = subprocess.run(
        ["git", "-c", "core.excludesFile=", "-c", "core.quotePath=false", *args],
        cwd=ML_DIR,
        input=stdin,
        capture_output=True,
        text=True,
        check=False,
    )
    if result.returncode not in (0, 1):
        pytest.fail(f"git {' '.join(args)} failed: {result.stderr}")
    return result.stdout


PROBES = ("replies.jsonl", "export.csv", "boite.xlsx", "modele.joblib", "sous-dossier/réponse ü.json")


@pytest.mark.parametrize("folder", PRIVATE_DIRS, ids=lambda p: Path(str(p)).name)
@pytest.mark.parametrize("probe", PROBES)
def test_private_folders_are_ignored_by_git(folder: Path, probe: str) -> None:
    path = folder / probe
    ignored = _git("check-ignore", "--no-index", "--stdin", "-z", stdin=f"{path}\0").split("\0")
    assert str(path) in ignored, f"{path} would be versioned"


def _tracked(folder: Path) -> list[str]:
    return [f for f in _git("ls-files", "-z", "--", str(folder)).split("\0") if f]


def test_git_answers() -> None:
    # guards the tests below: an empty answer must mean "nothing tracked", not "outside a repository"
    # (_git also fails the test when git itself fails, e.g. exit code 128)
    assert _git("rev-parse", "--is-inside-work-tree").strip() == "true"


def test_only_synthetic_data_and_docs_are_tracked() -> None:
    allowed_prefixes = ("data/synthetic/",)
    allowed_files = {
        "data/splits.json",
        "data/README.md",
        "data/raw/.gitkeep",
        "data/anonymized/.gitkeep",
        "data/labels/.gitkeep",
    }
    tracked = _tracked(DATA_DIR) + _tracked(ML_DIR / "models")
    unexpected = [f for f in tracked if f not in allowed_files and not f.startswith(allowed_prefixes)]
    unexpected = [f for f in unexpected if f != "models/.gitkeep"]
    assert unexpected == [], f"unexpected tracked data files: {unexpected}"
