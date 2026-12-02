"""Anonymisation passes that need the spaCy French model (skipped, and said so, when it is missing).
Every name here is made up."""

import pytest

from stagepilot_ml.anonymize import KnownEntities, anonymize_text, is_suspect

pytest.importorskip("fr_core_news_md", reason="modèle spaCy absent : make install")


@pytest.fixture
def entities() -> KnownEntities:
    known = KnownEntities()
    known.add_student("Jean-Eudes Lambdart")
    return known


def test_full_pipeline_removes_unknown_names_but_keeps_ordinary_words(entities: KnownEntities) -> None:
    text = (
        "Bonjour Jean-Eudes,\nMalheureusement nous ne prenons pas de stagiaire.\n"
        "Bonne continuation.\nCordialement,\nBérangère KOWALCZYK\nResponsable RH"
    )
    result = anonymize_text(text, entities)
    assert "Bérangère" not in result and "KOWALCZYK" not in result and "Jean-Eudes" not in result
    assert "Malheureusement nous ne prenons pas de stagiaire." in result
    assert "Bonne continuation." in result


@pytest.mark.parametrize(
    ("word", "line"),
    [
        ("Rose", "Bonjour Rose,"),  # a dictionary word, but right after a greeting
        ("Martin", "Pierre Martin"),  # a dictionary word on a signature line
        ("ZORGLUB", "L'équipe e-ZORGLUB."),  # capitals after a hyphen
        ("Gwendoline", "Merci de votre envoi, Gwendoline vous recontactera bientôt."),  # in no dictionary
    ],
)
def test_suspect_names(word: str, line: str) -> None:
    assert is_suspect(word, line, line.index(word)) or any(
        is_suspect(part, line, line.index(part)) for part in line.replace(".", " ").split() if word in part
    )


@pytest.mark.parametrize(
    "sentence", ["C’est un geste simple.", "J’ai créé la société récemment.", "J'accuse réception."]
)
def test_elided_words_are_not_names(sentence: str, entities: KnownEntities) -> None:
    assert anonymize_text(sentence, entities) == sentence
