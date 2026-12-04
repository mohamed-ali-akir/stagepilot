"""Microservice that classifies the reply of a company (contract in ml/SPEC.md):

    POST /predict  {"text": "..."}  ->  {"label", "probability", "probabilities", "model_version"}
    GET  /health                    ->  {"status": "ok", "model_version": "..."}
    (nothing else: the generated /docs, /redoc and /openapi.json pages are turned off)

Settings (environment variables):
    MODEL_PATH          exported model (stagepilot_ml.export_model), default ml/models/model.json
    ML_API_TOKEN        /predict requires "Authorization: Bearer <token>" (the service is on the Internet)
    ML_ALLOW_NO_TOKEN   "1" to run without a token, on one's own computer only; otherwise, without a token,
                        /predict answers 503 rather than being open to anyone

Run: uvicorn service.app:app --port 8000 (from ml/).
"""

import hmac
import logging
import os
from collections.abc import AsyncIterator
from contextlib import asynccontextmanager
from pathlib import Path
from typing import Annotated

from fastapi import Depends, FastAPI, Header, HTTPException, status
from pydantic import BaseModel, Field

from service.predictor import Model
from stagepilot_ml.anonymize import replace_patterns
from stagepilot_ml.config import MODELS_DIR

MAX_TEXT_CHARS = 12_000  # StagePilot sends a subject (250 characters at most) and a body of 10,000 at most

logger = logging.getLogger("stagepilot.ml")
state: dict[str, Model] = {}
problem: dict[str, str] = {}


def model_path() -> Path:
    return Path(os.environ.get("MODEL_PATH", str(MODELS_DIR / "model.json")))


def load_model() -> None:
    """A missing or broken model does not stop the service: it answers 503 with the reason (and logs it)."""
    state.clear()
    problem.clear()
    path = model_path()
    if not path.exists():
        problem["model"] = "aucun modèle chargé"
        return
    try:
        state["model"] = Model.load(path)
    except (OSError, ValueError, KeyError, TypeError) as error:
        problem["model"] = f"modèle illisible : {error}"
        logger.error("model %s not loaded: %s", path, error)


@asynccontextmanager
async def lifespan(_: FastAPI) -> AsyncIterator[None]:
    load_model()
    yield


# No /docs, /redoc nor /openapi.json: FastAPI serves them without any token, and the service is on the Internet.
# They would tell anybody the routes, the fields and the limits of the service; the contract is in ml/SPEC.md.
app = FastAPI(
    title="StagePilot — classement des réponses",
    version="1.0",
    lifespan=lifespan,
    docs_url=None,
    redoc_url=None,
    openapi_url=None,
)


class PredictRequest(BaseModel):
    text: str = Field(min_length=1, max_length=MAX_TEXT_CHARS)


class PredictResponse(BaseModel):
    label: str
    probability: float
    probabilities: dict[str, float]
    model_version: str


class HealthResponse(BaseModel):
    status: str
    model_version: str | None


def current_model() -> Model:
    model = state.get("model")
    if model is None:
        raise HTTPException(status.HTTP_503_SERVICE_UNAVAILABLE, problem.get("model", "aucun modèle chargé"))
    return model


def check_token(authorization: Annotated[str | None, Header()] = None) -> None:
    expected = os.environ.get("ML_API_TOKEN", "")
    if not expected:
        if os.environ.get("ML_ALLOW_NO_TOKEN") == "1":
            return
        raise HTTPException(status.HTTP_503_SERVICE_UNAVAILABLE, "jeton du service non configuré (ML_API_TOKEN)")
    scheme, _, given = (authorization or "").partition(" ")
    # the scheme is case-insensitive (RFC 7235); the token is compared in constant time, so that the time taken
    # does not tell how much of it was right
    if scheme.lower() != "bearer" or not hmac.compare_digest(given.strip().encode(), expected.encode()):
        raise HTTPException(status.HTTP_401_UNAUTHORIZED, "jeton manquant ou invalide")


@app.get("/health", response_model=HealthResponse)
def health() -> HealthResponse:
    return HealthResponse(status="ok", model_version=current_model().version)


@app.post("/predict", response_model=PredictResponse, dependencies=[Depends(check_token)])
def predict(request: PredictRequest, model: Annotated[Model, Depends(current_model)]) -> PredictResponse:
    # the model learnt on anonymized text: emails, URLs, phone numbers... are replaced the same way here
    prediction = model.predict(replace_patterns(request.text))
    return PredictResponse(
        label=prediction.label,
        probability=round(prediction.probability, 6),
        probabilities={k: round(v, 6) for k, v in prediction.probabilities.items()},
        model_version=model.version,
    )
