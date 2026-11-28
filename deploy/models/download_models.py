"""Downloads the sidecar's models from Hugging Face at image build time (public models, no token), each at a pinned
revision, into /models/<name>. Run once by the Dockerfile; the running service never reaches the network (HF_HUB_OFFLINE).

    python download_models.py [--only=embed,rerank,gliner,embed_small] [--target=/models]
"""
import argparse
import json
import os

from huggingface_hub import snapshot_download

# name -> (repo, revision, files kept). Revisions are the repositories' commits on 2026-11-25; change them on purpose only.
MODELS = {
    "embed": ("Qwen/Qwen3-Embedding-0.6B", "97b0c614be4d77ee51c0cef4e5f07c00f9eb65b3",
              ["*.json", "*.txt", "model.safetensors", "1_Pooling/*"]),
    "rerank": ("Qwen/Qwen3-Reranker-0.6B", "e61197ed45024b0ed8a2d74b80b4d909f1255473",
               ["*.json", "*.txt", "model.safetensors"]),
    "gliner": ("fastino/gliner2.5-multi-v1", "7b005274e82da37dcf1f5fd9d6a2ef413c6a004c",
               ["*.json", "model.safetensors", "encoder_config/*", "*.model"]),
    # The smaller multilingual embedder, the fallback when Qwen3-Embedding is too slow for a box (SJM_EMBED=embed_small).
    "embed_small": ("intfloat/multilingual-e5-small", "614241f622f53c4eeff9890bdc4f31cfecc418b3",
                    ["*.json", "model.safetensors", "sentencepiece.bpe.model", "1_Pooling/*"]),
}


def main() -> None:
    p = argparse.ArgumentParser()
    p.add_argument("--only", default=",".join(MODELS))
    p.add_argument("--target", default="/models")
    a = p.parse_args()
    manifest = {}
    for name in [n.strip() for n in a.only.split(",") if n.strip()]:
        repo, rev, patterns = MODELS[name]
        path = os.path.join(a.target, name)
        snapshot_download(repo_id=repo, revision=rev, local_dir=path, allow_patterns=patterns)
        manifest[name] = {"repo": repo, "revision": rev, "path": path}
        print(f"{name}: {repo}@{rev[:10]} -> {path}", flush=True)
    with open(os.path.join(a.target, "manifest.json"), "w") as f:
        json.dump(manifest, f, indent=2)


if __name__ == "__main__":
    main()
