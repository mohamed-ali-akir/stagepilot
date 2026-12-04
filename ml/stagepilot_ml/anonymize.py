"""Anonymisation of real replies, in four passes:

1. regular expressions (emails first, so that a whole address is seen before its domain is touched; URLs, phone
   numbers, street addresses, postcodes, SIREN/SIRET/VAT numbers), applied again after the dictionary;
2. a dictionary of entities we know (companies contacted, their contacts, the student, email domains);
3. spaCy named-entity recognition (French model), except entities made only of ordinary words;
4. unknown proper nouns: a capitalised word in no French dictionary, or a dictionary word on a short
   (signature-like) line or right after a greeting.

Then a leak check looks for anything that should have disappeared. Usage:

    python -m stagepilot_ml.anonymize            # raw/*.jsonl -> anonymized/replies.jsonl
    python -m stagepilot_ml.anonymize --check    # leak check only (exit code 1 if something leaks)
"""

import argparse
import re
import sys
import unicodedata
from collections import Counter
from collections.abc import Callable, Iterable
from dataclasses import dataclass, field
from functools import cache
from pathlib import Path
from typing import Final

from stagepilot_ml.config import ANONYMIZED_DIR, ML_DIR, RAW_DIR, SYNTHETIC_DIR
from stagepilot_ml.io import Row, read_jsonl, write_jsonl

PLACEHOLDERS: Final = (
    "<PERSONNE>",
    "<ETUDIANT>",
    "<ENTREPRISE>",
    "<EMAIL>",
    "<TEL>",
    "<URL>",
    "<LIEU>",
    "<ADRESSE>",
    "<NUMERO>",
)

EMAIL_RE: Final = re.compile(
    # local part bounded to 64 characters (the limit of the standard): no slow backtracking on a long word
    r"[\w.+-]{1,64}@[\w-]{1,63}(?:\.[\w-]{1,63})+"
    # written to fool robots: "prenom.nom [at] societe [dot] fr", "x (at) y.fr"
    r"|[\w.+-]{1,64}\s?[\[(]\s?(?:at|arobase)\s?[\])]\s?[\w-]+(?:\s?[\[(]\s?(?:dot|point)\s?[\])]\s?[\w-]+|\.[\w-]+)+",
    re.UNICODE | re.IGNORECASE,
)
URL_RE: Final = re.compile(
    r"\b(?:https?://|www\.)[^\s<>\"')\]]+"
    # bare domain: at most 7 labels of at most 63 characters (DNS limit), so that "a.a.a.a…" stays fast
    r"|\b[a-z0-9-]{1,63}(?:\.[a-z0-9-]{1,63}){0,6}\.(?:fr|com|net|org|eu|io|info|biz|pro|tech|bzh|be|ch|lu|de|uk|it|es|nl|ca|co|dev|app|ai|me|cloud|digital|agency|studio|xyz|online|site|re)\b(?:/[^\s<>\"')\]]*)?",
    re.IGNORECASE,
)
PHONE_RE: Final = re.compile(
    r"(?<![\d+])(?:(?:\+\s?|00)33[\s./-]*(?:\(0\)[\s./-]*)?|0)[1-9](?:[\s./-]*\d{2}){4}(?!\d)"
    # other countries: +32 2 123 45 67, +41 (0)21 345 67 89
    r"|(?<![\d+])(?:\+\s?|00)(?!33)\d{2,3}[\s./-]*(?:\(0\)[\s./-]*)?\d{1,4}(?:[\s./-]*\d{2,4}){2,4}(?!\d)"
)
ADDRESS_RE: Final = re.compile(
    # number (12, 12 bis, 34T), street type, then a street name that starts with a capital: "1 place de stage" and
    # "2 cours de PHP" are not addresses ("cours" is left out, too ambiguous)
    r"\b\d{1,4}(?:\s?(?i:bis|ter)|[A-Z])?,?\s+"
    r"(?i:rue|avenue|av\.|boulevard|bd\.?|place|chemin|route|allée|allee|impasse|quai|zone|za|zi|zac|parc|"
    r"lotissement|lieu-dit|esplanade|square)\s+"
    r"(?:(?i:de\s+la|de\s+l'|de|du|des|d')\s*)?[A-ZÉÈÀÂÎÔÛÇ][^\n,;]*"
)
POSTCODE_CITY_RE: Final = re.compile(
    # on one line only: "71100 Ville\nCordialement" must not swallow the next line
    r"\b\d{2} ?\d{3}[ \t]+[A-ZÉÈÀÂÎÔÛÇ][\w'’-]*(?:[ \t-]+(?:[a-zé]{1,4}[ \t-]+)?[A-ZÉÈÀÂÎÔÛÇ][\w'’-]*)*"
)
POSTCODE_RE: Final = re.compile(r"(?<![\d.])\b\d{5}\b(?![\d.])")
POSTBOX_RE: Final = re.compile(r"\b(?:B\.?\s?P\.?|CS|BP)\s?\d{2,6}\b")
VAT_RE: Final = re.compile(r"\bFR\s?\d{2}\s?\d{3}\s?\d{3}\s?\d{3}\b")
NUMBER_RE: Final = re.compile(r"\b\d{3}\s?\d{3}\s?\d{3}(?:\s?\d{5})?\b|\b\d{7,}\b")
# what is left of an address once its domain was replaced: "jean.dupont@<ENTREPRISE>.fr"
EMAIL_REST_RE: Final = re.compile(r"[\w.+-]{1,64}@<[A-Z]+>(?:\.[\w-]+)*|[\w.+-]{1,64}(?=<mailto:)")

