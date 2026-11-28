# ScourJet's models sidecar: small open models on CPU (no GPU, no AI provider), served on one port.
#   Qwen3-Embedding-0.6B (multilingual embeddings), Qwen3-Reranker-0.6B (relevance of a text to a request),
#   GLiNER2.5 multi (entities, classification, relations). Models are baked in at build time, at pinned revisions.
FROM python:3.12-slim

ENV PIP_NO_CACHE_DIR=1 PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1

# PyTorch for CPU only (about 200 MB instead of the CUDA build's gigabytes).
RUN pip install torch==2.15.0 --index-url https://download.pytorch.org/whl/cpu

COPY requirements.txt /srv/requirements.txt
RUN pip install -r /srv/requirements.txt

# The models, downloaded once here; the service runs offline. SJM_DOWNLOAD picks which (all four by default).
ARG SJM_DOWNLOAD=embed,rerank,gliner,embed_small
COPY download_models.py /srv/download_models.py
RUN python /srv/download_models.py --only=${SJM_DOWNLOAD} --target=/models

ENV HF_HUB_OFFLINE=1 TRANSFORMERS_OFFLINE=1 HF_HOME=/tmp/hf SJM_MODELS_DIR=/models

RUN useradd --system --uid 10097 --home-dir /srv models

COPY sjmodels /srv/sjmodels
COPY tests /srv/tests
COPY bench.py /srv/bench.py
WORKDIR /srv
USER models

EXPOSE 8097
HEALTHCHECK --interval=30s --timeout=5s --start-period=300s --retries=3 \
  CMD python -c "import json,sys,urllib.request; sys.exit(0 if json.load(urllib.request.urlopen('http://127.0.0.1:8097/health', timeout=4)).get('ready') else 1)"
CMD ["uvicorn", "sjmodels.server:app", "--host", "0.0.0.0", "--port", "8097", "--workers", "1", "--timeout-keep-alive", "30"]
