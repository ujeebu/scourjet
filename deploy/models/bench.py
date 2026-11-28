"""CPU latency and throughput of the sidecar's three models, through its HTTP API (what ScourJet's client sees).

    python bench.py [--url=http://127.0.0.1:8097] [--runs=5] [--only=embed,rerank,gliner]

Inputs are the sizes ScourJet sends: a row's identity line to embed (about 15 tokens), a search result's title, snippet and
address to rerank against a request (about 60 tokens), a passage of about 600 characters around a value for GLiNER.
"""
import argparse
import json
import statistics
import time
import urllib.request

NAMES = ["James Hoffmann", "Lance Hedrick", "Sprometheus", "European Coffee Trip", "Brian Quan", "Kyle Rowsell", "Coffee Kev",
         "Hoonhors", "Seattle Coffee Gear", "Whole Latte Love", "Tales from the Coffee Bar", "Morgan Eckroth", "Emilee Bryant",
         "The Real Sprometheus", "Coffee Chronicler", "Barista Hustle", "Dritan Alsela", "Artisti Coffee Roasters", "Hoffmann James",
         "Café Zimmer", "Kaffeemacher", "Koffie Kampioen", "Espresso Outlet", "Coffee with April", "Hoon Coffee", "Bean Ground"]
IDENTITY = [f"{n} | YouTube channel | espresso and coffee gear reviews | youtube.com/@{n.replace(' ', '').lower()}" for n in NAMES]
QUERY = "Yoga studios in Barcelona with address and website"
DOCS = [f"{t} - {s} https://{h}/" for t, s, h in [
    ("Best Yoga Studios in Barcelona 2026", "Our pick of the 15 best yoga studios in Barcelona: addresses, prices and class types for every level.", "timeout.com/barcelona"),
    ("SABDA Yoga Barcelona", "Yoga, Pilates and meditation in Eixample. Carrer de Muntaner 83B. Book a class online.", "sabdastudio.com"),
    ("Pizza in Barcelona: the 20 best", "Where to eat the best pizza in Barcelona, from Neapolitan to Roman al taglio.", "theinfatuation.com"),
    ("Yoga retreats Spain", "Week-long yoga retreats on the Costa Brava and in Mallorca, all inclusive.", "bookyogaretreats.com"),
    ("Iyengar Yoga Centre Barcelona", "Centre de ioga Iyengar de Barcelona, classes in Catalan, Spanish and English, Gràcia.", "iyengarbarcelona.com"),
] * 4]
PASSAGE = ("The only U.S. steakhouse to be B Corp certified, Hawksmoor opened its New York outpost in a landmarked building on "
           "East 22nd Street. Gage & Tollner, the Brooklyn oyster and chop house first opened in 1879, reopened in 2021 with "
           "its mirrored dining room intact. Stretch Pizza in the West Village serves pies made with a long-fermented dough. "
           "Customer story: \"Airmeet made our summit easy for 4,000 attendees.\" Shivam A., Executive Assistant, India. "
           "Chishuru, from one of the UK's greatest young chefs, serves West African food in Fitzrovia, London.")


def post(url, path, body, timeout=120):
    req = urllib.request.Request(url + path, data=json.dumps(body).encode(), headers={"Content-Type": "application/json"})
    t0 = time.perf_counter()
    with urllib.request.urlopen(req, timeout=timeout) as r:
        out = json.load(r)
    return (time.perf_counter() - t0) * 1000, out


def measure(url, path, body, items, runs):
    post(url, path, body)  # warm up
    ms = [post(url, path, body)[0] for _ in range(runs)]
    med = statistics.median(ms)
    return {"items": items, "median_ms": round(med, 1), "p90_ms": round(sorted(ms)[max(0, int(len(ms) * 0.9) - 1)], 1),
            "items_per_s": round(items / (med / 1000), 1)}


def main():
    p = argparse.ArgumentParser()
    p.add_argument("--url", default="http://127.0.0.1:8097")
    p.add_argument("--runs", type=int, default=5)
    p.add_argument("--only", default="embed,rerank,gliner")
    a = p.parse_args()
    only = set(a.only.split(","))
    out = {}
    if "embed" in only:
        out["embed, 1 text"] = measure(a.url, "/embed", {"texts": IDENTITY[:1]}, 1, a.runs)
        out["embed, 32 texts"] = measure(a.url, "/embed", {"texts": (IDENTITY * 2)[:32]}, 32, a.runs)
        out["embed, 128 texts"] = measure(a.url, "/embed", {"texts": (IDENTITY * 5)[:128]}, 128, a.runs)
    if "rerank" in only:
        out["rerank, 1 document"] = measure(a.url, "/rerank", {"query": QUERY, "documents": DOCS[:1]}, 1, a.runs)
        out["rerank, 20 documents"] = measure(a.url, "/rerank", {"query": QUERY, "documents": DOCS[:20]}, 20, a.runs)
    if "gliner" in only:
        labels = ["restaurant", "company", "person", "country", "city"]
        out["gliner entities, 1 passage"] = measure(a.url, "/gliner", {"texts": [PASSAGE], "entities": labels}, 1, a.runs)
        out["gliner entities, 8 passages"] = measure(a.url, "/gliner", {"texts": [PASSAGE] * 8, "entities": labels}, 8, a.runs)
    print(json.dumps(out, indent=2))
    print()
    print("| Call | Median ms | p90 ms | Items a second |")
    print("|---|---|---|---|")
    for k, v in out.items():
        print(f"| {k} | {v['median_ms']} | {v['p90_ms']} | {v['items_per_s']} |")


if __name__ == "__main__":
    main()