# Capitalised words that spaCy sometimes takes for people, organisations or places in emails.
NER_STOPWORDS: Final = frozenset(
    {
        "bonjour",
        "bonsoir",
        "madame",
        "monsieur",
        "cordialement",
        "bien cordialement",
        "merci",
        "salutations",
        "bts",
        "sio",
        "slam",
        "stage",
        "candidature",
        "cv",
        "re",
        "tr",
        "objet",
        "envoyé",
        "lundi",
        "mardi",
        "mercredi",
        "jeudi",
        "vendredi",
        "samedi",
        "dimanche",
        "teams",
        "zoom",
        "visio",
        "linkedin",
        "gmail",
        "outlook",
        "rh",
        "dsi",
        "pdf",
    }
)

# Email providers: their name says nothing about the company and must not become a dictionary entry.
PROVIDERS: Final = frozenset(
    {
        "gmail",
        "googlemail",
        "hotmail",
        "outlook",
        "live",
        "orange",
        "wanadoo",
        "free",
        "yahoo",
        "laposte",
        "sfr",
        "neuf",
        "icloud",
        "aol",
        "bbox",
        "protonmail",
        "proton",
    }
)


def fold(text: str) -> str:
    """Lower case without accents: "Société" and "societe" are the same word for the dictionary."""
    decomposed = unicodedata.normalize("NFD", text.casefold().replace("’", "'"))
    return "".join(c for c in decomposed if unicodedata.category(c) != "Mn")


@dataclass
class KnownEntities:
    """Names we know must disappear. Built from the student's own files, stored in raw/ (never versioned)."""

    companies: set[str] = field(default_factory=set)
    persons: set[str] = field(default_factory=set)
    student: set[str] = field(default_factory=set)

    def add_domain(self, email_or_domain: str) -> None:
        domain = email_or_domain.rsplit("@", 1)[-1].lower()
        for part in domain.split(".")[:-1]:
            if len(part) >= 4 and part not in PROVIDERS and not part.isdigit():
                self.companies.add(part)

    def add_person(self, full_name: str) -> None:
        """A contact: the full name and each part, so that "Mme Tartempion" alone is found too."""
        self.persons.add(full_name)
        for piece in [*full_name.split(), *re.split(r"[\s-]+", full_name)]:
            if len(piece) >= 3:
                self.persons.add(piece)

    def add_student(self, full_name: str) -> None:
        self.student.add(full_name)
        # "Jean-Eudes Lambdart": the hyphenated first name as a whole, then each part
        for piece in [*full_name.split(), *re.split(r"[\s-]+", full_name)]:
            if len(piece) >= 3:
                self.student.add(piece)

    def terms(self) -> list[tuple[str, str]]:
        """(term, placeholder), the longest first so that "Ville de X" wins over "X"."""
        pairs = (
            [(t, "<ETUDIANT>") for t in self.student]
            + [(t, "<PERSONNE>") for t in self.persons]
            + [(t, "<ENTREPRISE>") for t in self.companies]
        )
        kept = [(t.strip(), p) for t, p in pairs if len(t.strip()) >= 3]
        return sorted(set(kept), key=lambda pair: -len(pair[0]))


