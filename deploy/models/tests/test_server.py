"""The API's contract with fake models (no model is loaded): shapes, limits, busy and deadline answers, health.

    docker run --rm scourjet-models:dev python -m pytest -q tests
"""
import threading
import time

import numpy as np
import pytest
from fastapi.testclient import TestClient

from sjmodels.backends import Registry
from sjmodels.config import Settings
from sjmodels.limits import Busy, Deadline, DeadlineExceeded, Gate
from sjmodels.server import create_app


class FakeEmbedder:
    repo = "fake/embed"
    dim = 4

    def __init__(self, delay=0.0):
        self.delay = delay

    def embed(self, texts, instruction, dim, deadline):
        time.sleep(self.delay)
        deadline.check()
        v = np.array([[len(t), 1.0, 0.0, 0.0] for t in texts], dtype=np.float32)
        v = v / np.linalg.norm(v, axis=1, keepdims=True)
        return v[:, :dim] if dim else v


class FakeReranker:
    repo = "fake/rerank"

    def score(self, query, documents, instruction, deadline):
        return [1.0 if query.lower() in d.lower() else 0.0 for d in documents]


class FakeExtractor:
    repo = "fake/gliner"

    def run(self, texts, entities, classify, relations, threshold, deadline):
        return [{"entities": {"company": [{"text": t.split()[0], "start": 0, "end": len(t.split()[0]), "confidence": 0.9}]}} for t in texts]


def client(models, **kw):
    reg = Registry()
    reg.models.update(models)
    s = Settings(enabled=tuple(models) or ("embed",), **kw)
    return TestClient(create_app(s, reg, load=False))


def test_health_says_ready_and_which_models():
    c = client({"embed": FakeEmbedder(), "rerank": FakeReranker(), "gliner": FakeExtractor()})
    h = c.get("/health").json()
    assert h["ready"] is True
    assert h["models"]["embed"] == {"loaded": True, "model": "fake/embed", "dim": 4}
    assert h["models"]["gliner"]["loaded"] is True


def test_health_not_ready_while_a_model_is_missing():
    reg = Registry()
    s = Settings(enabled=("embed", "rerank"))
    reg.models["embed"] = FakeEmbedder()
    reg.errors["rerank"] = "OSError: no file"
    h = TestClient(create_app(s, reg, load=False)).get("/health").json()
    assert h["ready"] is False
    assert h["models"]["rerank"] == {"loaded": False, "model": None, "error": "OSError: no file"}


def test_embed_returns_one_unit_vector_per_text_in_order():
    c = client({"embed": FakeEmbedder()})
    r = c.post("/embed", json={"texts": ["a", "abcd"]})
    assert r.status_code == 200
    body = r.json()
    assert body["dim"] == 4 and body["model"] == "fake/embed" and "ms" in body
    assert len(body["vectors"]) == 2
    assert all(abs(np.linalg.norm(v) - 1) < 1e-5 for v in body["vectors"])
    assert body["vectors"][0] != body["vectors"][1]


def test_embed_refuses_more_texts_than_a_request_may_hold():
    c = client({"embed": FakeEmbedder()}, max_embed_texts=2)
    r = c.post("/embed", json={"texts": ["a", "b", "c"]})
    assert r.status_code == 400 and r.json()["error"] == "too_many"


def test_empty_requests_are_refused():
    c = client({"embed": FakeEmbedder()})
    assert c.post("/embed", json={"texts": []}).status_code == 422


def test_a_model_not_loaded_answers_503():
    c = client({"embed": FakeEmbedder()})
    r = c.post("/rerank", json={"query": "q", "documents": ["d"]})
    assert r.status_code == 503 and r.json()["error"] == "not_loaded"


def test_rerank_scores_each_document():
    c = client({"rerank": FakeReranker()})
    r = c.post("/rerank", json={"query": "yoga", "documents": ["Yoga studios list", "Pizza"]})
    assert r.json()["scores"] == [1.0, 0.0]


def test_gliner_needs_a_question():
    c = client({"gliner": FakeExtractor()})
    assert c.post("/gliner", json={"texts": ["Airmeet is a company"]}).json()["error"] == "nothing_asked"
    r = c.post("/gliner", json={"texts": ["Airmeet is a company"], "entities": ["company"]})
    assert r.json()["results"][0]["entities"]["company"][0]["text"] == "Airmeet"


def test_a_request_past_its_deadline_answers_504():
    c = client({"embed": FakeEmbedder(delay=0.3)})
    r = c.post("/embed", json={"texts": ["a"], "timeout_ms": 100})
    assert r.status_code == 504 and r.json()["error"] == "timeout"


def test_the_gate_refuses_when_too_many_wait():
    g = Gate(max_waiting=0)
    inside = threading.Event()
    release = threading.Event()

    def hold():
        with g.enter(Deadline(5)):
            inside.set()
            release.wait(5)

    t = threading.Thread(target=hold)
    t.start()
    inside.wait(5)
    with pytest.raises(Busy):
        with g.enter(Deadline(5)):
            pass
    release.set()
    t.join()
    with g.enter(Deadline(1)):
        pass  # free again


def test_the_gate_gives_up_waiting_at_the_deadline():
    g = Gate(max_waiting=4)
    release = threading.Event()
    inside = threading.Event()

    def hold():
        with g.enter(Deadline(5)):
            inside.set()
            release.wait(5)

    t = threading.Thread(target=hold)
    t.start()
    inside.wait(5)
    with pytest.raises(DeadlineExceeded):
        with g.enter(Deadline(0.1)):
            pass
    assert g.waiting == 1
    release.set()
    t.join()
    assert g.waiting == 0
