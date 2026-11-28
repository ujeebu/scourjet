# ScourJet's models sidecar

Small open models that run on this machine's CPU, for free: no GPU, no AI provider, no credit. One container serves three
models behind a small HTTP API on `127.0.0.1` only. ScourJet's PHP side (`app/Lib/LocalModels`) calls it where a parked
switch says so, and does exactly what it does without it when the sidecar is not set, down, busy or slow (one notice a
process says so).

| Role | Model | Licence | Size on disk | What ScourJet uses it for |
|---|---|---|---|---|
| `embed` | [Qwen/Qwen3-Embedding-0.6B](https://huggingface.co/Qwen/Qwen3-Embedding-0.6B) @ `97b0c614` | Apache 2.0 | 1.2 GB | `model_dedupe`: rows' names placed in one space, close pairs looked at by rules (`Entity\ModelDuplicates`) |
| `rerank` | [Qwen/Qwen3-Reranker-0.6B](https://huggingface.co/Qwen/Qwen3-Reranker-0.6B) @ `e61197ed` | Apache 2.0 | 1.2 GB | `model_rank`: a search's result pages scored against the request before they are read (`Engine\Run\PageRanker`) |
| `gliner` | [fastino/gliner2.5-multi-v1](https://huggingface.co/fastino/gliner2.5-multi-v1) @ `7b005274` (GLiNER2.5 multi, mDeBERTa-v3-base, 287M) | Apache 2.0 | 1.1 GB | `model_entity_check`: whose a value is on its page (`Engine\Evidence\EntityCheck`) |
| `embed_small` | [intfloat/multilingual-e5-small](https://huggingface.co/intfloat/multilingual-e5-small) @ `614241f6` | MIT | 0.5 GB | the lighter embedder, baked in but off (`SJM_EMBED=embed_small`) |

GLiNER2.5 multi is Fastino's recommended multilingual checkpoint of the GLiNER2.5 family (small and base are English only);
it loads through `gliner2`'s `AutoExtractor` (package `gliner2` 2.1.0, Apache 2.0). Python packages: `torch` 2.15.0 (CPU
build, BSD-3), `transformers` 5.22.2 (Apache 2.0), `fastapi` (MIT), `uvicorn` (BSD-3). Models are downloaded from Hugging
Face at build time at pinned revisions (`download_models.py`, public, no token); the running service is offline
(`HF_HUB_OFFLINE=1`).

## API

JSON in and out. Every request may carry `timeout_ms` (its deadline, held to 0.1 s to `SJM_MAX_TIMEOUT`); the PHP client
sends its own timeout less half a second.

| Call | Body | Answer |
|---|---|---|
| `GET /health` | | `{"ready": true, "models": {"embed": {"loaded": true, "model": "...", "dim": 1024, "half": true}, ...}, "waiting": 0, "served": {...}}` |
| `POST /embed` | `{"texts": [...], "instruction": "...", "dim": 256}` (instruction, dim optional) | `{"vectors": [[...]], "dim": 1024, "model": "...", "ms": 12.3}` unit vectors, in order |
| `POST /rerank` | `{"query": "...", "documents": [...], "instruction": "..."}` | `{"scores": [0.93, 0.02], ...}` the chance of "yes", 0 to 1, in order |
| `POST /gliner` | `{"texts": [...], "entities": ["person", ...] or {"label": "description"}, "relations": [...], "classify": {...}, "threshold": 0.5}` | `{"results": [{"entities": {"person": [{"text", "start", "end", "confidence"}]}, "relations": {...}}]}` |

Errors: 400 (a request past its limits: `SJM_MAX_EMBED_TEXTS` 512, `SJM_MAX_RERANK_DOCS` 200, `SJM_MAX_GLINER_TEXTS` 64), 422
(malformed), 503 (`loading`, `not_loaded`, `busy`: more than `SJM_MAX_WAITING` requests in line), 504 (`timeout`: the
deadline passed while waiting or between two batches). One call runs at a time (PyTorch uses every thread it is given);
inside a call, texts go in batches sorted by length (`SJM_EMBED_BATCH` 32, `SJM_RERANK_BATCH` 8, `SJM_GLINER_BATCH` 8). Texts
are cut, never refused: 512 tokens to embed, 1,024 to rerank, 3,000 characters for GLiNER.

## Settings (compose environment)

| Variable | Default | What |
|---|---|---|
| `SJM_PORT` | 8097 | the host port, on 127.0.0.1 only (this dev box: 8197, as 8097 is taken here) |
| `SJM_MODELS` | `embed,rerank,gliner` | the models this process loads |
| `SJM_EMBED` | `embed` | `embed_small` for multilingual-e5-small |
| `SJM_HALF` | empty | models kept in bfloat16 and computed in float32 (`embed,rerank`): about half their memory, slower batches |
| `SJM_THREADS`, `SJM_CPUS` | 4 | PyTorch's threads and the container's CPU cap; keep them equal |
| `SJM_MEMORY` | 8g | the container's memory cap (no swap) |
| `SJM_MAX_WAITING`, `SJM_TIMEOUT` | 16, 30 | requests in line before 503; a request's deadline without `timeout_ms` |

The container runs as an unprivileged user with a read-only root, no capabilities and a 256 MB `/tmp`.

## Run it

    cd deploy/models
    docker compose -p scourjet-models up -d --build            # first build: about 6 GB of image, 10 minutes
    curl -s 127.0.0.1:8097/health                              # "ready": true after about a minute
    python3 bench.py --url=http://127.0.0.1:8097               # CPU latency and throughput
    docker compose -p scourjet-models down                     # stop it

Tests (inside the image): `docker run --rm --entrypoint python scourjet-models:dev -m pytest -q tests` (the API's contract
with fake models), and `-e SJM_REAL=1 ... tests/test_models.py` (the real models on obvious cases; slow).

ScourJet reaches it through `SCOURJET_MODELS_URL` (for instance `http://127.0.0.1:8097` in the install's environment file). Unset, every use
behaves as without models. Under the test suite the client is never the sidecar, even one running on the machine (the
tests use `Test\Support\FakeModels`).

## Measured on this box (2026-11-25)

AMD EPYC-Rome, 8 vCPUs, AVX2 only (no AVX-512, no fast bfloat16), shared with other work (load average 8 to 100 while
measuring), the container held to 4 CPUs. `bench.py` through the HTTP API, median of 3:

| Call (`SJM_HALF=embed,rerank`, the dev sidecar) | Median ms | Items a second |
|---|---|---|
| embed, 1 name | 377 | 2.7 |
| embed, 32 names | 8,137 | 3.9 |
| embed, 128 names | 29,534 | 4.3 |
| rerank, 1 result | 1,183 | 0.8 |
| rerank, 20 results | 17,092 | 1.2 |
| gliner, 1 passage of 600 characters | 420 | 2.4 |
| gliner, 8 passages | 3,751 | 2.1 |

| Call (float32, no `SJM_HALF`: the production setting) | Median ms | Items a second |
|---|---|---|
| embed, 1 name | 397 | 2.5 |
| embed, 32 names | 5,483 | 5.8 |
| embed, 128 names | 22,180 | 5.8 |
| rerank, 1 result | 871 | 1.1 |
| rerank, 20 results | 16,697 | 1.2 |
| gliner (never halved), as above | 420 | 2.1 to 2.4 |

The reranker is the slow one: a result as ScourJet sends it (title, snippet, address, with the model's own prompt) is about
170 tokens through a 0.6B model, about 0.85 s each on 4 threads of this CPU; 8 threads should be about 1.8 times faster.
multilingual-e5-small (`SJM_EMBED=embed_small`) is about 20 times less work a name than Qwen3-Embedding; it stays the fallback,
as Qwen3-Embedding's 6 names a second is enough for ScourJet's use (a search's new rows, a few hundred at most, embedded once
a process) and reads names across languages better.

What the embedder reads across languages (folded names, `ModelDuplicates::INSTRUCTION`): "University of Tokyo" and
"東京大学" 0.91, "Deutsche Bahn" and "German Railways" 0.91, "Moscow State University" and its Russian name 0.87, "Amazon" and
"Amazon.com Services LLC" 0.89; but "Ichiran Shibuya" and "一蘭 渋谷店" only 0.49 (a small shop's romanised name) and
"Alphabet Inc." and "Google" 0.63, while two different studios, "Espai Yoga Barcelona" and "Yoga Barcelona", reach 0.90. The
model proposes; a key that agrees decides (`ModelDuplicates`).

Memory, resident, measured: Qwen3-Embedding 2.6 GB in float32 (1.5 GB with `SJM_HALF`), Qwen3-Reranker 2.4 GB (1.3 GB),
GLiNER2.5 multi 1.2 GB (2.8 GB at its load's peak); the three together 6.2 GB in float32 at rest (the embedder and reranker alone 5.4 GB after a benchmark), 4.0 to 4.7 GB with
`SJM_HALF=embed,rerank`. Computing in bfloat16 itself was 6 times slower than float32 on this CPU (24 s for 32 names), and
PyTorch's int8 dynamic quantization ran out of 5 GB while converting; neither is offered.

## What the three uses measured (offline, `bin/models-eval.php`)

Each use is a parked switch, off; `app/Config/parked.json` keeps each one's full measurement under `measured`.

- `model_dedupe` on battery runs 1 to 3 and the two-arm runs (1,262 kept rows): the battery scorer's duplicates 67 to 17;
  55 merges, 1 false (two Ecovacs models), 2 doubtful. Most catches are the rules' same-name decision; the model's own
  candidates (other spellings, other languages) were nearly absent from these runs.
- `model_rank` on the same runs (715 result pages read, 146 kept rows): AUC 0.557 for the reranker against 0.535 for the
  search's own order; better on run 3 (0.71 against 0.50), worse on run 1 (0.37 against 0.58).
- `model_entity_check`: 7 of the evidence audit's 8 cases of a value said of another entry caught (Airmeet's testimonial country missed: people are not read), no entry's own value
  flagged; on a fresh sample of 200 checked values 2 flags, 1 right and 1 false.
