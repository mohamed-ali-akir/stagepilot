# Classification service of StagePilot (FastAPI). Build from ml/:
#   docker build -t stagepilot-ml -f service/Dockerfile .
#   docker run -p 8000:8000 -v "$PWD/models:/models:ro" -e ML_API_TOKEN=... stagepilot-ml
# Without ML_API_TOKEN, /predict answers 503 (the service is meant for the Internet).
# The model is not in the image (it is trained on personal data): it is mounted in /models.
# Pinned by the digest of the multi-architecture index: two builds start from the same image; Dependabot follows it.
FROM python:3.12-slim@sha256:5b5fe805d367f8f5a359ded6ab2652b7f9a206453ee6ee789c0045ba6ec15016

ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1 MODEL_PATH=/models/model.json
WORKDIR /app

# prediction in pure Python: no numpy, no scikit-learn in production
COPY service/requirements.txt service/requirements.txt
RUN pip install --no-cache-dir -r service/requirements.txt

COPY stagepilot_ml/__init__.py stagepilot_ml/config.py stagepilot_ml/io.py stagepilot_ml/anonymize.py stagepilot_ml/
COPY service/__init__.py service/app.py service/predictor.py service/

RUN useradd --create-home --uid 10001 service
USER service
EXPOSE 8000
HEALTHCHECK --interval=30s --timeout=3s CMD python -c "import urllib.request; urllib.request.urlopen('http://127.0.0.1:8000/health')"
CMD ["uvicorn", "service.app:app", "--host", "0.0.0.0", "--port", "8000"]
