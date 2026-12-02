"""The rules that existed before machine learning, used as the reference to beat.

- automatic reply: regex on the subject, copied from StagePilot (IncomingMessage::looksAutomatic). StagePilot also
  reads headers (Auto-Submitted, X-Autoreply...), which the 2026 extraction did not keep: the rules are evaluated on
  the subject only, a slight disadvantage, said in the report;
- refusal: regex on the text, copied from the 2026 prototype (stage-bts, refus.py), on lower-case text without accents;
- anything else: "autre" (the rules cannot recognise an interview or an interest).

The refusal regex is copied as it was, faults included: "suite (favorable|positive) a votre" also matches a
positive reply ("nous donnons une suite favorable à votre candidature"). It is the reference as it really ran.
"""

import re
import unicodedata
from typing import Final

AUTO_SUBJECT: Final = re.compile(
    r"r[ée]ponse automatique|automatic reply|auto.?reply|out of office|absen|accus[ée] de r[ée]ception|"
    r"message automatique|cong[ée]s|vacances|ne pas r[ée]pondre|do not reply|no.?reply",
    re.IGNORECASE,
)

REFUSAL: Final = re.compile(
    r"malheureusement|ne (prenons|prends|prendrons|prenderons) (pas|personne|aucun)|"
    r"pas (en mesure|la possibilite|possible|de stagiaire|de stage|de place|de poste|d.ouverture|de besoin|besoin)|"
    r"ne (pouvons|pourrons|pourrions|peux|pourrai) pas|ne (sommes|suis) pas en mesure|"
    r"(ne pas|pas) donner (une )?suite|suite (favorable|positive) a votre|ne recrut|"
    r"au regret|regrettons|declin|defavorable|reponse negative|ne correspond pas|"
    r"ne cherchons pas|n.accueill(ons|e) pas|pas d.accueil|complet pour|ne prenons plus|non je ne|"
    r"\bnon\b,? (desole|merci|nous|je)"
)


def normalize(text: str) -> str:
    """Lower case, no accents, single spaces (as in the prototype)."""
    decomposed = unicodedata.normalize("NFD", text.lower())
    return " ".join("".join(c for c in decomposed if unicodedata.category(c) != "Mn").split())


def predict(subject: str, text: str) -> str:
    if AUTO_SUBJECT.search(subject):
        return "auto_reply"
    if REFUSAL.search(normalize(text)):
        return "refus"
    return "autre"
