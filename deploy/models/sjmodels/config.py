"""The sidecar's settings, from the environment (compose sets them; every one has a default)."""
import os
from dataclasses import dataclass, field


def _int(name: str, default: int) -> int:
    try:
        return int(os.environ.get(name, "") or default)
    except ValueError:
        return default


def _float(name: str, default: float) -> float:
    try:
        return float(os.environ.get(name, "") or default)
    except ValueError:
        return default


@dataclass(frozen=True)
class Settings:
    # Where the image keeps the models (download_models.py), and which ones this process loads.
    models_dir: str = "/models"
    enabled: tuple = ("embed", "rerank", "gliner")
    # The embedder: "embed" (Qwen3-Embedding-0.6B) or "embed_small" (multilingual-e5-small, the lighter fallback).
    embed: str = "embed"
    # The models kept in bfloat16 and computed in float32 (backends.half_storage): about half the memory, slower batches.
    half: tuple = ()
    # PyTorch's threads for one call (the container's CPU limit); calls run one at a time.
    threads: int = 4
    # Requests that may wait for the CPU while one runs; past it a request is refused at once (503 busy).
    max_waiting: int = 16
    # A request's own deadline (timeout_ms in its body) is held to [0.1 s, max_timeout]; default_timeout without one.
    default_timeout: float = 30.0
    max_timeout: float = 120.0
    # What one request may ask (more is a 400): texts to embed, documents to rerank, texts for GLiNER.
    max_embed_texts: int = 512
    max_rerank_docs: int = 200
    max_gliner_texts: int = 64
    # Token and character bounds per text (longer is cut, never refused).
    embed_max_tokens: int = 512
    rerank_max_tokens: int = 1024
    gliner_max_chars: int = 3000
    # Batch sizes inside one request.
    embed_batch: int = 32
    rerank_batch: int = 8
    gliner_batch: int = 8

    @staticmethod
    def from_env() -> "Settings":
        enabled = tuple(m.strip() for m in os.environ.get("SJM_MODELS", "embed,rerank,gliner").split(",") if m.strip())
        return Settings(
            models_dir=os.environ.get("SJM_MODELS_DIR", "/models"),
            enabled=enabled,
            embed=os.environ.get("SJM_EMBED", "embed"),
            half=tuple(m.strip() for m in os.environ.get("SJM_HALF", "").split(",") if m.strip()),
            threads=max(1, _int("SJM_THREADS", os.cpu_count() or 4)),
            max_waiting=max(0, _int("SJM_MAX_WAITING", 16)),
            default_timeout=_float("SJM_TIMEOUT", 30.0),
            max_timeout=_float("SJM_MAX_TIMEOUT", 120.0),
            max_embed_texts=_int("SJM_MAX_EMBED_TEXTS", 512),
            max_rerank_docs=_int("SJM_MAX_RERANK_DOCS", 200),
            max_gliner_texts=_int("SJM_MAX_GLINER_TEXTS", 64),
            embed_max_tokens=_int("SJM_EMBED_MAX_TOKENS", 512),
            rerank_max_tokens=_int("SJM_RERANK_MAX_TOKENS", 1024),
            gliner_max_chars=_int("SJM_GLINER_MAX_CHARS", 3000),
            embed_batch=max(1, _int("SJM_EMBED_BATCH", 32)),
            rerank_batch=max(1, _int("SJM_RERANK_BATCH", 8)),
            gliner_batch=max(1, _int("SJM_GLINER_BATCH", 8)),
        )
