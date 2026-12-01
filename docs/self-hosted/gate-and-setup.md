# Self-hosted: the sign-in gate, first-run setup and `bin/scourjet`

For whoever builds the Docker image, the installer and the host helper: what is built and what to call.

## When the gate runs

`App\Lib\Local\LocalGate` sits in the request pipeline where `HostedGate` does (`app/Static/indexcommon.php`).

| Edition and mode | Gate |
|---|---|
| hosted (`SCOURJET_EDITION=hosted`) | never: `HostedGate` and its own accounts |
| self-hosted, `SCOURJET_MODE=production` or `staging` | always (the supported install) |
| self-hosted, development (no `SCOURJET_MODE`) | off, unless `SCOURJET_LOCAL_GATE=1`: the documented, unsafe developer mode |

There is no passwordless mode: production always has one local admin with a password.

## Settings it reads (all from the environment, `.env` through `SCOURJET_ENV_FILE`)

| Variable | What |
|---|---|
| `SCOURJET_MODE` | `production` for every install |
| `SCOURJET_APP_KEY` | signs the session cookie, 32 characters or more (`env:init` makes 64 hex). Without one, a key is made once in `<storage>/meta/app-key` (600). A new key signs everyone out, nothing else. |
| `SCOURJET_HASH_SALT` | as before (production refuses to start without it) |
| `SCOURJET_PORT` | the port the browser uses on the host. `localhost`, `127.0.0.1` and `[::1]` are allowed with it (with any port when it is unset). |
| `SCOURJET_PUBLIC_URL` | `https://host[:port]` when a reverse proxy serves it: that Host is allowed, and that origin is the one writes must come from |
| `SCOURJET_ALLOWED_HOSTS` | more exact `host:port` names, comma separated. The container's own health probe: `127.0.0.1:8080`, or send `Host: localhost:$SCOURJET_PORT`. |
| `SCOURJET_TRUSTED_PROXIES` | the reverse proxies' exact addresses, comma separated (no ranges: a range is ignored). Only theirs `X-Forwarded-Proto` and `X-Forwarded-For` count; everyone else's forwarded headers are dropped. |
| `SCOURJET_STORAGE` | the storage; the gate's state is in `<storage>/meta` |

## The checks, in order, on every request

1. Forwarded headers: dropped unless the peer is a trusted proxy (exact address). Then https: direct, or `X-Forwarded-Proto: https` from a trusted proxy.
2. **Host**: normalized and compared exactly (no suffix match): loopback names on `SCOURJET_PORT`, the public address, the extra names. Otherwise 400. `X-Forwarded-Host` is never read.
3. **State**: `meta/setup.json`, `meta/sessions.json` and the app key. One that cannot be read: 503 to everything (fail closed).
4. **Writes** (every method but GET, HEAD, OPTIONS; sign-in and setup-code redemption included): the `Origin` must be the configured origin (scheme, host, port), and a wrong one is refused (403). With no `Origin`, or the opaque `null` (a no-referrer page, a sandboxed frame), `Sec-Fetch-Site: same-origin` is required. Then the **CSRF token** (`X-CSRF-Token` from `sj.js` and HTMX, or the `_csrf` field), bound to the session cookie's id (403).
5. **Session**: a signed cookie, no PHP session (so no session lock holds a live stream). Over https `__Host-sj_local` with `Secure`; over plain http on loopback `sj_local`. Always `Path=/`, no `Domain`, `HttpOnly`, `SameSite=Strict`, 14 days, rotated at sign-in. The session must also be listed server side: sign-out ends it, a password change or `logout-all` ends all, live streams at their next reconnect (401).
   - `/setup`, `/setup/token`, `/setup/password`: until setup is done, then 404 for good.
   - `/login`: once setup is done (before: to `/setup`).
   - `/health`, `/privacy`, `/robots.txt` (GET): open.
   - Everything else: before setup to `/setup`; after, an admin session or `/login?next=` (HTMX: `HX-Redirect`; JSON, the API and the live stream: 401).
6. A signed-in write that starts a pass or a plan: refused while maintenance is on; a new search, refused while the AI or a way to read pages is missing (`LocalKeys::missing()`).

