# Providers

A self-hosted ScourJet runs on providers of yours. This page is the support contract of ScourJet 1.0: what each provider
does, what it needs, how ScourJet chooses between them, what a search costs on them, and what is not supported.

## Six roles, each an ordered list

A search uses up to six roles. Each role holds an ordered list of your **connections**: the first one is asked, and the
next one only when it fails.

| Role | What for | 1.0 providers | Without it |
|---|---|---|---|
| **Web search** | finds sources on the web | Ujeebu, Serper | a search reads only the pages its request names |
| **Page reading** | fetches the pages a search reads | Ujeebu, the built-in fetcher | a search cannot run |
| **JavaScript pages** | pages that draw their content with JavaScript | Ujeebu | those pages may read empty |
| **Site crawls** | reads a whole site, link by link | Ujeebu | a site is read page by page |
| **AI planner** | plans each search and decides between its sources | Anthropic, OpenAI, an OpenAI-compatible endpoint | a search cannot run |
| **AI reader** | reads the pages into rows and checks them | Anthropic, OpenAI, an OpenAI-compatible endpoint | a search cannot run |

A **connection** is one provider with its key (typed, or the name of an environment variable that holds it, one ending in
`_KEY` or `_TOKEN`), its address when it is not the provider's own, and its options (an endpoint's models and rates). You
can have several connections to one provider, each with its own key: two Ujeebu accounts, or two OpenRouter keys. The AI
roles hold a model with each connection, and the planner and the reader are chosen independently: Anthropic can plan
while a cheaper endpoint reads.

You set them in the browser. Setup's key step (`/first-run/keys`) offers **Recommended: Ujeebu and Anthropic** (two keys
cover all six roles) or **Choose providers**. Later, Settings has **Providers** (add, check, change or remove a
connection) and **Routing** (each role's order, the AI roles' models). A role never set by hand uses the default order:
Ujeebu first for the data roles, then Serper or the built-in fetcher; Anthropic, then OpenAI, then an endpoint for the AI.
Keys are kept in `<storage>/settings/default.json`, mode 600, and never shown back.

Settings says plainly what the install cannot do, as badges: "Web search unavailable", "Jobs search unavailable" (Serper
has no jobs search), "No JavaScript rendering", "Crawl unavailable". With no AI, or no way to read pages, new searches do
not start and the home page says what to add.

## The capability matrix

What each provider can do is one file, `app/Config/provider_adapters.json`. The planner is offered only the tools your
connections serve (with Serper: web, maps and news search; no jobs, no videos), and the same check is made again when a
run starts, so a plan never reaches a provider for something it does not serve.

| Provider | Roles | Search types | Key | Check (in setup and Settings) |
|---|---|---|---|---|
| Ujeebu | web search, page reading, JavaScript pages, site crawls | web, news, maps, jobs, videos | a Ujeebu key | free: your account and credits left (`GET /account`) |
| Serper | web search | web, maps, news | a Serper key | **uses one credit**: Serper has no free check, so the check runs one search, and its button says so |
| The built-in fetcher | page reading | | none | none needed |
| Anthropic | AI planner, AI reader | | an Anthropic key | free: lists your models (`GET /v1/models`), runs none |
| OpenAI | AI planner, AI reader | | an OpenAI key | free: lists your models (`GET /v1/models`), runs none |
| An OpenAI-compatible endpoint | AI planner, AI reader | | optional | free: lists the endpoint's models (`GET <address>/models`) and says whether yours are there |

Ujeebu is the recommended default (Ujeebu makes ScourJet). Some tools need it: a site's own search read with its recipe,
the site guides' recipes, crawls and page reveals. Without Ujeebu the planner is not offered them and every other tool
works. With a Ujeebu key, Ujeebu's public list of site guides syncs once a day; without one, the 20 that ship are used.

## Configurations tested

These run end to end on every change, offline (`test/SelfHosted/ProviderMatrixTest.php`: setup, the source plan and a run,
against stand-ins of each API in its own wire format, and a made-up site):

| Configuration | Web search | Pages | AI planner | AI reader | Keys |
|---|---|---|---|---|---|
| Recommended | Ujeebu | Ujeebu | Anthropic | Anthropic | Ujeebu, Anthropic |
| Independent | Serper | the built-in fetcher | OpenAI | OpenAI | Serper, OpenAI |
| Independent, local AI | Serper | the built-in fetcher | a local endpoint | a local endpoint | Serper |
| URL only | none | the built-in fetcher | a local endpoint | a local endpoint | none at all |
| Mixed roles | Serper, then Ujeebu | the built-in fetcher, then Ujeebu | Anthropic | a gateway (rates unknown) | Serper, Ujeebu, Anthropic, the gateway's |
| Ujeebu with OpenAI, or with a local endpoint | Ujeebu | Ujeebu | OpenAI / local | OpenAI / local | Ujeebu, the AI's |
| Serper, the fetcher, Anthropic | Serper | the built-in fetcher | Anthropic | Anthropic | Serper, Anthropic |

