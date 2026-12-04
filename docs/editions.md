# Editions: the open core and its extension points

ScourJet has one source of truth: the **open core**, this repository, the whole product a person runs on their own
machine. The hosted service (scourjet.com) is the same core with a private **overlay** that plugs into it through
extension points and never edits or forks a core file, so the two editions never become two sources to maintain.

## The layout

| Path | What |
|---|---|
| `app/`, `bin/` (workers, scheduler, maintenance), `go/`, `deploy/models/`, `test/` | the open core (built on Taphra, `taphra/taphra` from Packagist) |

A tree without an overlay, like this one, is the self-hosted edition: every extension point answers with its
self-hosted default, below.

## The seam

The core reads every extension point through `App\Lib\Edition\Extensions`. Each answers with an overlay's
implementation while the edition is hosted, and with the core's self-hosted default otherwise.

| Point (`App\Lib\Edition\...`) | What it decides | Self-hosted default (`SelfHosted\...`) |
|---|---|---|
| `AccountsProvider` (`accounts()`) | the front door (middleware), who is signed in, the session's secrets, who is an admin | `LocalAccounts`: one local person behind the install's own gate (`App\Lib\Local\LocalGate`: password, signed session, setup), the default workspace; that person is the install's admin |
| `BillingLedger` (`billing()`) | what a pass, an action, a planning step is charged; refusals for lack of funds; the balance; API key months; what a data API call costs (`dataApiPrice`) | `NoBilling`: nothing billed, nothing refused (the engine's own credit, time and pass limits still hold); a data API at the provider's own cost (free for every shipped one) |
| `KnowledgeBackend` (`knowledge()`) | whose host knowledge a search reads and writes; the shared facts a pass starts with | `LocalKnowledge`: one store for the install, no shared feed |
| `KeyResolver` (`keys()`) | the keys and providers a search uses, a worker's key, pacing, the AI cap of a pass, the edition's own AI client, the data APIs it offers (`dataSources`) | `OwnKeys`: the keys and providers the install was given, as configured; the data APIs turned on in Settings > Data sources (`InstallSources`) |
| `Pages` (`pages()`) | extra routes (admin included), controllers, views, layouts, static files and the look over core pages, the shell, the home page for a signed-out visitor, the start notice, the files the copy checks and the translation catalogs read, what a person did that its admin pages count (`productEvent`), the visit's source on a public link (`publicLink`) | `NoPages`: none (nothing recorded, links as they are) |
| `ApiSurface` (`api()`) | the API's paths, its problem answers, its request | `NoApi`: none yet (a self-hosted API and stdio MCP will plug in here) |
| `PolicyHooks` (`policy()`) | the account a checked request is logged under, whether a refusal can be reviewed | `NoPolicyHooks`: the core's content check alone |
| `Operations` (`operations()`) | whether searches can run now; the edition's startup refusals and health checks | `NoOperations`: the core's checks alone |
| `ScheduledJob` (`jobs()`) | jobs the scheduler runs each tick, after its own | none |

The plumbing around them:

- `OverlayLoader` finds an overlay (`<core>/hosted`, or the folder `SCOURJET_OVERLAY_DIR` names) by its `composer.json`,
  registers its autoloading from that file, builds its entry class (`Overlay::register(Registry)`) once a process and
  checks every point is registered. A hosted process never falls back to a self-hosted default by omission.
- `Account\Edition::isHosted()` is true only when the edition says hosted (`SCOURJET_EDITION`, or `edition` in the
  overlay's settings file) **and** the tree has an overlay. A tree without one is self-hosted whatever it is told, and a
  hosted production without the overlay refuses to start (`StartupCheck`).
- Nothing of an overlay is loaded until the edition is hosted and a point is read.
- Web: `EditionRoutes` (first in the pipeline) adds an overlay's routes to Taphra's router while hosted; `EditionGate`
  (after the route guard) runs the accounts point's middleware in both editions (`LocalGate` self-hosted);
  `ControllerAliases` lets Taphra find an overlay controller by the name its routes give it.
- Objects the core builds once a process (the action and planning debits, the credit rates, the key budgets) are
  late-binding proxies (`ByEdition\*`) that ask the point at each call, so a process that changes edition (the tests)
  gets each call's edition.

**The rule:** core code (app/, bin/, test/) never names an overlay class, an overlay folder or an overlay route;
`test/Edition/CoreBoundaryTest.php` fails on any. A new hosted need is a new method on an extension point (with its
self-hosted default), never an `if (hosted)` call into overlay code.

## Tests

`phpunit.xml` has the core suite (`test/`); `bin/test-parallel.php` runs it in shards. The suite needs no overlay. A test
of the hosted edition is skipped in a tree without one (`App\Test\Support\HostedEdition`).

## A contribution's way

1. Someone opens a pull request on the public repository (the core). It is reviewed and tested there: the public
   suite needs no overlay.
2. A maintainer applies it to the main line (the same core paths: the public tree is the main line's core, path for
   path) and runs the full suite there, core and overlay. A change the overlay needs as well (a new extension point
   method, say) is made in the same commit.
3. The next public release is exported from the main line and pushed as one commit. The hosted release is built from
   the same commit.

Contributions need the inbound licence grant before they are merged, since the overlay is closed: the Contributor License
Agreement (`docs/legal/CLA.md`), signed once per contributor on the pull request (`.github/workflows/cla.yml`;
CONTRIBUTING.md says how).