Answers say `Cache-Control: no-store` unless they set their own caching. Sign-in and setup-code tries are limited per client address (5 sign-ins, 10 codes a quarter hour) and in all.

**Reverse proxy:** pass `Host` unchanged (Apache `ProxyPreserveHost On`, nginx `proxy_set_header Host $host`), set `X-Forwarded-Proto`, leave `Origin` and `Sec-Fetch-*` alone, and list the proxy's address (as the app sees it) in `SCOURJET_TRUSTED_PROXIES`.

## The setup

- `meta/setup.json` (600): `uninitialized`, `in-progress` (a setup session), `initialized`. The token: 32 random bytes as `sjs_…` (43 characters), only its SHA-256 kept, 60 minutes, used once, locked after 5 wrong tries. Minting again revokes the token before and any setup session, until `initialized`; after that, never.
- The link is `<base>/setup#t=<token>`: the code is in the fragment, so it never reaches a log or a Referer. `setup.js` reads it, clears it from the address bar and sends it once. Without JavaScript the person pastes the code (or the whole link).
- Step 1, the password (12 characters or more, `password_hash(PASSWORD_ARGON2ID)`): saving the hash, marking `initialized` and ending the setup session are one locked step. The admin is signed in, and the demo search is imported.
- Step 2, `/first-run/keys`: the providers and the monthly AI limit (10 dollars prefilled). **Recommended: Ujeebu and Anthropic** (two keys: Ujeebu for web search, pages, JavaScript pages and crawls; Anthropic for the AI), or **Choose providers**: web search (Ujeebu, Serper, SerpApi, ScrapingBee, Firecrawl, Bright Data or none), pages (Ujeebu, ScrapingBee, ZenRows, Zyte API, ScraperAPI, Firecrawl, Bright Data or the built-in fetcher; JavaScript pages go to the page provider when it renders them, then to Ujeebu when there is a Ujeebu key) and the AI (Anthropic, OpenAI, or an OpenAI-compatible endpoint with its address, its reader and planner models, an optional key and a "runs on my own hardware" box that sets its rates to 0). The step saves connections and the six roles (Settings, Routing). Check, on click only, once, 5 seconds, each button saying first whether it is free: Anthropic `GET /v1/models?limit=1`, OpenAI `GET /v1/models`, Ujeebu `GET /account` (credits left), SerpApi `GET /account` (searches left), ScrapingBee `GET /api/v1/usage`, ZenRows `GET /v1/subscriptions/self/details`, ScraperAPI `GET /account` and Firecrawl `GET /v2/team/credit-usage` (credits left), Zyte API a request it refuses before reading any page (not billed), Bright Data `GET /zone/get_active_zones` (whether its Web Unlocker and SERP API zones are there), an endpoint `GET <address>/models` (it answers and lists the models), all free; Serper has no free check, so its button says "Check (uses one credit)" and runs one search. "Later" goes on without them: the demo and every page stay open, new searches are refused with a link to this step until the AI and a way to read pages are set. With no search provider, searches start but read only the pages their request names (the finish step says so). What each provider does and costs: [providers.md](providers.md).
- Step 3, `/first-run/finish`: the demo, or a first search (three requests that work today), with "Planning spends a little AI before the plan card; passes spend nothing until Proceed."
- `/privacy`: what leaves the machine. Settings adds **Password** and **Your data** tabs; connections and keys are changed in Providers, their order per role in Routing.

Files: `meta/` is 700, every file in it 600 (`PrivateFile`: the temporary file is created 600 too). Settings files (they hold provider keys) are now written 600 in a 700 directory.

## `bin/scourjet`

Run inside the container (`docker compose exec app scourjet …`); it reads `SCOURJET_STORAGE` and `SCOURJET_ENV_FILE` as the app does.
`--json` on any command prints one object `{"v": 1, …}` on stdout; messages go to stderr.

| Exit | Meaning |
|---|---|
| 0 | done |
| 1 | failed (an unexpected error, said on stderr) |
| 2 | wrong usage or input (nothing changed) |
| 3 | refused by the setup state: `setup:token` once set up, `password` before |

