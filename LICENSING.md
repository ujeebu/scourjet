# Licensing

ScourJet is open source. Most of it is under the GNU Affero General Public License, version 3 (AGPL-3.0); a few
parts that other programs are meant to reuse are under the Apache License 2.0. The framework it is built on, Taphra, is
a separate package under the MIT License: Composer installs it from Packagist (`taphra/taphra`), and it is not stored
in this repository ([THIRD-PARTY.md](THIRD-PARTY.md) lists it with the other dependencies).

Copyright (C) 2026 Prodacity LLC.

## Which licence applies where

| Path | Licence | Text |
|---|---|---|
| Everything not listed below: the engine and web app (`app/`), the workers and tools (`bin/`), the Go layer (`go/`), the optional models service (`deploy/models/`), the tests (`test/`) | AGPL-3.0-only | [LICENSE](LICENSE) |
| `app/Config/data_apis/*.json`: the data-API descriptions (how ScourJet reads a public data API, as data), and their documentation (`docs/self-hosted/data-sources.md`) | Apache-2.0 | [LICENSE-APACHE](LICENSE-APACHE) |
| `app/Config/knowledge/ujeebu/`: the recipe format (the shape of `recipes.json` and `sites.json`) and the starter set of site recipes in it, with the API description they come with (`swagger.json`) | Apache-2.0 | [LICENSE-APACHE](LICENSE-APACHE) |
| SDKs for ScourJet's API, wherever they are published | Apache-2.0 | [LICENSE-APACHE](LICENSE-APACHE) |
| Third-party files and data in the tree (the public suffix list, ISO and CLDR data, htmx, fonts, the provider icons in `app/Static/img/providers/`) | their own licences | [NOTICE](NOTICE), [THIRD-PARTY.md](THIRD-PARTY.md) and [app/Static/img/providers/SOURCES.md](app/Static/img/providers/SOURCES.md) |

The code that reads the Apache-2.0 files (the data-API runner, the recipe reader) is part of the engine and stays
under the AGPL-3.0. The Apache-2.0 files themselves may be copied into any program, open or closed, under the
Apache License's terms.

## What the AGPL-3.0 asks of you

You may use, study, change and share ScourJet. If you run a changed version of ScourJet as a service that other
people use over a network, the AGPL asks you to offer those people the source code of your version (section 13 of
the licence). Running it unchanged, or only for yourself, asks nothing more. Read [LICENSE](LICENSE) for the terms
that bind.

## Hosted extras

The hosted service at scourjet.com runs this code plus parts that are not in this repository (accounts and billing,
the hosted knowledge network with the full recipe library, partner integrations). Those parts are not covered by
these licences and are not published.

## Names and logos

The licences cover code and data, not trademarks. "ScourJet", "Ujeebu" and their logos (the files under
`app/Static/img/` except the other providers' marks in `app/Static/img/providers/`, `favicon.svg`,
`apple-touch-icon.*` and the logo files in `docs/images/brand/`) belong to Prodacity LLC. You may say that your work
is based on ScourJet, but do not use the names or logos in a way that suggests your version is ours or endorsed by us.

The other providers' names and marks shown in Settings and setup (Anthropic, OpenAI, Serper, SerpApi, ScrapingBee,
ZenRows, Zyte, ScraperAPI, Firecrawl, Bright Data, Ollama, LM Studio, vLLM, OpenRouter, Groq, Mistral, Together, Gemini) belong to their
owners. They are used only to identify those services,
and their use implies no endorsement. Where each icon comes from, and under which licence, is in
[app/Static/img/providers/SOURCES.md](app/Static/img/providers/SOURCES.md).

## Contributions

Contributions are accepted under a Contributor License Agreement: see [CONTRIBUTING.md](CONTRIBUTING.md).
