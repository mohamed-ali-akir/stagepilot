"""Turns the replies extracted from Gmail (raw/gmail_part*.txt, block format) into raw/gmail_2026.jsonl.

The extraction itself was done once, read-only, from the student's mailbox (search 2026, made with stage-bts):
see ml/docs/donnees.md. Everything stays in raw/, which is never versioned.

    python -m stagepilot_ml.gmail_import
"""

import hashlib
import sys
from email.utils import parsedate_to_datetime
from pathlib import Path
from typing import Final

from stagepilot_ml.config import RAW_DIR
from stagepilot_ml.io import Row, count_unfinished, parse_blocks, write_jsonl

INVISIBLE: Final = dict.fromkeys(map(ord, "﻿￼​‌‍⁠­"), None)


def stable_id(prefix: str, value: str) -> str:
    """Short id derived from the Gmail id: stable between runs, and the Gmail id itself is not kept."""
    return prefix + hashlib.sha256(value.encode()).hexdigest()[:12]


def iso_date(value: str) -> str:
    try:
        return parsedate_to_datetime(value).date().isoformat()
    except (TypeError, ValueError, IndexError):
        pass
    try:
        from datetime import datetime

        return datetime.fromisoformat(value.replace("Z", "+00:00")).date().isoformat()
    except ValueError:
        return value[:10]


# UTF-8 read as Windows-1252 ("rÃ©ponse" instead of "réponse"), seen in one real email. "à" becomes "Ã" + a
# non-breaking space, often turned into a plain space: that pair is repaired too.
MOJIBAKE: Final = {c.encode("utf-8").decode("cp1252", errors="replace"): c for c in "éèêëàâäîïôöùûüçÉÈÊÀÂÇœ’«»…–"}
MOJIBAKE["Ã  "] = "à "  # the no-break space became a space, next to the real space
MOJIBAKE["Ã "] = "à "


def fix_mojibake(text: str) -> str:
    if not any(mark in text for mark in ("Ã", "â€", "Å", "Â")):
        return text
    for broken, fixed in sorted(MOJIBAKE.items(), key=lambda item: -len(item[0])):
        text = text.replace(broken, fixed)
    return text


def clean_text(text: str) -> str:
    lines = [line.rstrip() for line in fix_mojibake(text.translate(INVISIBLE)).split("\n")]
    return "\n".join(lines).strip()


def blocks_to_rows(blocks: list[dict[str, str]]) -> list[Row]:
    rows: list[Row] = []
    seen: set[str] = set()
    for block in blocks:
        gmail_id = block.get("gmail_id", "")
        if not gmail_id or gmail_id in seen:
            continue
        seen.add(gmail_id)
        rows.append(
            {
                "id": stable_id("g_", gmail_id),
                # a block without thread is a thread of its own: never merged with unrelated messages
                "thread": stable_id("t_", block.get("thread_id") or gmail_id),
                "subject": clean_text(block.get("subject", "")),
                "body": clean_text(block.get("body", "")),
                "date": iso_date(block.get("date", "")),
                "from_domain": block.get("from_domain", "").lower(),
                "company_email": block.get("company_email", "").lower(),
                "origin": "gmail_2026",
            }
        )
    return rows


def main(raw_dir: Path = RAW_DIR) -> int:
    texts = [path.read_text("utf-8") for path in sorted(raw_dir.glob("gmail_part*.txt"))]
    unfinished = sum(count_unfinished(t, "=== MESSAGE ===") for t in texts)
    if unfinished:
        print(f"ERREUR : {unfinished} bloc(s) sans « === END === » : corriger les fichiers gmail_part*.txt")
        return 1
    blocks = [b for text in texts for b in parse_blocks(text, "=== MESSAGE ===")]
    rows = sorted(blocks_to_rows(blocks), key=lambda r: (r["date"], r["id"]))
    count = write_jsonl(raw_dir / "gmail_2026.jsonl", rows)
    print(f"{count} messages importés ({len(blocks)} blocs lus) -> raw/gmail_2026.jsonl")
    return 0


if __name__ == "__main__":
    sys.exit(main())
