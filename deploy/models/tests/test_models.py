"""The real models on CPU, as the image holds them: each answers in its shape and reads the obvious cases right. Slow (loads
the models): run only with SJM_REAL=1, inside the image.

    docker run --rm -e SJM_REAL=1 scourjet-models:dev python -m pytest -q tests/test_models.py
"""
import os

import pytest

from sjmodels.limits import Deadline

pytestmark = pytest.mark.skipif(os.environ.get("SJM_REAL") != "1", reason="loads the real models: SJM_REAL=1")

MODELS = os.environ.get("SJM_MODELS_DIR", "/models")
INSTR = "Given the name of an entity in a list, find the same entity written another way (another language or script, a short or long form, a brand or its legal name)"


def test_the_embedder_puts_one_entity_written_two_ways_closer_than_two_entities():
    from sjmodels.backends import Embedder

    e = Embedder(MODELS, "embed", 4, 128, 8, half=True)
    v = e.embed(["geranium", "geranium restaurant", "noma", "university of tokyo", "東京大学", "ichiran shibuya", "一蘭 渋谷店"], INSTR, None,
                Deadline(300))
    assert v.shape == (7, 1024)
    assert float(v[0] @ v[1]) > float(v[0] @ v[2])
    assert float(v[3] @ v[4]) > 0.85  # a well-known name and its translation (measured 0.91)
    # A small shop's romanised name and its kanji are not close (measured 0.49, below "noma" at 0.60): the model alone
    # never makes them one; ModelDuplicates asks a key that agrees.
    assert float(v[5] @ v[6]) < 0.85


def test_the_reranker_scores_a_list_of_the_kind_above_an_unrelated_page():
    from sjmodels.backends import Reranker

    r = Reranker(MODELS, "rerank", 4, 512, 4, half=True)
    s = r.score("Yoga studios in Barcelona with address and website",
                ["The 15 best yoga studios in Barcelona\nAddresses and prices of every studio\nhttps://guide.test/yoga",
                 "The 20 best pizzas in Barcelona\nWhere to eat pizza\nhttps://pizza.test/"], None, Deadline(300))
    assert 0.0 <= s[1] < s[0] <= 1.0


def test_gliner_finds_the_person_a_testimonials_country_follows():
    from sjmodels.backends import Extractor

    g = Extractor(MODELS, "gliner", 4, 3000, 4)
    out = g.run(["“Airmeet enables seamless remote work.” Shivam A. Executive Assistant India “Airmeet enhances conferences.”"],
                ["company", "person"], None, None, 0.5, Deadline(300))
    people = [m["text"] for m in out[0]["entities"].get("person", [])]
    assert "Shivam A." in people
