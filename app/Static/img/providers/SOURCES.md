# Provider icons

The icons shown beside a provider's name in Settings, setup and the usage pages (`App\Lib\Settings\ProviderIcons`).
Each is a single-colour SVG drawn in `currentColor`, inlined into the page and hidden from screen readers: the provider's
name is always written beside it. The marks belong to their owners and are used only to identify their services; none
of them is covered by ScourJet's licences (see LICENSING.md, "Names and logos").

The files were reduced to their drawing: the title, role, sizes and colours were taken out, nothing else changed.

| File | Shows | Source | Licence |
|---|---|---|---|
| `ujeebu.svg` | Ujeebu | Ujeebu's emblem, from Ujeebu's site assets (the same mark as `app/Static/img/ujeebu-mark.png`) | Ujeebu's own mark (Prodacity LLC) |
| `anthropic.svg` | Anthropic | Simple Icons 16.38.1, `icons/anthropic.svg` (https://simpleicons.org) | CC0 1.0 |
| `openai.svg` | OpenAI | Lobe Icons, `@lobehub/icons-static-svg` 1.106.0, `icons/openai.svg` (https://github.com/lobehub/lobe-icons) | MIT, notice below |
| `ollama.svg` | Ollama (an endpoint preset) | Simple Icons 16.38.1, `icons/ollama.svg` | CC0 1.0 |
| `lmstudio.svg` | LM Studio (an endpoint preset) | Simple Icons 16.38.1, `icons/lmstudio.svg` | CC0 1.0 |
| `vllm.svg` | vLLM (an endpoint preset) | Simple Icons 16.38.1, `icons/vllm.svg` | CC0 1.0 |
| `openrouter.svg` | OpenRouter (an endpoint preset) | Simple Icons 16.38.1, `icons/openrouter.svg` | CC0 1.0 |
| `groq.svg` | Groq (an endpoint preset) | Lobe Icons, `@lobehub/icons-static-svg` 1.106.0, `icons/groq.svg` | MIT, notice below |
| `mistral.svg` | Mistral (an endpoint preset) | Simple Icons 16.38.1, `icons/mistralai.svg` | CC0 1.0 |
| `together.svg` | Together (an endpoint preset) | Lobe Icons, `@lobehub/icons-static-svg` 1.106.0, `icons/together.svg` | MIT, notice below |
| `gemini.svg` | Gemini's compatibility endpoint (an endpoint preset) | Simple Icons 16.38.1, `icons/googlegemini.svg` | CC0 1.0 |
| `search.svg` | Serper | Drawn for ScourJet: a neutral search glyph. Serper publishes no logo licence, so its own mark is not used | AGPL-3.0, with the app |
| `listsearch.svg` | SerpApi | Drawn for ScourJet: a neutral glyph of a results list. The provider's own mark is not used | AGPL-3.0, with the app |
| `hexagon.svg` | ScrapingBee | Drawn for ScourJet: a neutral hexagon. The provider's own mark is not used | AGPL-3.0, with the app |
| `rows.svg` | ZenRows | Drawn for ScourJet: a neutral glyph of rows. The provider's own mark is not used | AGPL-3.0, with the app |
| `braces.svg` | Zyte API | Drawn for ScourJet: a neutral glyph of braces. The provider's own mark is not used | AGPL-3.0, with the app |
| `code.svg` | ScraperAPI | Drawn for ScourJet: a neutral glyph of angle brackets. The provider's own mark is not used | AGPL-3.0, with the app |
| `flame.svg` | Firecrawl | Drawn for ScourJet: a neutral flame glyph. The provider's own mark is not used | AGPL-3.0, with the app |
| `sun.svg` | Bright Data | Drawn for ScourJet: a neutral glyph of a sun. The provider's own mark is not used | AGPL-3.0, with the app |
| `globe.svg` | The built-in fetcher | Drawn for ScourJet | AGPL-3.0, with the app |
| `plug.svg` | An OpenAI-compatible endpoint, and any provider without an icon | Drawn for ScourJet | AGPL-3.0, with the app |

To add one: take it from a source whose licence allows it (Simple Icons, Lobe Icons, or the provider's own brand page),
keep only its drawing, add its row here and its key in `ProviderIcons::FILES`; `test/Settings/ProviderIconsTest.php`
holds every file to these rules.

## Lobe Icons licence

MIT License

Copyright (c) 2023 LobeHub

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
