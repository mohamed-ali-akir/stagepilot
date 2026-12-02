"""Showing examples in a notebook without publishing real text.

The text of a real reply is shown only when the environment variable SHOW_REAL_TEXT=1 is set (to look at errors on
one's own computer). The committed notebooks are executed without it: they show the identifiers, the labels and the
synthetic examples only.
"""

import os
from collections.abc import Sequence

from stagepilot_ml.io import Row

MASK = "[texte réel masqué : SHOW_REAL_TEXT=1 pour l'afficher en local]"


def real_text_allowed() -> bool:
    return os.environ.get("SHOW_REAL_TEXT") == "1"


def visible_text(row: Row, width: int = 300) -> str:
    if row.get("source") == "synthetic" or real_text_allowed():
        text = " ".join(f"{row.get('subject', '')} | {row.get('text', '')}".split())
        return text[:width] + ("…" if len(text) > width else "")
    return MASK


def show_examples(rows: Sequence[Row], columns: Sequence[str] = ("id", "label")) -> list[dict[str, str]]:
    """Rows ready for a table (pandas.DataFrame(show_examples(...)))."""
    return [{**{c: str(r.get(c, "")) for c in columns}, "texte": visible_text(r)} for r in rows]
