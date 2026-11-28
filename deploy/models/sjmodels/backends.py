"""The three models on CPU. Each loads from the image's /models (offline) and answers in batches, checking the request's deadline
between batches. Nothing here reaches the network."""
import json
import os
from typing import Optional

import numpy as np

from .limits import Deadline


def _torch(threads: int):
    # OpenMP reads these once, at import: every thread then uses the container's CPUs, never the host's count (a request runs
    # on a server thread, not the loading one; more threads than the CPU quota allows spin and are throttled, about 20 times slower).
    os.environ.setdefault("OMP_NUM_THREADS", str(threads))
    os.environ.setdefault("MKL_NUM_THREADS", str(threads))
    import torch

    torch.set_num_threads(threads)
    try:
        torch.set_num_interop_threads(1)
    except RuntimeError:
        pass  # already set once in this process
    return torch


def half_storage(model, torch) -> None:
    """Keeps a model's linear and embedding weights in bfloat16 (as the Qwen checkpoints ship them: nothing is lost) and
    computes in float32, each layer's weights widened as it runs. About half the memory, about 1.5 times the time of a
    batch: AVX2 CPUs have no fast bfloat16 arithmetic, so computing in bfloat16 itself is about six times slower."""
    import types

    import torch.nn.functional as F

    def linear(self, x):
        return F.linear(x, self.weight.to(x.dtype), None if self.bias is None else self.bias.to(x.dtype))

    def embedding(self, ids):
        return F.embedding(ids, self.weight).float()

    for mod in model.modules():
        if isinstance(mod, torch.nn.Linear):
            mod.weight.data = mod.weight.data.to(torch.bfloat16)
            mod.forward = types.MethodType(linear, mod)
        elif isinstance(mod, torch.nn.Embedding):
            mod.weight.data = mod.weight.data.to(torch.bfloat16)
            mod.forward = types.MethodType(embedding, mod)


def _release() -> None:
    """Gives freed loading buffers back to the system (glibc keeps them otherwise)."""
    import ctypes
    import gc

    gc.collect()
    try:
        ctypes.CDLL("libc.so.6").malloc_trim(0)
    except OSError:
        pass


def _manifest(models_dir: str) -> dict:
    try:
        with open(os.path.join(models_dir, "manifest.json")) as f:
            return json.load(f)
    except OSError:
        return {}


class Embedder:
    """Qwen3-Embedding-0.6B (last-token pooling, instructions on the query side) or multilingual-e5-small (mean pooling,
    "query: " prefixes), unit vectors; dim cuts a Qwen vector to its first dim values (it is trained for that, MRL)."""

    def __init__(self, models_dir: str, name: str, threads: int, max_tokens: int, batch: int, half: bool = False):
        self.torch = _torch(threads)
        from transformers import AutoModel, AutoTokenizer

        path = os.path.join(models_dir, name)
        self.repo = _manifest(models_dir).get(name, {}).get("repo", name)
        self.qwen = "qwen" in self.repo.lower()
        self.tokenizer = AutoTokenizer.from_pretrained(path, padding_side="left" if self.qwen else "right")
        self.model = AutoModel.from_pretrained(path, dtype=self.torch.float32).eval()
        if half:
            half_storage(self.model, self.torch)
        _release()
        self.half = half
        self.threads = threads
        self.max_tokens = max_tokens
        self.batch = batch
        self.dim = int(self.model.config.hidden_size)

    def _prefix(self, text: str, instruction: Optional[str]) -> str:
        if self.qwen:
            return f"Instruct: {instruction}\nQuery:{text}" if instruction else text
        return ("query: " if instruction else "passage: ") + text

    def embed(self, texts: list, instruction: Optional[str], dim: Optional[int], deadline: Deadline) -> np.ndarray:
        torch = self.torch
        torch.set_num_threads(self.threads)  # per calling thread
        order = sorted(range(len(texts)), key=lambda i: len(texts[i]))
        out = np.zeros((len(texts), self.dim), dtype=np.float32)
        for k in range(0, len(order), self.batch):
            deadline.check()
            idx = order[k:k + self.batch]
            enc = self.tokenizer([self._prefix(texts[i], instruction) for i in idx], padding=True, truncation=True,
                                 max_length=self.max_tokens, return_tensors="pt")
            with torch.inference_mode():
                hidden = self.model(**enc).last_hidden_state
                if self.qwen:
                    vec = hidden[:, -1]  # left padding: the last position is every text's last token
                else:
                    mask = enc["attention_mask"].unsqueeze(-1).to(hidden.dtype)
                    vec = (hidden * mask).sum(1) / mask.sum(1).clamp(min=1)
            out[idx] = vec.float().numpy()
        if dim and self.qwen and 0 < dim < self.dim:
            out = out[:, :dim]
        norms = np.linalg.norm(out, axis=1, keepdims=True)
        return out / np.clip(norms, 1e-12, None)