| Command | What | `--json` |
|---|---|---|
| `env:init` | prints a new `.env`: `SCOURJET_MODE=production`, `SCOURJET_HASH_SALT` (48 characters), `SCOURJET_APP_KEY` (64 hex). Touches no storage. Write it with `umask 077` to a temporary name, then rename. | `{"v":1,"env":{…}}` |
| `setup:token` | makes the one-time link from `SCOURJET_PUBLIC_URL`, else `http://localhost:${SCOURJET_PORT:-8080}`. Exit 3 once set up. | `{"v":1,"url":…,"token":…,"expires_at":<unix>}` |
| `setup:status` | where setup stands, no secret | `{"v":1,"state":…,"token":{"expires_in","tries_left","locked"}\|null,"setup_session":bool}` |
| `password` | a new admin password (recovery): asked twice without echo on a terminal, one line from stdin otherwise. Ends every session. Exit 3 before setup. | `{"v":1,"changed":true,"sessions_ended":n}` |
| `logout-all` | ends every session | `{"v":1,"sessions_ended":n}` |
| `maintenance on\|off\|status [--note=…]` | while on, nothing new starts: the app refuses new searches, plan starts and passes, a running search stops before its next pass (Resume works after), and the scheduler dispatches nothing; pages still open | `{"v":1,"on":bool,"since":<unix>\|null,"note":…}` |
| `runs:reconcile` | at start, before serving: every run left running whose worker is not alive in this process table is marked interrupted now (not after the 10-minute stale timeout), and a planning search whose planner is gone stops as planning failed (retryable). A run whose worker is alive is left alone. Like the lazy reaper, a reaped pass's end may ask the AI for its cuts. | `{"v":1,"searches":n,"interrupted":n}` |
| `demo:import` | imports the bundled demo search once by its version (`meta/demo.json`); a deleted demo stays deleted | `{"v":1,"imported":bool,"dataset":id\|"","version":n}` |
| `runs:active` | the workers alive in this process table (in the container, all of them): passes, planners, pass ends. The upgrade waits until all are 0. | `{"v":1,"passes":n,"planning":n,"pass_ends":n}` |

**At container start** (`bin/scourjet-serve.php`, `App\Lib\Local\Container\Serve`), before nginx and FPM serve: the storage is writable and its format one the image reads (`meta/format.json`, `StorageFormat`: a newer one, or one needing a migration, is refused, never migrated), the allowlisted environment is written for FPM, then `scourjet runs:reconcile` and `scourjet demo:import` (setup also imports it, so this only matters for an install that predates it), then the maintenance the last stop set is turned off (its own note only). **The installer** prints `scourjet setup:token` once the container is healthy, with the `ssh -L` line when run over SSH. **Upgrades**: `scourjet maintenance on`, drain (`runs:active`), stop, back up, migrate (only when the new image has the command), start, `scourjet maintenance off`. The image, the supervisor and the installer: [install.md](install.md).

## The demo search

`app/Config/demo/openalex-rag-papers.json`, version 1: 40 research papers on retrieval-augmented generation for question answering (2023 to 2025), the most cited first, recorded from OpenAlex on 2026-11-26 with no key (the `rag-papers-2023-2025` tapes in `test/fixtures/data_apis/openalex/`). OpenAlex data is CC0. Work fields only (title, year, kind, venue, citations, free-to-read link, DOI link, topic): no author or other person, no recorded page. It is a finished search (one run, nothing spent) named and headed "Demo: …", written straight to the stores (no AI, no content check).

## Tests

`test/Local/*` (host and origin rules, proxies, the signed cookie, the setup state machine, sessions, maintenance, the demo,
the CLI, the reconcile), `test/Http/LocalGateTest.php` (the gate through the app's pipeline, every write route refusing a
request without its token, the hosted edition never reaching setup) and `test/Http/LocalSetupBrowserTest.php` (the whole
first run in headless Chrome at 1366 and 390 px; `SJ_LOCAL_SHOTS=<dir>` saves the screens).