Each adapter also has contract tests (`test/SelfHosted/Contract/`) on recorded answers in its API's shape, with the
network blocked: success, an empty answer, a malformed one, a refused key, a rate limit, server errors, time-outs,
pagination, a stopped run, usage, and the fallback order. The tapes check ScourJet's side of each API; they cannot say
whether a provider is up today or has changed its API since.

## The AI

| Provider | Planner (default) | Reader (default) |
|---|---|---|
| Anthropic | `claude-sonnet-5-5` | `claude-haiku-5-5` |
| OpenAI | `gpt-6.2-sol` | `gpt-6-luna` |
| An OpenAI-compatible endpoint | its reader's, unless you name one | the one you name (required) |

- **The reader** reads every page and checks rows: it is asked by the hundred, so a small model. **The planner** plans each
  search: a few calls a search. Leave a model empty for the provider's default. A model of another provider's family (a
  Claude model on OpenAI) is refused.
- **Structured answers** are asked as each API takes them: Anthropic through a tool, OpenAI and an endpoint with the
  answer's JSON schema (strict mode only when the schema allows it). An answer that is not JSON of that schema fails that
  step plainly; nothing is guessed.
- **The content check** (the usage policy, before a search starts) runs only with an Anthropic connection. Without one it
  is off, and Settings says so.

### An OpenAI-compatible endpoint

One adapter covers a model on your own machine or network (Ollama, LM Studio, vLLM) and the gateways and providers that
speak OpenAI's Chat Completions: OpenRouter, Groq, Mistral, Together, Gemini's compatibility endpoint. You give it its
address (the one its paths follow, ending in `/v1` for most: `http://localhost:11434/v1` for Ollama), its key if it needs
one, the reader's model and optionally the planner's.

The protocol ScourJet uses, and the only one it promises:

- `POST <address>/chat/completions` with `model`, `messages`, `max_tokens` and `temperature`;
- a structured answer asked as `response_format` `json_schema`, or, for a server that takes no schema (Settings: "JSON mode
  only"), as `json_object` with the schema written into the instructions;
- the answer read from `choices[0].message.content`, its usage from `prompt_tokens` and `completion_tokens`;
- `GET <address>/models` for the check.

No tool calls, no streaming, no images, no reasoning settings. A model must still be good enough for its role: **a planner
model must produce plans that pass ScourJet's plan checks** (a plan that does not is replaced by a plainer default plan,
so a search still runs, less well), and **a reader model must produce rows that match the schema** (rows that do not are
not kept). Small local models may manage the reader and not the planner: plan with a hosted model and read locally.

## Pages and search

### Serper

Google results through Serper: web, maps (places with their address, phone, website and rating) and news. It has no
jobs or videos search: the planner is not offered them, and a request for one goes to the next web search connection
(Ujeebu), or, with none, fails saying no search provider of this install serves it.

### The built-in fetcher

Plain HTTP from this machine, free, with no key. Its rules:

- **robots.txt is kept to.** Before a site's first page it reads the site's `/robots.txt` (the rules for `ScourJet`, else
  for `*`; the longest matching rule decides) and never requests a page it disallows. A page robots.txt disallows is never
  sent to another provider instead. A site whose robots.txt cannot be read (a server error, a rate limit, a time-out) is not
  read for the rest of the run.
- **One request to a site every 2 seconds**, its robots.txt included.
- **Its user agent says what it is:** `Mozilla/5.0 (compatible; ScourJet/1.1; +https://github.com/ujeebu/scourjet)`.
- **The public web only.** It refuses private networks, this machine, link-local and cloud metadata addresses, and ports
  other than 80 and 443, checking each address just before it connects and pinning the connection to the address it
  checked; every redirect (at most 5) is checked the same way. `SCOURJET_FETCH_PRIVATE=1` lets it read your own network (an
  intranet site); the metadata addresses stay refused.
- **No JavaScript.** A page with no text without its JavaScript goes to the JavaScript pages role (Ujeebu) when you have
  one; without one it stays unread and the run log says why. A site that blocks plain requests (403, a bot check) goes to
  the next page reading connection.
- **At most 5 MB a page, 1,000 pages a run, GET only.** A page that failed is not asked again in the same run.

The hosted edition never uses it.

## Fallback and retries

- A role asks its connections **one at a time**, in order. Paid providers are never raced.
- **Rate limits** are waited out by the server's `Retry-After` when it sends one, else 1, 2 then 4 seconds, a bounded number
  of times (the AI: twice, waits of 20 seconds at most; pages and search: up to 60 seconds, then a cool-down of the
  provider). Past that, the next connection is asked.
