# Data sources

Some sources hold the rows a search wants as structured records behind a public API: procurement notices, research
papers, companies of a national registry, software packages. ScourJet reads them as **data sources**: a search asks the
API with typed filters and gets records, with no page to read and no AI to read it, then checks each record as any row.
Each source is a file of data, `app/Config/data_apis/<id>.json`; ScourJet 1.0 ships 18 of them.

This page, like the description files, is under the Apache License 2.0 ([LICENSE-APACHE](../../LICENSE-APACHE)): copy
the format into any program.

## Choosing your sources

**Settings > Data sources** lists every source this install ships, by name, each with its switch, what one record is,
its terms in plain words (its storage rules under "Storage and terms", with a link to the source's own terms) and, for a
source that takes a key, its key. A search box narrows the list.

- A source that takes **no key** is on by default.
- A source that **needs a key** (GitHub, YouTube) is on once its key is set, in Settings or in its environment
  variable. Its switch waits for the key; typing a key turns its source on.
- A source with an **optional key** (OpenAlex) is on without one and uses the key when you set it.
- What you switch stays as you set it. Saving a switch back to its default keeps nothing, so the source follows its key
  again.

The planner is offered only the sources that are on, and only those that fit the search: its kind of row or its words
match the source's, and its place is in the source's coverage. The plan check leaves out a source that is off ("Left out
TED: it is off in Settings > Data sources, or its key is not set"), the plan card lists none, and a run refuses one turned
off after its plan was made: nothing is asked of it.

**Respecting each source's terms is up to you on your own install.** ScourJet keeps what the descriptions say a source
asks (below) and never maps a person's contact data, but your use of the rows is yours.

## Keys

A key is kept in `<storage>/settings/default.json` (mode 600, as the provider keys are) and never shown back, only its last
four characters. At each start of a process ScourJet puts it in the variable the source's description names, where the
source reads it as a call leaves, only over https and only to the source's own host; it is never in a run's recording, a
notice or a log. A key set in that variable by hand works as well; one typed in Settings wins over it.

| Source | Variable | Needed | What to create |
|---|---|---|---|
| GitHub | `SJ_GITHUB_TOKEN` | required | a fine-grained personal access token with public read only (no scope): 30 searches a minute, 5,000 other calls an hour |
| YouTube | `SJ_YOUTUBE_API_KEY` | required | a YouTube Data API v3 key of one Google Cloud project, restricted to that API and your server's address |
| OpenAlex | `SJ_OPENALEX_API_KEY` | optional | a free OpenAlex key: its own daily budget instead of the one shared by every caller on your address |

## What a call costs

Every shipped source is free: a call costs nothing, and the planner's tool list says "Free (no credit)". A paid source
(none ships yet) says its own price in its description (`cost.paid`, below): its calls are billed by the provider to your
key, at that price, and ScourJet shows it beside the source ("$0.002 a call, its own price") and counts it in dollars.
ScourJet adds nothing.

## The use of the data

With the parked switch `data_api_terms` on (`SJ_PARKED_ON=data_api_terms`), each search's Advanced setup has a **Use of the
data** choice, read against each source's terms before a plan and again before each run:

| Choice | What a source's terms then decide |
|---|---|
| For my own use (the default) | values from a source with an age limit are cleared once they expire |
| For sales prospecting | as your own use, and a record a source drops for prospecting is no row: a French unit that opposes commercial prospecting (Recherche d'entreprises, RGPD art. 21) |
| Kept and refreshed | a source with an age limit is read again before its values expire |
| Kept as it is, not refreshed | no source with an age limit |
| Sold or redistributed | no source whose terms forbid resale (YouTube); a French unit that opposes prospecting is no row; a field marked `no_resale` (Europe PMC's abstracts) stays out |

For your own use, a French unit that opposes prospecting is kept, its flag in its column ("opposes commercial
prospecting"). A source left out for its terms is said on the plan card, and its records' own pages are read instead.
With the switch off, nothing of this applies and every search is for your own use.

## The sources

| Source | One record | Its terms, in short | Key |
|---|---|---|---|
| App Store | an iPhone or iPad app, with its developer, price, rating and genre | no artwork or preview mapped; nothing said on storing search metadata | none |
| Apple Podcasts | a podcast, with its feed, host, genre and episode count | no artwork or preview mapped; nothing said on storing search metadata | none |
| arXiv | an e-print, with its authors, abstract, categories and submission day | metadata CC0; e-prints linked, never stored; never presented as endorsed by arXiv | none |
| ClinicalTrials.gov | a clinical study, with its conditions, phase, status, sponsor and sites | US government data; credit "ClinicalTrials.gov" in exports; no contact or investigator asked for | none |
| Europe PMC | a biomedical or life-science publication, with its MeSH terms and citations | credit "Europe PMC" in exports; abstracts are their publishers' (`no_resale`) | none |
| GitHub | a public repository, with its stars, licence, language and topics | repository data may be stored; no person's data described | required |
| Hugging Face datasets | a public dataset, with its task, languages, licence and downloads | metadata may be stored; each dataset's own licence is a column | none |
| Hugging Face models | a public model, with its task, library, licence, size and downloads | metadata may be stored; each model's own licence is a column | none |
| npm | a public package, with its licence, downloads and dependents | "unreasonable volume" banned; no maintainer's e-mail mapped | none |
| Open Library | a book (a work), with its authors, first year and subjects | no copyright asserted on its records, no credit asked; bulk use goes to its dumps | none |
| OpenAlex | a research work, with its authors, venue, year and DOI | CC0 | optional |
| Packagist | a public PHP package, with its downloads and stars | no terms published; a contact User-Agent and polite pacing | none |
| Recherche d'entreprises | a French company, association or public body (its SIREN), with its activity code, legal form, size and status | Licence Ouverte 2.0; credit "Annuaire des Entreprises (Sirene, RNE)" in exports; masked persons and sole traders give no row; offered only to a search whose place is in France | none |
| RubyGems | a public gem, with its licences and downloads | nothing said on reusing metadata; no bulk activity | none |
| TED | an EU public procurement notice, with its buyer, deadline and value | notices freely reused, commercial use included | none |
| Wikidata | a notable organisation, place or event, with its website and town; never a person | CC0 | none |
| WordPress.org plugins | a plugin, with its active installs, rating and compatibility | no terms published; its author (a person) never mapped | none |
| YouTube | a channel, with its subscribers, videos, views and country | not for resale; refreshed or removed within 30 days; credit "YouTube" in cells and exports | required |

Each description's `terms` block holds the full wording and the documents it was read from, with the day it was checked.

## The description format (format 1)

A source is one JSON file, read and checked when ScourJet starts (a file that misses a part or names an unknown type is
refused, never half read).

| Part | What it says |
|---|---|
| `format`, `id`, `version`, `owner`, `name`, `title`, `docs` | the format (1), the source's id (`[a-z][a-z0-9_]`, lower case), the description's version (kept with every row it gives), who keeps it, its name and title, its documentation |
| `record` | what one record is (`kind`), its `id` field, its own `page` (a template of its fields: the row's source), whether that page may be read (`page_readable`), the field its name comes from (`identity`), values derived from its fields (`derive`), its identity keys (`keys`: `doi:{doi}`), and the records that give no row (`drop`: `{"when": {path: [values]}, "why": words, "use": [uses]}`; with `use`, only for a search whose use of the data is one of them) |
| `fits` | the words of requests it fits (`words`, any language) |
| `coverage` | the countries its records cover (ISO alpha-2; none: any place), in words (`about`), and `place_required` for a national registry |
| `key` | its key, when it takes one: the variable it is read from (`env`), whether a call needs it (`required`), how it is sent (`header` or `param`), the hosts it may go to (`hosts`), and what to create (`about`) |
| `request` | how a call is made: `method`, an https `url`, `headers`, a POST's `body` or a GET's `params` as templates (`{query}`, `{fields}`, `{limit}`, `{page}`, `{offset}`, `{token}`, `{template:<name>}`), and the filters a request needs one of (`query.needs_one_of`) |
| `response` | `format` (`json` or `xml`), where the records are (`records`), the total (`total`), the next page's token (`next`), an error's words (`error`, `error_type`) |
| `paging` | `page_size`, `max_page_size`, `max_records`, `style` (`page_number`, `offset`, `token` or `none`), `first_token` |
| `limits` | `min_interval_ms` between two calls, and `retry` (`on`, `times`, `backoff_seconds`, `max_wait_seconds`) |
| `cost` | `credits_per_call` (0 for a free source), and for a paid one `paid`: `{"per": "call" or "record", "price": 0.002, "unit": "USD"}`, the provider's own price in its own unit |
| `details` | second calls that complete a page's records (by batch of ids, or one a record), asked only when a column takes one of their fields |
| `filters` | the typed filters the planner fills: `codes`, `countries`, `date_range`, `choice`, `text`, `terms`, `number_range` |
| `fields` | each field a record may give a column: `from`, `type` (`text`, `country`, `date`, `money`, `label`, `codes`, `url`, `number`, `phone`, `email`), its `columns` words; a `phone` or `email` field is only an organisation's published contact (`"contact": "organisation"`), never a person's; `suppress_when` (an opt-out flag) and `no_resale` |
| `place` | the fields that place a record (`country`, `city`) |
| `terms` | what its terms ask: `max_age_days` or `max_age_hours`, `attribution` (`{text, where}`: `cell`, `export`), `no_resale`, `share_alike` (`ODbL-1.0`, `CC-BY-SA-4.0`), `storage` in words, `checked` and `docs` |

The shipped files are the examples to start from: `ted.json` (a POST of an expert query), `openalex.json` (a GET with
an optional key), `wikidata.json` (a SPARQL template), `recherche_entreprises.json` (a national registry with its
opt-out rules).

### Adding your own

Today a new source is a new file in `app/Config/data_apis/`, under the Apache License 2.0, with its tests: open a pull
request ([CONTRIBUTING.md](../../CONTRIBUTING.md)). **Loading your own files from a folder of your own, outside the tree,
comes in 1.1**; until then a file you add to the tree is lost at the next update.
