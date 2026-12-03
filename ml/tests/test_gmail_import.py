"""Gmail blocks -> rows (made-up messages)."""

from stagepilot_ml.gmail_import import blocks_to_rows, clean_text, fix_mojibake, iso_date, stable_id


def test_ids_are_stable_and_do_not_reveal_the_gmail_id() -> None:
    assert stable_id("g_", "18f0abc") == stable_id("g_", "18f0abc")
    assert "18f0abc" not in stable_id("g_", "18f0abc")


def test_rows_are_deduplicated_and_cleaned() -> None:
    block = {
        "gmail_id": "x1",
        "thread_id": "t1",
        "subject": "Re: Stage",
        "body": "﻿Bonjour,  \nMerci￼",
        "date": "Tue, 13 Oct 2026 10:00:00 +0200",
        "from_domain": "Fictive.TEST",
        "company_email": "",
    }
    rows = blocks_to_rows([block, dict(block)])
    assert len(rows) == 1
    assert rows[0]["body"] == "Bonjour,\nMerci"
    assert rows[0]["date"] == "2026-10-13"
    assert rows[0]["from_domain"] == "fictive.test"


def test_dates_in_iso_or_email_format() -> None:
    assert iso_date("2026-10-13T08:00:00Z") == "2026-10-13"
    assert iso_date("Tue, 13 Oct 2026 10:00:00 +0200") == "2026-10-13"


def test_mojibake_is_repaired() -> None:
    assert (
        fix_mojibake("Nous avons bien reÃ§u votre rÃ©ponse, Ã  bientÃ´t")
        == "Nous avons bien reçu votre réponse, à bientôt"
    )
    assert clean_text("dÃ©jÃ  vu") == "déjà vu"


def test_correct_text_is_left_alone() -> None:
    assert fix_mojibake("Déjà reçu, à bientôt") == "Déjà reçu, à bientôt"


def test_blocks_without_thread_are_not_merged() -> None:
    blocks = [{"gmail_id": "a", "body": "x"}, {"gmail_id": "b", "body": "y"}]
    rows = blocks_to_rows(blocks)
    assert rows[0]["thread"] != rows[1]["thread"]


def test_guillemets_mojibake() -> None:
    assert fix_mojibake("Il a dit Â«ouiÂ»") == "Il a dit «oui»"
