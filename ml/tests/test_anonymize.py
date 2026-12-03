"""Anonymisation. Every name, company and address here is made up."""

import pytest

from stagepilot_ml.anonymize import (
    KnownEntities,
    anonymize_text,
    find_leaks,
    fold,
    replace_patterns,
    replace_terms,
)


@pytest.fixture
def entities() -> KnownEntities:
    known = KnownEntities(companies={"Fictivia Conseil", "Zorglub"}, persons={"Gaëlle Tartempion"})
    known.add_student("Jean-Eudes Lambdart")
    known.add_domain("rh@fictivia.test")
    known.add_domain("x@gmail.com")
    return known


def test_fold_ignores_case_accents_and_curly_apostrophes() -> None:
    assert fold("Société d’Études") == "societe d'etudes"


def test_provider_domains_are_not_companies(entities: KnownEntities) -> None:
    assert "fictivia" in entities.companies
    assert "gmail" not in entities.companies


@pytest.mark.parametrize(
    ("text", "expected"),
    [
        ("Écrivez à rh.stage@fictivia.test demain", "Écrivez à <EMAIL> demain"),
        ("Voir https://www.fictivia.test/jobs?id=3 svp", "Voir <URL> svp"),
        ("Appelez le 03 85 12 34 56 ou +33 6 12 34 56 78", "Appelez le <TEL> ou <TEL>"),
        ("Mobile: + 33 (0)749 12 34 56", "Mobile: <TEL>"),
        ("Siège : 12 bis rue des Lilas, 71100 Villefictive", "Siège : <ADRESSE>, <LIEU>"),
        ("SIRET 123 456 789 00012, TVA FR12345678901", "SIRET <NUMERO>, TVA <NUMERO>"),
        ("B.P. 10022", "<ADRESSE>"),
    ],
)
def test_patterns(text: str, expected: str) -> None:
    assert replace_patterns(text) == expected


def test_known_terms_whatever_the_case_and_accents(entities: KnownEntities) -> None:
    text = "Merci de votre intérêt pour FICTIVIA CONSEIL. gaelle tartempion, Zorglub"
    assert replace_terms(text, entities) == "Merci de votre intérêt pour <ENTREPRISE>. <PERSONNE>, <ENTREPRISE>"


def test_student_name_and_its_parts(entities: KnownEntities) -> None:
    assert replace_terms("Bonjour Jean-Eudes, cher M. Lambdart", entities) == "Bonjour <ETUDIANT>, cher M. <ETUDIANT>"


def test_a_term_inside_a_word_is_kept(entities: KnownEntities) -> None:
    assert replace_terms("zorglubesque", entities) == "zorglubesque"


def test_email_is_replaced_whole_before_its_domain(entities: KnownEntities) -> None:
    assert anonymize_text("Contact : paul.durand@fictivia.test", entities, use_ner=False) == "Contact : <EMAIL>"


def test_leaks_are_found_without_showing_the_text(entities: KnownEntities) -> None:
    rows = [
        {"id": "ok", "subject": "Re: <ETUDIANT>", "text": "Merci, <PERSONNE>"},
        {"id": "bad", "subject": "", "text": "Signé Zorglub, zorglub@fictivia.test"},
    ]
    kinds = {(leak.row_id, leak.kind) for leak in find_leaks(rows, entities)}
    assert ("bad", "email") in kinds
    assert ("bad", "entreprise") in kinds
    assert not any(row_id == "ok" for row_id, _ in kinds)


def test_decomposed_accents_do_not_escape_the_dictionary() -> None:
    import unicodedata

    known = KnownEntities(companies={"Société Fictive"})
    text = unicodedata.normalize("NFD", "Merci de la Société Fictive")
    assert replace_terms(text, known) == "Merci de la <ENTREPRISE>"


def test_a_ligature_does_not_shift_the_replacement() -> None:
    known = KnownEntities(companies={"Zorglub"})
    assert replace_terms("Straße ﬁnale chez Zorglub.", known) == "Straße ﬁnale chez <ENTREPRISE>."


@pytest.mark.parametrize(
    "text", ["Nous avons 1 place de stage disponible, merci", "Il reste 2 cours de PHP cette semaine"]
)
def test_ordinary_sentences_are_not_addresses(text: str) -> None:
    assert replace_patterns(text) == text


def test_a_contact_surname_alone_is_removed() -> None:
    known = KnownEntities()
    known.add_person("Gaëlle Tartempion")
    assert replace_terms("Bonjour Mme Tartempion", known) == "Bonjour Mme <PERSONNE>"


@pytest.mark.parametrize(
    ("text", "expected"),
    [
        ("@ : charline.<mailto:<EMAIL>>", "@ : <EMAIL><mailto:<EMAIL>>"),
        ("Écrire à prenom.nom [at] fictivia [dot] fr", "Écrire à <EMAIL>"),
        ("Voir fictivia.be ou zorglub.dev", "Voir <URL> ou <URL>"),
        ("Tél. +32 2 123 45 67 / +41 (0)21 345 67 89", "Tél. <TEL> / <TEL>"),
        ("Tél. 03/85/12/34/56", "Tél. <TEL>"),
        ("Atelier : 34T chemin des Vignes", "Atelier : <ADRESSE>"),
        ("71100 Villefictive\nCordialement", "<LIEU>\nCordialement"),
    ],
)
def test_formats_found_by_the_manual_review(text: str, expected: str) -> None:
    assert replace_patterns(text) == expected