class Reranker:
    """Qwen3-Reranker-0.6B: the probability the model answers "yes" to "does the document meet the query", from the last
    position's logits of its two words only (the model's own prompt; no full vocabulary projection)."""

    PREFIX = ("<|im_start|>system\nJudge whether the Document meets the requirements based on the Query and the Instruct provided. "
              "Note that the answer can only be \"yes\" or \"no\".<|im_end|>\n<|im_start|>user\n")
    SUFFIX = "<|im_end|>\n<|im_start|>assistant\n<think>\n\n</think>\n\n"
    DEFAULT_INSTRUCTION = "Given a web search query, retrieve relevant passages that answer the query"

    def __init__(self, models_dir: str, name: str, threads: int, max_tokens: int, batch: int, half: bool = False):
        self.torch = _torch(threads)
        from transformers import AutoModelForCausalLM, AutoTokenizer

        path = os.path.join(models_dir, name)
        self.repo = _manifest(models_dir).get(name, {}).get("repo", name)
        self.tokenizer = AutoTokenizer.from_pretrained(path, padding_side="left")
        model = AutoModelForCausalLM.from_pretrained(path, dtype=self.torch.float32).eval()
        yes = self.tokenizer.convert_tokens_to_ids("yes")
        no = self.tokenizer.convert_tokens_to_ids("no")
        # Only the two rows of the output layer the score needs: [no, yes].
        self.head = model.lm_head.weight[[no, yes]].detach().clone()
        self.body = model.model
        del model
        if half:
            half_storage(self.body, self.torch)
        _release()
        self.half = half
        self.threads = threads
        self.prefix = self.tokenizer.encode(self.PREFIX, add_special_tokens=False)
        self.suffix = self.tokenizer.encode(self.SUFFIX, add_special_tokens=False)
        self.max_tokens = max_tokens
        self.batch = batch

    def score(self, query: str, documents: list, instruction: Optional[str], deadline: Deadline) -> list:
        torch = self.torch
        torch.set_num_threads(self.threads)  # per calling thread
        instruction = instruction or self.DEFAULT_INSTRUCTION
        room = self.max_tokens - len(self.prefix) - len(self.suffix)
        texts = [f"<Instruct>: {instruction}\n<Query>: {query}\n<Document>: {d}" for d in documents]
        order = sorted(range(len(texts)), key=lambda i: len(texts[i]))
        scores = [0.0] * len(texts)
        for k in range(0, len(order), self.batch):
            deadline.check()
            idx = order[k:k + self.batch]
            enc = self.tokenizer([texts[i] for i in idx], padding=False, truncation="longest_first",
                                 return_attention_mask=False, max_length=room)
            ids = [self.prefix + x + self.suffix for x in enc["input_ids"]]
            enc = self.tokenizer.pad({"input_ids": ids}, padding=True, return_tensors="pt")
            with torch.inference_mode():
                last = self.body(**enc).last_hidden_state[:, -1]
                logits = last @ self.head.T
                p = torch.nn.functional.softmax(logits.float(), dim=-1)[:, 1]
            for j, i in enumerate(idx):
                scores[i] = float(p[j])
        return scores


class Extractor:
    """GLiNER2.5 multi: entities (with their spans and confidence), classification and relations, per text."""

    def __init__(self, models_dir: str, name: str, threads: int, max_chars: int, batch: int):
        self.torch = _torch(threads)
        self.threads = threads
        from gliner2 import AutoExtractor

        path = os.path.join(models_dir, name)
        self.repo = _manifest(models_dir).get(name, {}).get("repo", name)
        self.model = AutoExtractor.from_pretrained(path, map_location="cpu")
        self.model.eval()
        _release()
        self.half = False
        self.max_chars = max_chars
        self.batch = batch

    def run(self, texts: list, entities, classify: Optional[dict], relations: Optional[list], threshold: float,
            deadline: Deadline) -> list:
        self.torch.set_num_threads(self.threads)  # per calling thread
        out = []
        for text in texts:
            deadline.check()
            t = text[: self.max_chars]
            r = {}
            if entities:
                got = self.model.extract_entities(t, entities, threshold=threshold, include_confidence=True, include_spans=True)
                r["entities"] = got.get("entities", got)
            if classify:
                r["classification"] = self.model.classify_text(t, classify, include_confidence=True)
            if relations:
                got = self.model.extract_relations(t, relations, threshold=threshold, include_confidence=True, include_spans=True)
                r["relations"] = got.get("relation_extraction", got)
            out.append(r)
        return out


class Registry:
    """The models this process serves, by role ("embed", "rerank", "gliner"); None until loaded, an error when one failed."""

    def __init__(self):
        self.models = {}
        self.errors = {}
        self.loading = set()

    def get(self, role: str):
        return self.models.get(role)

    def ready(self, enabled) -> bool:
        return all(r in self.models for r in enabled)

    def load(self, settings) -> None:
        makers = {
            "embed": lambda: Embedder(settings.models_dir, settings.embed, settings.threads, settings.embed_max_tokens, settings.embed_batch,
                                      "embed" in settings.half),
            "rerank": lambda: Reranker(settings.models_dir, "rerank", settings.threads, settings.rerank_max_tokens, settings.rerank_batch,
                                       "rerank" in settings.half),
            "gliner": lambda: Extractor(settings.models_dir, "gliner", settings.threads, settings.gliner_max_chars, settings.gliner_batch),
        }
        for role in settings.enabled:
            if role not in makers:
                self.errors[role] = "unknown model role"
                continue
            self.loading.add(role)
            try:
                self.models[role] = makers[role]()
            except Exception as e:  # a model that fails to load leaves the others serving; health says why
                self.errors[role] = f"{type(e).__name__}: {e}"
            finally:
                self.loading.discard(role)
