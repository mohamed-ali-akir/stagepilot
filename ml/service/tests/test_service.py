"""The service and its pure-Python predictor, with a model trained on the synthetic replies only (no real data)."""

import json
from collections.abc import Iterator
from pathlib import Path

import pytest
from fastapi.testclient import TestClient

from service import app as service_app
from service.predictor import Model, strip_accents_unicode
from stagepilot_ml.baseline import train_final
from stagepilot_ml.config import LABELS
from stagepilot_ml.dataset import load_synthetic, text_of
from stagepilot_ml.export_model import to_json


@pytest.fixture(scope="module")
def pipeline() -> object:
    return train_final([], load_synthetic(), 1.0)


@pytest.fixture(scope="module")
def model_file(pipeline: object, tmp_path_factory: pytest.TempPathFactory) -> Path:
    path = tmp_path_factory.mktemp("model") / "model.json"
    path.write_text(json.dumps({**to_json(pipeline), "model_version": "test-1"}), encoding="utf-8")
    return path


@pytest.fixture
def client(model_file: Path, monkeypatch: pytest.MonkeyPatch) -> Iterator[TestClient]:
    monkeypatch.setenv("MODEL_PATH", str(model_file))
    monkeypatch.delenv("ML_API_TOKEN", raising=False)
    monkeypatch.setenv("ML_ALLOW_NO_TOKEN", "1")
    with TestClient(service_app.app) as test_client:
        yield test_client


TEXTS = [
    "Re: Candidature\nSeriez-vous disponible jeudi à 14 h pour un entretien en visio ?",
    "RE: Stage\nMalheureusement, nous ne prenons pas de stagiaire cette année. Bonne continuation.",
    "Réponse automatique : je suis absent jusqu'au 12, je lirai votre message à mon retour.",
    "",
    "ÉÈÊ àâä — œ ﬁ ß 😀 \t\n  espaces   multiples",
    "a",
]


def test_pure_python_prediction_equals_scikit_learn(pipeline: object, model_file: Path) -> None:
    model = Model.load(model_file)
    texts = TEXTS + [text_of(r) for r in load_synthetic()[::3]]
    expected = pipeline.predict_proba(texts)  # type: ignore[attr-defined]
    classes = list(pipeline.classes_)  # type: ignore[attr-defined]
    for text, row in zip(texts, expected, strict=True):
        got = model.predict_proba(text)
        for label, value in zip(classes, row, strict=True):
            assert got[label] == pytest.approx(float(value), abs=1e-9), text


def test_accents_are_removed_as_in_scikit_learn() -> None:
    from sklearn.feature_extraction.text import strip_accents_unicode as reference

    for text in ["Été", "déjà", "naïve", "ﬁn", "plain"]:
        assert strip_accents_unicode(text) == reference(text)


def test_health(client: TestClient) -> None:
    response = client.get("/health")
    assert response.status_code == 200
    assert response.json() == {"status": "ok", "model_version": "test-1"}


def test_predict(client: TestClient) -> None:
    response = client.post("/predict", json={"text": TEXTS[0]})
    assert response.status_code == 200
    body = response.json()
    assert body["label"] == "entretien"
    assert set(body["probabilities"]) == set(LABELS)
    assert sum(body["probabilities"].values()) == pytest.approx(1.0, abs=1e-5)
    assert body["probability"] == max(body["probabilities"].values())
    assert body["model_version"] == "test-1"


@pytest.mark.parametrize("payload", [{}, {"text": ""}, {"text": "x" * 12_001}, {"texte": "mauvais champ"}])
def test_invalid_requests_are_refused(client: TestClient, payload: dict[str, str]) -> None:
    assert client.post("/predict", json=payload).status_code == 422


