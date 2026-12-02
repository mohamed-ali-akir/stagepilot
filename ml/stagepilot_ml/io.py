"""Reading and writing the data files: JSON Lines, and the plain-text block format used for hand-written data."""

import json
import os
from collections.abc import Iterable
from pathlib import Path
from typing import Any

Row = dict[str, Any]


def read_jsonl(path: Path) -> list[Row]:
    if not path.exists():
        return []
    rows: list[Row] = []
    with path.open(encoding="utf-8") as handle:
        for number, line in enumerate(handle, start=1):
            if line.strip():
                try:
                    rows.append(json.loads(line))
                except json.JSONDecodeError as error:
                    raise ValueError(f"{path}:{number}: ligne JSON invalide ({error.msg})") from error
    return rows


def write_jsonl(path: Path, rows: Iterable[Row]) -> int:
    """Written to a temporary file, then renamed: an interrupted write never leaves half a file."""
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_name(path.name + ".tmp")
    count = 0
    with temporary.open("w", encoding="utf-8", newline="\n") as handle:
        for row in rows:
            handle.write(json.dumps(row, ensure_ascii=False) + "\n")
            count += 1
    os.replace(temporary, path)
    return count


BODY_MARK = "--- body ---"
END_MARK = "=== END ==="


def count_unfinished(text: str, start_mark: str) -> int:
    """Blocks opened but never closed (they are dropped by parse_blocks): to be reported, not lost silently."""
    lines = [line.strip() for line in text.replace("\r\n", "\n").split("\n")]
    return lines.count(start_mark) - len(parse_blocks(text, start_mark))


def parse_blocks(text: str, start_mark: str) -> list[dict[str, str]]:
    """Parses blocks written by hand (or by an assistant) without JSON escaping:

        <start_mark>
        key: value
        --- body ---
        free text, kept as is
        === END ===

    The body is returned under the key "body". Text outside blocks is ignored.
    """
    blocks: list[dict[str, str]] = []
    current: dict[str, str] | None = None
    body: list[str] | None = None
    for line in text.replace("\r\n", "\n").split("\n"):
        stripped = line.strip()
        if stripped == start_mark:
            current, body = {}, None
        elif current is None:
            continue
        elif stripped == END_MARK:
            current["body"] = "\n".join(body or []).strip("\n")
            blocks.append(current)
            current, body = None, None
        elif body is not None:
            body.append(line.rstrip())
        elif stripped == BODY_MARK:
            body = []
        elif ":" in line:
            key, value = line.split(":", 1)
            current[key.strip()] = value.strip()
    return blocks
