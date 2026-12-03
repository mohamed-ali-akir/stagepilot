# Commandes du module ML. Toutes passent par le venv local (ml/.venv).
PY ?= .venv/bin/python
SPACY_MODEL_URL = https://github.com/explosion/spacy-models/releases/download/fr_core_news_md-3.8.0/fr_core_news_md-3.8.0-py3-none-any.whl
# pip refuses any other file than the one the tests ran with
SPACY_MODEL_SHA256 = 8a70d090a54ef77525c3ffa6a6195b9d365f2cf369ae1cd84ede93f3d709079e

.PHONY: install check leak-check notebooks model serve

# Exact versions (requirements-lock.txt), then the module itself without letting pip choose other versions.
install:
	python3 -m venv .venv
	$(PY) -m pip install -q --upgrade pip
	$(PY) -m pip install -q -r requirements-lock.txt
	$(PY) -m pip install -q --no-deps -e .
	$(PY) -m pip install -q --no-deps "$(SPACY_MODEL_URL)#sha256=$(SPACY_MODEL_SHA256)"
	$(PY) -m pip check

# The single verification command (also run by the Stop hook, composer check and the CI).
check:
	$(PY) check.py

# Leak check of the anonymized real data (ml/data/anonymized, never versioned): exit code 1 if anything leaks.
leak-check:
	$(PY) -m stagepilot_ml.anonymize --check

# Executes the notebooks (needs the real data, see docs/donnees.md). The .py file is the source, the .ipynb the result.
notebooks:
	cd notebooks && ../$(PY) -m jupytext --to ipynb --execute 01_baseline.py
	cd notebooks && ../$(PY) -m jupytext --to ipynb 02_camembert.py  # not executed here: Colab (GPU)

# Production model (synthetic + real replies) -> models/model.json (not versioned) + reports/model_metadata.json.
model:
	$(PY) -m stagepilot_ml.export_model

# The classification service on http://127.0.0.1:8000, without token: on one's own computer only
# (online, ML_API_TOKEN is required, see service/app.py and deploy/README.md).
serve:
	ML_ALLOW_NO_TOKEN=1 $(PY) -m uvicorn service.app:app --port 8000