def test_token_is_required_when_configured(client: TestClient, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setenv("ML_API_TOKEN", "secret-de-test")
    assert client.post("/predict", json={"text": "Bonjour"}).status_code == 401
    wrong = client.post("/predict", json={"text": "Bonjour"}, headers={"Authorization": "Bearer faux"})
    assert wrong.status_code == 401
    right = client.post("/predict", json={"text": "Bonjour"}, headers={"Authorization": "Bearer secret-de-test"})
    assert right.status_code == 200
    lower = client.post("/predict", json={"text": "Bonjour"}, headers={"Authorization": "bearer secret-de-test"})
    assert lower.status_code == 200  # the scheme is case-insensitive
    bare = client.post("/predict", json={"text": "Bonjour"}, headers={"Authorization": "secret-de-test"})
    assert bare.status_code == 401
    assert client.get("/health").status_code == 200  # nothing secret there


@pytest.mark.parametrize("path", ["/docs", "/redoc", "/openapi.json", "/docs/oauth2-redirect"])
def test_the_generated_documentation_is_not_served(
    client: TestClient, monkeypatch: pytest.MonkeyPatch, path: str
) -> None:
    """FastAPI would serve these pages to anybody, token or not: the service is on the Internet."""
    assert client.get(path).status_code == 404
    monkeypatch.setenv("ML_API_TOKEN", "secret-de-test")
    assert client.get(path).status_code == 404
    assert client.get(path, headers={"Authorization": "Bearer secret-de-test"}).status_code == 404


def test_without_a_configured_token_predict_is_closed(client: TestClient, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.delenv("ML_ALLOW_NO_TOKEN")
    response = client.post("/predict", json={"text": "Bonjour"})
    assert response.status_code == 503
    assert "ML_API_TOKEN" in response.json()["detail"]


def test_a_broken_model_gives_a_503_with_the_reason(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    broken = tmp_path / "model.json"
    broken.write_text('{"format": 1, "classes": [', encoding="utf-8")
    monkeypatch.setenv("MODEL_PATH", str(broken))
    monkeypatch.setenv("ML_ALLOW_NO_TOKEN", "1")
    with TestClient(service_app.app) as test_client:
        response = test_client.get("/health")
        assert response.status_code == 503
        assert "illisible" in response.json()["detail"]


def test_a_trap_text_is_answered_quickly(client: TestClient) -> None:
    import time

    started = time.perf_counter()
    for text in ["a." * 6000, "a" * 12_000, "a.b" * 4000]:
        assert client.post("/predict", json={"text": text}).status_code == 200
    assert time.perf_counter() - started < 3


def test_without_model_the_service_says_so(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setenv("ML_ALLOW_NO_TOKEN", "1")
    monkeypatch.setenv("MODEL_PATH", str(tmp_path / "absent.json"))
    with TestClient(service_app.app) as test_client:
        assert test_client.get("/health").status_code == 503
        assert test_client.post("/predict", json={"text": "Bonjour"}).status_code == 503


def test_contact_details_are_masked_before_prediction(client: TestClient, monkeypatch: pytest.MonkeyPatch) -> None:
    seen: list[str] = []
    model = service_app.state["model"]
    original = model.predict

    def spy(text: str) -> object:
        seen.append(text)
        return original(text)

    monkeypatch.setattr(model, "predict", spy)
    client.post("/predict", json={"text": "Écrivez à rh@fictivia.test ou au 03 85 12 34 56"})
    assert seen == ["Écrivez à <EMAIL> ou au <TEL>"]


@pytest.mark.parametrize(
    ("change", "message"),
    [
        (lambda d: d["coef"][0].pop(), "incohérent"),
        (lambda d: d["intercept"].pop(), "incohérent"),
        (lambda d: d.update(format=99), "format"),
        (lambda d: d.update(model_version=""), "version"),
        (lambda d: d.update(model_version="v" * 101), "version"),
        (lambda d: d.pop("model_version"), "version"),
        (lambda d: d["vectorizers"][0].update(norm="l1"), "non pris en charge"),
        (lambda d: d["vectorizers"][1].update(analyzer="char"), "non pris en charge"),
        (lambda d: d["vectorizers"][0]["idf"].pop(), "incohérent"),
    ],
)
def test_inconsistent_model_is_refused_at_load(model_file: Path, change: object, message: str) -> None:
    data = json.loads(model_file.read_text(encoding="utf-8"))
    change(data)  # type: ignore[operator]
    with pytest.raises(ValueError, match=message):
        Model(data)


def test_synthetic_export_does_not_touch_the_versioned_metadata(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    from stagepilot_ml import export_model

    reports = tmp_path / "reports"
    reports.mkdir()
    monkeypatch.setattr(export_model, "REPORTS_DIR", reports)
    monkeypatch.setattr(export_model, "MODELS_DIR", tmp_path / "models")
    out = tmp_path / "models" / "model-synthetique.json"  # never models/model.json, the production model

    assert export_model.main(["--synthetic-only"]) == 0

    meta = json.loads(out.with_suffix(".meta.json").read_text(encoding="utf-8"))
    assert meta["sha256"] == export_model.fingerprint(out)
    assert meta["donnees"]["synthetiques"] == len(load_synthetic())
    assert meta["donnees"]["reelles"] == 0
    assert meta["model_version"].endswith("-synthetique")
    assert meta["classes"] == sorted(LABELS)  # the classes of the model itself
    assert meta["scikit_learn"]
    assert not (reports / "model_metadata.json").exists()  # only a model trained on real data is described there
    assert Model.load(out).predict("Re: Stage\nMalheureusement, nous ne prenons pas de stagiaire.").label == "refus"


def test_a_real_export_needs_the_baseline_report(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    from stagepilot_ml import export_model

    monkeypatch.setattr(export_model, "REPORTS_DIR", tmp_path)
    assert export_model.main(["--out", str(tmp_path / "m.json")]) == 1
    assert not (tmp_path / "m.json").exists()