def _term_pattern(term: str) -> str:
    # accent-insensitive and case-insensitive match of a term, on word boundaries, spaces and hyphens interchangeable
    parts = re.split(r"[\s-]+", fold(term))
    return r"(?<!\w)" + r"[\s-]+".join(re.escape(p) for p in parts if p) + r"(?!\w)"


def replace_terms(text: str, entities: KnownEntities) -> str:
    """Replaces known terms. Matching is done on a folded copy, replacement on the original text."""
    text = unicodedata.normalize("NFC", text)
    folded = fold(text)
    if len(folded) != len(text):
        # folding changed the length (ß, ligatures): fold character by character, keeping one character for one
        folded = "".join(f[0] if (f := fold(c)) else c for c in text)
    spans: list[tuple[int, int, str]] = []
    taken = [False] * len(text)
    for term, placeholder in entities.terms():
        for match in re.finditer(_term_pattern(term), folded):
            start, end = match.span()
            if not any(taken[start:end]):
                spans.append((start, end, placeholder))
                for i in range(start, end):
                    taken[i] = True
    for start, end, placeholder in sorted(spans, reverse=True):
        text = text[:start] + placeholder + text[end:]
    return text


def replace_patterns(text: str) -> str:
    text = EMAIL_RE.sub("<EMAIL>", text)
    text = EMAIL_REST_RE.sub("<EMAIL>", text)
    text = URL_RE.sub("<URL>", text)
    text = PHONE_RE.sub("<TEL>", text)
    text = VAT_RE.sub("<NUMERO>", text)
    text = NUMBER_RE.sub("<NUMERO>", text)  # before postcodes: the last 5 digits of a SIRET are not a postcode
    text = ADDRESS_RE.sub("<ADRESSE>", text)
    text = POSTBOX_RE.sub("<ADRESSE>", text)
    text = POSTCODE_CITY_RE.sub("<LIEU>", text)
    text = POSTCODE_RE.sub("<LIEU>", text)
    return text


NER_LABELS: Final = {"PER": "<PERSONNE>", "ORG": "<ENTREPRISE>", "LOC": "<LIEU>"}


@cache
def _nlp() -> Callable[[str], object]:
    import spacy  # imported lazily: the regex and dictionary passes (and --no-ner) do not need it

    return spacy.load("fr_core_news_md", disable=["lemmatizer"])


WORD_RE: Final = re.compile(r"[^\W\d_]+(?:[-'’][^\W\d_]+)*")


@cache
def common_vocabulary() -> frozenset[str]:
    """Everyday words of this kind of email (from the synthetic texts, which hold no real name) and French stop
    words. A named entity made only of these words is a false alarm of spaCy ("Bonne continuation")."""
    from spacy.lang.fr.stop_words import STOP_WORDS

    from stagepilot_ml.config import SYNTHETIC_DIR

    words = {fold(w) for w in STOP_WORDS} | NER_STOPWORDS
    for row in read_jsonl(SYNTHETIC_DIR / "replies.jsonl"):
        words.update(fold(w) for w in WORD_RE.findall(f"{row['subject']} {row['text']}"))
    return frozenset(words)


@cache
def lexicon() -> frozenset[str]:
    """About 280,000 French word forms, from the tables of the spaCy lemmatizer (no extra download)."""
    lookups = _nlp().get_pipe("lemmatizer").lookups  # type: ignore[attr-defined]
    words: set[str] = set()
    for name in ("lemma_index", "lemma_exc"):
        for value in lookups.get_table(name).values():
            if isinstance(value, dict):
                for key, forms in value.items():
                    words.add(key)
                    if isinstance(forms, list):
                        words.update(forms)
            elif isinstance(value, list):
                words.update(value)
    return frozenset(fold(w) for w in words if isinstance(w, str))


# Product, tool and network names that are not personal data.
KNOWN_WORDS: Final = frozenset(
    {
        "laravel",
        "php",
        "python",
        "java",
        "javascript",
        "symfony",
        "wordpress",
        "prestashop",
        "woocommerce",
        "facebook",
        "linkedin",
        "instagram",
        "youtube",
        "twitter",
        "google",
        "microsoft",
        "windows",
        "linux",
        "mac",
        "apple",
        "android",
        "ios",
        "france",
        "europe",
        "ok",
        "mailinblack",
        "protect",
        "seo",
        "erp",
        "crm",
        "sas",
        "sarl",
        "sasu",
        "eurl",
        "rcs",
        "siret",
        "siren",
        "tva",
        "ape",
        "cdi",
        "cdd",
        "pme",
        "esn",
        "ssii",
        "dsi",
        "rh",
        "it",
        "ia",
        "api",
        "sql",
        "web",
        "bts",
        "sio",
        "slam",
        "sisr",
        "cv",
        "pdf",
        "png",
        "jpg",
        "cid",
        "tel",
        "tél",
        "fax",
        "mail",
        "email",
        "site",
    }
)


