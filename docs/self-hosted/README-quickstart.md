<!-- The self-hosted quickstart, included in README.md as it is (keep the two the same). The full page is docs/self-hosted/install.md. -->

## Run it on your own machine

ScourJet 1.0 beta runs as one Docker container on Linux. You need Docker Engine with Compose 2.20 or later, 2 GB of
memory, 3 GB of free disk for Docker, and providers of your own: an AI (**Anthropic**, **OpenAI**, or an
OpenAI-compatible endpoint such as a model on your own machine, OpenRouter or Groq) and a way to read the web (one
**Ujeebu** key for search and pages; Ujeebu makes ScourJet. Or the page and search APIs you already use: ScrapingBee,
ZenRows, Zyte API, ScraperAPI or Firecrawl for pages, Serper, SerpApi, ScrapingBee or Firecrawl for search, and the
built-in fetcher for pages at no cost).
The keys go in the browser, not the terminal, and you can add them
after a first look at the demo search.

**Install** with one command:

```sh
curl -fsSL https://scourjet.com/install.sh | sh
```

`https://scourjet.com/install.sh` sends to `install.sh` on the newest release on GitHub. To pin this version, use the
release's own address instead:

```sh
curl -fsSL https://github.com/ujeebu/scourjet/releases/download/v1.0.0-beta.1/install.sh | sh
```

To check it before it runs, download `install.sh` and `SHA256SUMS` from the
[release page](https://github.com/ujeebu/scourjet/releases/tag/v1.0.0-beta.1), then:

```sh
sha256sum -c SHA256SUMS --ignore-missing
less install.sh
sh install.sh
```

Piping to `sh` trusts scourjet.com and the release host with what runs on your machine. To read it first: from the
[release page](https://github.com/ujeebu/scourjet/releases/tag/v1.0.0-beta.1), download `install.sh` and `SHA256SUMS`,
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
