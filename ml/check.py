"""Single verification command of the ML module: ruff (lint + format), mypy, pytest.

Works on Linux, macOS and Windows (no make needed): `python ml/check.py`.
Uses the virtual environment ml/.venv when it exists.
"""

import os
import subprocess
import sys
from pathlib import Path

ML_DIR = Path(__file__).resolve().parent


def venv_python() -> str:
    for candidate in (ML_DIR / ".venv" / "bin" / "python", ML_DIR / ".venv" / "Scripts" / "python.exe"):
        if candidate.exists():
            return str(candidate)
    return sys.executable


STEPS: list[list[str]] = [
    ["-m", "ruff", "check", "."],
    ["-m", "ruff", "format", "--check", "."],
    ["-m", "mypy"],
    ["-m", "pytest"],
]


def main() -> int:
    python = venv_python()
    for step in STEPS:
        print("$ python " + " ".join(step), flush=True)
        if subprocess.run([python, *step], cwd=ML_DIR, env=os.environ.copy(), check=False).returncode != 0:
            return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
