"""The HTTP API: /health, /embed, /rerank, /gliner. JSON in and out; 400 for a request past the limits, 503 when the model is
not loaded or too many requests wait, 504 when the request's deadline passed. The caller (ScourJet's PHP client) treats any
error as "no model" and goes on as it does without the sidecar."""
import threading
import time
from typing import Optional, Union

from fastapi import FastAPI
from fastapi.responses import JSONResponse
from pydantic import BaseModel, Field

from .backends import Registry
from .config import Settings
from .limits import Busy, Deadline, DeadlineExceeded, Gate


class EmbedIn(BaseModel):
    texts: list[str] = Field(min_length=1)
    instruction: Optional[str] = None
    dim: Optional[int] = None
    timeout_ms: Optional[int] = None


class RerankIn(BaseModel):
    query: str = Field(min_length=1)
    documents: list[str] = Field(min_length=1)
    instruction: Optional[str] = None
    timeout_ms: Optional[int] = None


class GlinerIn(BaseModel):
    texts: list[str] = Field(min_length=1)
    entities: Optional[Union[list[str], dict[str, str]]] = None
    classify: Optional[dict] = None
    relations: Optional[list[str]] = None
    threshold: float = 0.5
    timeout_ms: Optional[int] = None


def _error(status: int, code: str, message: str) -> JSONResponse:
    return JSONResponse(status_code=status, content={"error": code, "message": message})


def create_app(settings: Settings, registry: Registry, load: bool = True) -> FastAPI:
    app = FastAPI(title="ScourJet models", docs_url=None, redoc_url=None, openapi_url=None)
    gate = Gate(settings.max_waiting)
    started = time.time()
    counts = {"embed": 0, "rerank": 0, "gliner": 0, "busy": 0, "timeout": 0}

    if load:
        # Models load in the background: /health answers "loading" meanwhile, and the client waits for "ready".
        threading.Thread(target=registry.load, args=(settings,), daemon=True).start()

    def deadline(ms: Optional[int]) -> Deadline:
        s = settings.default_timeout if ms is None else ms / 1000.0
        return Deadline(min(settings.max_timeout, max(0.1, s)))

    def call(role: str, timeout_ms: Optional[int], fn):
        model = registry.get(role)
        if model is None:
            why = "loading" if role in registry.loading or role in settings.enabled and role not in registry.errors else "not_loaded"
            return _error(503, why, f"the {role} model is {why.replace('_', ' ')}")
        d = deadline(timeout_ms)
        t0 = time.perf_counter()
        try:
            with gate.enter(d):
                d.check()
                body = fn(model, d)
        except Busy as e:
            counts["busy"] += 1
            return _error(503, "busy", str(e))
        except DeadlineExceeded as e:
            counts["timeout"] += 1
            return _error(504, "timeout", str(e))
        counts[role] += 1
        body["model"] = getattr(model, "repo", role)
        body["ms"] = round((time.perf_counter() - t0) * 1000, 1)
        return body

    @app.get("/health")
    def health():
        models = {}
        for role in settings.enabled:
            m = registry.get(role)
            models[role] = {"loaded": m is not None, "model": getattr(m, "repo", None)}
            if m is not None and getattr(m, "half", False):
                models[role]["half"] = True
            if role in registry.errors:
                models[role]["error"] = registry.errors[role]
            if role == "embed" and m is not None:
                models[role]["dim"] = m.dim
        return {"ready": registry.ready(settings.enabled), "models": models, "threads": settings.threads,
                "waiting": gate.waiting, "uptime_s": round(time.time() - started), "served": counts}

    @app.post("/embed")
    def embed(req: EmbedIn):
        if len(req.texts) > settings.max_embed_texts:
            return _error(400, "too_many", f"at most {settings.max_embed_texts} texts a request")

        def run(m, d):
            vecs = m.embed(req.texts, req.instruction, req.dim, d)
            return {"dim": int(vecs.shape[1]), "vectors": [[round(float(x), 6) for x in v] for v in vecs]}

        return call("embed", req.timeout_ms, run)

    @app.post("/rerank")
    def rerank(req: RerankIn):
        if len(req.documents) > settings.max_rerank_docs:
            return _error(400, "too_many", f"at most {settings.max_rerank_docs} documents a request")
        return call("rerank", req.timeout_ms, lambda m, d: {"scores": [round(s, 6) for s in m.score(req.query, req.documents, req.instruction, d)]})

    @app.post("/gliner")
    def gliner(req: GlinerIn):
        if len(req.texts) > settings.max_gliner_texts:
            return _error(400, "too_many", f"at most {settings.max_gliner_texts} texts a request")
        if not req.entities and not req.classify and not req.relations:
            return _error(400, "nothing_asked", "ask for entities, classify or relations")
        return call("gliner", req.timeout_ms,
                    lambda m, d: {"results": m.run(req.texts, req.entities, req.classify, req.relations, req.threshold, d)})

    return app


def _default_app() -> FastAPI:
    settings = Settings.from_env()
    return create_app(settings, Registry(), load=True)


_app = None


def __getattr__(name):  # uvicorn sjmodels.server:app builds the real app on first access; the tests build their own
    global _app
    if name == "app":
        if _app is None:
            _app = _default_app()
        return _app
    raise AttributeError(name)