ELISION_RE: Final = re.compile(r"^(?:[cdjlmnst]|qu|jusqu|lorsqu|puisqu)'", re.IGNORECASE)


def _bare(word: str) -> str:
    """Folded word without its elided article: "J’ai" -> "ai", "d'Europe" -> "europe"."""
    return ELISION_RE.sub("", fold(word))


def _is_everyday(word: str) -> bool:
    bare = _bare(word)
    return bare in common_vocabulary() or bare in KNOWN_WORDS or fold(word) in common_vocabulary()


def _ordinary_token(token: object) -> bool:
    """An everyday word, or a dictionary word that spaCy does not see as a proper noun ("Excusez", "Sachez")."""
    word = str(getattr(token, "text", ""))
    if not WORD_RE.fullmatch(word) or _is_everyday(word):
        return True
    return _bare(word) in lexicon() and getattr(token, "pos_", "") != "PROPN"


def replace_entities(text: str) -> str:
    """spaCy pass: named entities (unless made only of ordinary words) and unknown proper nouns (PROPN)."""
    doc = _nlp()(text)
    spans: list[tuple[int, int, str]] = []
    for ent in doc.ents:  # type: ignore[attr-defined]
        placeholder = NER_LABELS.get(ent.label_)
        value = ent.text.strip()
        if placeholder is None or "<" in value or ">" in value:
            continue
        if len(value) < 3 or not any(c.isupper() for c in value):
            continue
        if all(_ordinary_token(token) for token in ent):
            continue
        spans.append((ent.start_char, ent.end_char, placeholder))
    for token in doc:  # type: ignore[attr-defined]
        word = token.text
        if token.pos_ == "PROPN" and len(word) >= 3 and word[0].isupper() and not _is_everyday(word):
            start, end = token.idx, token.idx + len(word)
            if "<" not in text[max(0, start - 1) : end + 1] and not any(s <= start < e for s, e, _ in spans):
                spans.append((start, end, "<PERSONNE>"))
    for start, end, placeholder in sorted(spans, reverse=True):
        text = text[:start] + placeholder + text[end:]
    return text


GREETING_RE: Final = re.compile(r"\b(?:bonjour|bonsoir|salut|hello|cher|chère|madame|monsieur|mme|mr|m\.)\s+$", re.I)


def is_suspect(word: str, line: str, start: int) -> bool:
    """A word that looks like a proper noun nobody removed:
    - a part in capitals that is not an ordinary word ("KOWALCZYK", "e-ZORGLUB");
    - a capitalised word in no French dictionary ("Bérangère");
    - a capitalised dictionary word where names are expected: right after a greeting ("Bonjour Rose") or on a short,
      signature-like line ("Pierre Martin")."""
    parts = [p for p in re.split(r"[-'’]", word) if p]
    if any(len(p) >= 3 and p.isupper() and not _is_everyday(p) for p in parts):
        return True
    if len(word) < 3 or not word[0].isupper() or _is_everyday(word):
        return False
    if _bare(word) not in lexicon():
        return True
    short_line = len(WORD_RE.findall(line)) <= 4
    after_greeting = bool(GREETING_RE.search(line[:start]))
    return after_greeting or short_line


def replace_unknown_names(text: str) -> str:
    lines = []
    for line in text.split("\n"):
        spans = [m.span() for m in WORD_RE.finditer(line) if is_suspect(m.group(), line, m.start())]
        for start, end in reversed(spans):
            line = line[:start] + "<PERSONNE>" + line[end:]
        lines.append(line)
    return "\n".join(lines)


