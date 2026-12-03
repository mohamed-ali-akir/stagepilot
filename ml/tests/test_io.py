"""Reading and writing the data files."""

from pathlib import Path

import pytest

from stagepilot_ml.io import parse_blocks, read_jsonl, write_jsonl


def test_jsonl_round_trip_keeps_accents(tmp_path: Path) -> None:
    path = tmp_path / "sub" / "rows.jsonl"
    rows = [{"id": "a", "text": "Réponse à l'étudiant"}, {"id": "b", "text": "ligne\nsuivante"}]
    assert write_jsonl(path, rows) == 2
    assert read_jsonl(path) == rows
    assert "Réponse" in path.read_text(encoding="utf-8")


def test_missing_file_reads_as_empty(tmp_path: Path) -> None:
    assert read_jsonl(tmp_path / "absent.jsonl") == []


def test_invalid_line_names_the_file_and_line(tmp_path: Path) -> None:
    path = tmp_path / "bad.jsonl"
    path.write_text('{"id": 1}\n{oops\n', encoding="utf-8")
    with pytest.raises(ValueError, match=r"bad\.jsonl:2"):
        read_jsonl(path)


def test_blocks_keep_the_body_as_written() -> None:
    text = (
        "intro ignorée\n=== EXEMPLE ===\nsubject: Re: Candidature\n--- body ---\nBonjour,\n\n"
        "subject: pas un en-tête\n=== END ===\n=== EXEMPLE ===\nsubject: Deux\n--- body ---\nCourt\n=== END ===\n"
    )
    blocks = parse_blocks(text, "=== EXEMPLE ===")
    assert blocks == [
        {"subject": "Re: Candidature", "body": "Bonjour,\n\nsubject: pas un en-tête"},
        {"subject": "Deux", "body": "Court"},
    ]


def test_unfinished_block_is_dropped() -> None:
    assert parse_blocks("=== EXEMPLE ===\nsubject: x\n--- body ---\ntexte", "=== EXEMPLE ===") == []


def test_unfinished_blocks_are_counted() -> None:
    from stagepilot_ml.io import count_unfinished

    text = "=== M ===\nbody\n--- body ---\nx\n=== M ===\n--- body ---\ny\n=== END ===\n"
    assert count_unfinished(text, "=== M ===") == 1


def test_write_leaves_no_temporary_file(tmp_path: Path) -> None:
    write_jsonl(tmp_path / "a.jsonl", [{"id": 1}])
    assert [p.name for p in tmp_path.iterdir()] == ["a.jsonl"]