- **A refused key** (401, 403) takes that connection out for the rest of the run, saying so in the run log.
- **Server errors and time-outs** go to the next connection. A time-out may still have been charged by the first provider:
  the run log says so when it sends the call on.
- **Between the page roles:** a page the built-in fetcher finds empty without its JavaScript goes to the JavaScript pages
  role; a page the JavaScript pages role cannot read goes to the page reading role's providers that run no JavaScript, read
  as it is (the run log says so).
- **Never sent to another:** a request a provider calls invalid (400, 404, 422), a search type no connection serves, a page
  robots.txt keeps out, an AI answer the model declined or cut at its limit.
- **A local model never hands your text to a cloud one.** An AI role that starts on a connection of your own network keeps
  to the local connections after it; Settings says so if you list a cloud one after it.

## Costs

ScourJet is free; each provider bills you directly, at its own prices. Nothing is marked up. Each attempt's own usage is
recorded: credits (Ujeebu), requests (Serper, the built-in fetcher's pages) and tokens (the AI). Unlike units are never
added together.

- **AI**: each call is priced from the API's own token counts at the model's rates in ScourJet's price table
  (`app/Lib/Harvester/Llm/ModelPrices.php`, US dollars per million tokens; for example, input and output:
  `claude-haiku-5-5` 0.10 and 0.50, `claude-sonnet-5-5` 2.00 and 10.00, `gpt-6-luna` 0.10 and 0.50, `gpt-6.2-sol` 2.00 and
  10.00). A model the table does not name is priced at its family's dearest row, so a cost is never under counted.
- **An endpoint** is priced at the rates you give it (Settings, Providers; 0 and 0 for a model on your own machine). With
  no rates its dollars are **unknown, not zero**: its tokens are counted, the run log says so, and each run is capped by
  tokens instead (`ai.unpriced_tokens_per_pass` in `app/Config/harvester.yml`, 3,000,000 by default).
- **Pages and search**: Ujeebu in credits and Serper in searches, each at your plan's rate: a credit's price depends on
  the plan, so set yours in `app/Config/providers.yml` (`usd_per_1000_*`, the price of a thousand credits or searches; the
  shipped figures are placeholders until you do); the built-in fetcher is free.
- **Limits**: the plan card says what a run is expected to cost before you click Proceed. Each search has its credit, time
  and run limits, each run an AI cap, and Settings a monthly AI limit that blocks new runs once this month's AI spend
  reaches it. These are ScourJet's own checks: set a spending limit at each provider too.

## Not supported in 1.0

- **Providers coming in 1.1**: ScraperAPI, Firecrawl, Zyte API, Bright Data, Playwright and Chromium (a browser of your
  own), Brave Search, SearXNG, and Gemini's native API (its OpenAI-compatible endpoint works now). They are not offered
  anywhere until they ship.
- **Logins, CAPTCHAs and browser actions** (clicking, scrolling, filling forms) on the sites a search reads, by any provider.
- **Jobs and videos search without Ujeebu.**
- **JavaScript pages and crawls without Ujeebu.**
- **An endpoint's tool calls, streaming, images or reasoning settings**, and any AI API that is neither Anthropic's,
  OpenAI's nor OpenAI-compatible Chat Completions.

## Privacy

What goes where (also on your install's `/privacy` page):

- **Your AI connections** get the request, your notes and messages, the text of the pages a search reads and the rows it
  checks. Anthropic and OpenAI are in the United States; a gateway is wherever it is. A model on your own machine or
  network keeps all of it there.
- **Your web search connections** get the search queries; **your page connections** the addresses of the pages to read.
- **The sites** see this machine's address and ScourJet's user agent when the built-in fetcher reads them.
- Nothing else leaves the machine but the data sources a search uses (the ones on in Settings > Data sources:
  [data-sources.md](data-sources.md)), Ujeebu's public site guides (with a Ujeebu key), the model lists (asked from your AI
  provider) and the notifications you set up. No telemetry.

## Environment variables

The connections saved in Settings win. These are the fallback of an install never set up there (`.env.example` lists
them):

| Variable | What |
|---|---|
| `ANTHROPIC_API_KEY`, `OPENAI_API_KEY` | the AI's key |
| `OLLAMA_BASE_URL` | a local Ollama server's address (read as an OpenAI-compatible endpoint at `<address>/v1`) |
| `OPENAI_BASE_URL`, `ANTHROPIC_BASE_URL` | another address of the same API (a gateway) |
| `UJEEBU_PROD_KEY`, `SERPER_API_KEY` | the page and search providers' keys |
| `SCOURJET_BUILTIN_FETCHER` | 1: the built-in fetcher on |
| `SCOURJET_FETCH_PRIVATE` | 1: the built-in fetcher may read your own network |

An install set up by its environment alone uses the AI it holds a key for (Anthropic, then OpenAI, then an Ollama
address). A connection added in Settings may name any variable ending in `_KEY` or `_TOKEN` for its key.
