<h1><picture><source media="(prefers-color-scheme: dark)" srcset="docs/images/brand/scourjet-logo-dark.svg"><img alt="ScourJet" src="docs/images/brand/scourjet-logo.svg" width="263"></picture></h1>

Describe the list you need in plain words, "climate tech startups in Germany, with city, founding year and website"
or "restaurants in Marrakech with a phone number", and ScourJet plans the search, reads the web and hands you a
verified dataset: a table where every value carries the page it came from, checked before it is kept, and kept fresh
by running the search again on a schedule and showing what changed.

![The demo search: 40 research papers in a table; the selected value shows the page it came from](docs/images/demo-rows.png)

ScourJet 1.0 is a **beta**. It runs on your own machine, on your own keys. It is built on Taphra
([github.com/taphra/taphra](https://github.com/taphra/taphra), [taphra.dev](https://taphra.dev)).

<!-- From docs/self-hosted/README-quickstart.md: keep the two the same. -->
## Run it on your own machine

ScourJet 1.0 beta runs as one Docker container on Linux. You need Docker Engine with Compose 2.20 or later, 2 GB of
memory, 3 GB of free disk for Docker, and providers of your own: an AI (**Anthropic**, **OpenAI**, or an
OpenAI-compatible endpoint such as a model on your own machine, OpenRouter or Groq) and a way to read the web (one
**Ujeebu** key for search and pages; Ujeebu makes ScourJet. Or the page and search APIs you already use: ScrapingBee,
ZenRows, Zyte API, ScraperAPI, Firecrawl or Bright Data for pages, Serper, SerpApi, ScrapingBee, Firecrawl or Bright Data
for search, and the built-in fetcher for pages at no cost).
The keys go in the browser, not the terminal, and you can add them
after a first look at the demo search.

**Install** with one command:

```sh
curl -fsSL https://scourjet.com/install.sh | sh
```

`https://scourjet.com/install.sh` sends to `install.sh` on the newest release on GitHub. To pin this version, use the
release's own address instead:

```sh
curl -fsSL https://github.com/ujeebu/scourjet/releases/download/v1.0.0-beta.2/install.sh | sh
```

Piping to `sh` trusts scourjet.com and the release host with what runs on your machine. To read it first: from the
[release page](https://github.com/ujeebu/scourjet/releases/tag/v1.0.0-beta.2), download `install.sh` and `SHA256SUMS`,
then:

```sh
sha256sum -c SHA256SUMS --ignore-missing
less install.sh
sh install.sh
```

The installer checks the machine, downloads the release's source and checks it against the checksum built into the
installer (a download that differs is refused), builds the image on your machine (a few minutes the first time), writes
`~/scourjet` (`compose.yaml` and a private `.env` with new secrets), starts ScourJet on `127.0.0.1:8080` and prints a
one-time setup link. Open it, choose the admin password, add your keys (or **Later**), and open the demo. From a clone,
`sh deploy/selfhost/install.sh` builds the clone instead. `sh install.sh --dry-run` shows what it would do and changes
nothing; `--port`, `--dir` and `--public-url` (behind a TLS reverse proxy) are the options you are most likely to need.

Day to day, from `~/scourjet`: `docker compose ps`, `docker compose logs -f app`, `docker compose stop` and `start`. To
upgrade, run the newer release's `install.sh` again: it backs your data up first. Backup, restore, the reverse proxy
and the uninstall are in [docs/self-hosted/install.md](docs/self-hosted/install.md).

Nothing leaves the machine but your providers' calls, Ujeebu's public site guides once a day once you have added a
Ujeebu key, and the free data APIs a search uses: no telemetry, no update check. Your install's `/privacy` page lists
each one.
<!-- End of docs/self-hosted/README-quickstart.md. -->

![Setup's last step: open the demo, or start a first search](docs/images/setup-finish.png)

## Requirements

| | |
|---|---|
| System | Linux, 64-bit: x86-64 or ARM64 (other systems are unverified: [docs/self-hosted/install.md](docs/self-hosted/install.md#other-systems)) |
| Docker | Docker Engine with the Compose plugin 2.20 or later, on the same machine |
| Memory | 2 GB (the container is capped at 1.5 GB: one search pass at a time) |
| Disk | 3 GB free where Docker keeps its images, plus room for your data |
| Accounts | an AI (an Anthropic or OpenAI key, or an OpenAI-compatible endpoint) and a way to read pages (a Ujeebu key, or the built-in fetcher), all yours: [docs/self-hosted/providers.md](docs/self-hosted/providers.md) |

To work on the code without Docker: PHP 8.4 with `mbstring`, `intl`, `zip`, `pcntl`, `gd` and `pdo_sqlite`, and
Composer ([CONTRIBUTING.md](CONTRIBUTING.md)).

## What the beta supports

- **Providers**, each with your own key, chosen per role (web search, page reading, JavaScript pages, crawl, the AI
  planner and the AI reader), each role trying its providers in your order: Ujeebu (every data role, the recommended
  default), Serper (web, maps and news search), SerpApi (web, news, maps, jobs and videos search), ScrapingBee (pages,
  JavaScript pages, web and news search), ZenRows, Zyte API and ScraperAPI (pages and JavaScript pages), Firecrawl (pages,
  JavaScript pages, web and news search), Bright Data (pages and JavaScript pages through its Web Unlocker API; web, news,
  maps and videos search through its SERP API), the built-in fetcher (plain HTTP from your machine, robots.txt kept to),
  Anthropic, OpenAI, and any OpenAI-compatible endpoint (Ollama, LM Studio, vLLM, OpenRouter, Groq, Mistral, Together,
  Gemini's compatibility endpoint). What each does, costs and sends where:
  [docs/self-hosted/providers.md](docs/self-hosted/providers.md).
- **Data sources**: 18 public data APIs (TED, OpenAlex, arXiv, Wikidata, France's company registry, package registries and
  more), read as structured records when a search fits them, each turned on or off in Settings > Data sources:
  [docs/self-hosted/data-sources.md](docs/self-hosted/data-sources.md).
- **Site guides** (how to read a given site well): 20 ship with ScourJet; with a Ujeebu key, Ujeebu's full public list
  syncs every day.
- **Searches** described in plain words. A new search first asks you up to three questions where the request leaves
  something open, before it searches or plans (on by default; `SJ_FEATURES_OFF=understand_first` in `.env` turns it
  off: [docs/self-hosted/install.md](docs/self-hosted/install.md#settings)). It is planned before it runs (you see the
  plan, its columns and its sources, and click Proceed), with a source for every value, a check before a row is kept,
  scheduled repeats that find more and show what changed, and exports to CSV and Excel (the confirmed rows, or every
  row with a column saying whether it is confirmed).
- **One install, one admin**: a local password, no user accounts, on `127.0.0.1` unless you put a TLS reverse proxy in
  front of it.

![The demo search's plan: what one row is, its columns, its sources and how pages are read](docs/images/demo-plan.png)

## Costs

ScourJet is free. The searches spend your own providers' credits, billed to you by them, at their prices (a model on
your own machine and the built-in fetcher cost nothing; an endpoint whose rates you have not set is counted in tokens).
Planning a search spends a little AI before the plan card appears; the passes that read the web spend nothing until
you read the plan and click Proceed. Settings holds a monthly AI limit, ScourJet's own check before each AI step (setup
suggests 10 dollars; set a limit at your AI provider too). The demo search used no key and spent nothing.

## Privacy

Your searches, rows, runs, settings and keys stay on your machine, in a Docker volume. ScourJet sends the request and
the pages it reads to your AI provider (none with a model on your own machine), and the search queries and page addresses to your
search and page providers, with your keys; it sends nothing to us: no telemetry, no usage statistics, no update check. Every install has a `/privacy` page that lists everything
that leaves the machine and when. Recordings of the AI's calls are kept on the machine for 90 days. More in
[docs/self-hosted/install.md](docs/self-hosted/install.md) and [SECURITY.md](SECURITY.md).

## Hosted edition

A hosted edition of ScourJet, built on this same code, runs at [scourjet.com](https://scourjet.com).

## Licence

- The engine, the web app, the workers and the tests: **AGPL-3.0-only** ([LICENSE](LICENSE)). Running a changed
  version as a service for others asks you to offer them its source.
- The data-API descriptions, the recipe format with the starter set of site recipes, and the SDKs: **Apache-2.0**
  ([LICENSE-APACHE](LICENSE-APACHE)), free to reuse in any program.
- [Taphra](https://github.com/taphra/taphra), the framework it is built on, is a separate package under **MIT**:
  Composer installs it from Packagist (`taphra/taphra`), and it is not stored in this repository.

Copyright (C) 2026 Prodacity LLC. [LICENSING.md](LICENSING.md) lists which licence covers which path, and the names
and logos, which the licences do not cover.

## Contributing

Issues and pull requests are welcome; [CONTRIBUTING.md](CONTRIBUTING.md) says how to set up, test and send a change.
Before your first pull request is merged you sign the [Contributor License Agreement](docs/legal/CLA.md), once, by
replying to the CLA bot on the pull request. Everyone taking part follows the [Code of Conduct](CODE_OF_CONDUCT.md).

## Security

Please report a vulnerability by email to [support@ujeebu.com](mailto:support@ujeebu.com), not in a public issue:
[SECURITY.md](SECURITY.md) says what to send and how to run ScourJet safely. A self-hosted install has one admin
password and no other accounts: keep it on `127.0.0.1`, or behind your own TLS reverse proxy.