def anonymize_text(text: str, entities: KnownEntities, use_ner: bool = True) -> str:
    # composed accents ("é" as one character, not "e" + accent): the dictionary works on positions
    text = unicodedata.normalize("NFC", text)
    text = replace_patterns(text)  # first: a whole email address must be seen before its domain is replaced
    text = replace_terms(text, entities)
    text = replace_patterns(text)  # again, for what the dictionary uncovered ("x@<ENTREPRISE>.fr")
    if use_ner:
        text = replace_entities(text)
        text = replace_unknown_names(text)
    return re.sub(r"(<[A-Z]+>)(?:[\s,.-]*\1)+", r"\1", text)  # "<PERSONNE> <PERSONNE>" -> "<PERSONNE>"


@dataclass(frozen=True)
class Leak:
    row_id: str
    kind: str


def suspects(rows: Iterable[Row], allowed: set[str]) -> list[tuple[str, str]]:
    """(row id, word) for every word that still looks like an unknown proper noun after anonymisation.
    A human reviews them: real names are fixed, harmless words go to raw/allowlist.txt."""
    found: list[tuple[str, str]] = []
    for row in rows:
        for line in f"{row.get('subject', '')}\n{row.get('text', '')}".split("\n"):
            for match in WORD_RE.finditer(line):
                word = match.group()
                if fold(word) not in allowed and is_suspect(word, line, match.start()):
                    found.append((str(row["id"]), word))
    return found


def find_leaks(rows: Iterable[Row], entities: KnownEntities) -> list[Leak]:
    """Anything that should not be in anonymized data. Only ids and kinds are reported, never the text."""
    checks: list[tuple[str, re.Pattern[str]]] = [
        ("email", EMAIL_RE),
        ("email", EMAIL_REST_RE),
        ("url", URL_RE),
        ("telephone", PHONE_RE),
        ("numero", NUMBER_RE),
    ]
    terms = [(placeholder.strip("<>").lower(), re.compile(_term_pattern(t))) for t, placeholder in entities.terms()]
    leaks: list[Leak] = []
    for row in rows:
        text = f"{row.get('subject', '')}\n{row.get('text', '')}"
        folded = fold(text)
        for kind, pattern in checks:
            if pattern.search(text):
                leaks.append(Leak(str(row["id"]), kind))
        for kind, pattern in terms:
            if pattern.search(folded):
                leaks.append(Leak(str(row["id"]), kind))
    return leaks


PUBLISHED: Final = ("notebooks/*.ipynb", "notebooks/*.py", "reports/*.json", "docs/*.md", "*.md", "data/splits.json")


def _published_text(path: Path) -> str:
    """The text a reader sees: for a notebook, every cell source and text output joined (JSON lines and escapes
    undone, HTML entities decoded), so that a sentence cut over two lines is still found."""
    import html
    import json

    raw = path.read_text(encoding="utf-8", errors="replace")
    if path.suffix == ".ipynb":
        parts: list[str] = []
        for cell in json.loads(raw).get("cells", []):
            parts.append("".join(cell.get("source", [])))
            for output in cell.get("outputs", []):
                parts.append("".join(output.get("text", [])))
                for value in output.get("data", {}).values():
                    if isinstance(value, list | str):
                        parts.append("".join(value) if isinstance(value, list) else value)
        raw = html.unescape("\n".join(parts))
    elif path.suffix == ".py":
        raw = re.sub(r"^#\s?", "", raw, flags=re.MULTILINE)  # markdown cells of a jupytext notebook
    return " ".join(raw.split())


def _shingles(texts: Iterable[str], size: int) -> set[str]:
    found: set[str] = set()
    for text in texts:
        flat = " ".join(text.split())
        found.update(flat[i : i + size] for i in range(0, len(flat) - size + 1, 5) if "<" not in flat[i : i + size])
    return found


def published_leaks(
    texts: Iterable[str], root: Path, size: int = 50, boilerplate: Iterable[str] = ()
) -> list[tuple[str, int]]:
    """Files meant for Git (notebooks with their outputs, reports, docs) that contain a piece of a real reply:
    any run of `size` characters (spaces normalised) taken from the real texts, raw or anonymized. Pieces that also
    appear in `boilerplate` (the synthetic texts) are set phrases ("nous avons bien reçu votre candidature"), not
    leaks."""
    common = {" ".join(t.split()) for t in boilerplate}
    shingles = {s for s in _shingles(texts, size) if not any(s in c for c in common)}
    found: list[tuple[str, int]] = []
    for pattern in PUBLISHED:
        for path in sorted(root.glob(pattern)):
            content = _published_text(path)
            hits = sum(1 for s in shingles if s in content)
            if hits:
                # same separator on Windows as on Linux: the report names the file as Git does
                found.append((path.relative_to(root).as_posix(), hits))
    return found


ENTITIES_FILE: Final = RAW_DIR / "known_entities.json"
ALLOWLIST_FILE: Final = RAW_DIR / "allowlist.txt"


def load_allowlist(path: Path = ALLOWLIST_FILE) -> set[str]:
    if not path.exists():
        return set()
    return {
        fold(w.strip()) for w in path.read_text(encoding="utf-8").splitlines() if w.strip() and not w.startswith("#")
    }


def load_entities(path: Path = ENTITIES_FILE) -> KnownEntities:
    import json

    if not path.exists():
        return KnownEntities()
    data = json.loads(path.read_text(encoding="utf-8"))
    return KnownEntities(set(data.get("companies", [])), set(data.get("persons", [])), set(data.get("student", [])))


def save_entities(entities: KnownEntities, path: Path = ENTITIES_FILE) -> None:
    import json

    payload = {k: sorted(getattr(entities, k)) for k in ("companies", "persons", "student")}
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(payload, ensure_ascii=False, indent=1), encoding="utf-8")


def anonymize_rows(rows: Iterable[Row], entities: KnownEntities, use_ner: bool = True) -> list[Row]:
    out: list[Row] = []
    for row in rows:
        out.append(
            {
                "id": str(row["id"]),  # StagePilot exports numbers, the Gmail import strings
                "subject": anonymize_text(str(row.get("subject", "")), entities, use_ner),
                "text": anonymize_text(str(row.get("body", "")), entities, use_ner),
                "date": str(row.get("date", ""))[:7],  # month only: the exact day helps re-identification
                "origin": row.get("origin", "stagepilot" if "rule_type" in row else "inconnue"),
                "source": "real",
            }
        )
    return out


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Anonymise les vraies réponses (raw/ -> anonymized/).")
    parser.add_argument("--check", action="store_true", help="contrôle de fuite seulement")
    parser.add_argument("--no-ner", action="store_true", help="sans spaCy (plus rapide, moins sûr)")
    parser.add_argument("--show-suspects", action="store_true", help="affiche les mots suspects (en local seulement)")
    args = parser.parse_args(argv)

    entities = load_entities()
    output = ANONYMIZED_DIR / "replies.jsonl"
    if not args.check:
        rows = [r for path in sorted(RAW_DIR.glob("*.jsonl")) for r in read_jsonl(path)]
        count = write_jsonl(output, anonymize_rows(rows, entities, use_ner=not args.no_ner))
        print(f"{count} réponses anonymisées -> {output.relative_to(output.parents[2])}")

    anonymized = read_jsonl(output)
    if not anonymized or not entities.terms():
        # nothing checked is not "no leak"
        print("Contrôle impossible : aucune donnée anonymisée ou dictionnaire d'entités vide (voir docs/donnees.md).")
        return 1
    leaks = find_leaks(anonymized, entities)
    if not args.no_ner:
        leaks += [Leak(row_id, "nom_suspect") for row_id, _ in suspects(anonymized, load_allowlist())]
    raw_texts = [str(r.get("body", "")) for path in sorted(RAW_DIR.glob("*.jsonl")) for r in read_jsonl(path)]
    synthetic = [str(r["text"]) for r in read_jsonl(SYNTHETIC_DIR / "replies.jsonl")]
    for path, hits in published_leaks(raw_texts + [str(r["text"]) for r in anonymized], ML_DIR, boilerplate=synthetic):
        leaks.append(Leak(path, f"texte_reel_publie ({hits} extraits)"))
    by_kind = Counter(leak.kind for leak in leaks)
    if leaks:
        files = {leak.row_id for leak in leaks if leak.kind.startswith("texte_reel_publie")}
        replies = {leak.row_id for leak in leaks} - files
        print(f"FUITES : {dict(by_kind)} dans {len(replies)} réponses et {len(files)} fichiers publiés")
        for leak in leaks:
            print(f"  {leak.row_id}: {leak.kind}")
        if args.show_suspects:
            for row_id, word in suspects(anonymized, load_allowlist()):
                print(f"  {row_id}: {word}")
        return 1
    print(f"Contrôle de fuite : aucune fuite ({len(anonymized)} réponses vérifiées).")
    return 0


if __name__ == "__main__":
    sys.exit(main())
