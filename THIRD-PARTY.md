# Third-party licences

What ScourJet uses from others, and under which licence. ScourJet itself is AGPL-3.0, with the exceptions in
[LICENSING.md](LICENSING.md). Every licence below can be combined with the AGPL-3.0; none was found that cannot.

The files that live in this repository (data files, front-end assets, fonts, the bundled Taphra framework) are listed
in [NOTICE](NOTICE). The dependencies below are not stored here: Composer, Go and pip download them at install or
build time, and each brings its own licence file. An image or archive that bundles them (a Docker image with
`vendor/`, for example) carries those licence files with it.

This list comes from `composer.lock`, `go/go.mod` and `deploy/models/requirements.txt`. It is a summary, not legal
advice.

## PHP (Composer)

### Runtime

| Package | Version | Licence | Notes |
|---|---|---|---|
| doctrine/inflector | 2.1.0 | MIT |  |
| filp/whoops | 2.18.4 | MIT |  |
| giggsey/libphonenumber-for-php | 9.0.43 | Apache-2.0 | Apache-2.0 code may be combined into an AGPL-3.0 work (one way). Keep its licence. |
| giggsey/locale | 2.10.0 | MIT |  |
| nyholm/psr7 | 1.8.2 | MIT |  |
| nyholm/psr7-server | 1.1.0 | MIT |  |
| pda/pheanstalk | v4.0.5 | MIT |  |
| phpmailer/phpmailer | v6.12.0 | LGPL-2.1-only | Weak copyleft. Used unmodified as a library; its licence travels with it, and any change to it must be published under LGPL-2.1. |
| predis/predis | v2.4.1 | MIT |  |
| psr/container | 2.0.2 | MIT |  |
| psr/http-factory | 1.1.0 | MIT |  |
| psr/http-message | 2.0 | MIT |  |
| psr/http-server-handler | 1.0.2 | MIT |  |
| psr/http-server-middleware | 1.0.2 | MIT |  |
| psr/log | 3.0.2 | MIT |  |
| psr/simple-cache | 3.0.0 | MIT |  |
| relay/relay | 3.0.0 | MIT |  |
| symfony/console | v7.4.13 | MIT |  |
| symfony/css-selector | v8.1.0 | MIT |  |
| symfony/deprecation-contracts | v3.7.0 | MIT |  |
| symfony/dom-crawler | v8.1.0 | MIT |  |
| symfony/polyfill-ctype | v1.37.0 | MIT |  |
| symfony/polyfill-intl-grapheme | v1.38.1 | MIT |  |
| symfony/polyfill-intl-normalizer | v1.38.0 | MIT |  |
| symfony/polyfill-mbstring | v1.38.2 | MIT |  |
| symfony/service-contracts | v3.7.0 | MIT |  |
| symfony/string | v8.1.0 | MIT |  |
| symfony/yaml | v7.4.24 | MIT |  |
| taphra/ai | 1.0.0 | MIT | Bundled in `lib/taphra` (path package). |
| taphra/billing | 1.0.0 | MIT | Bundled in `lib/taphra` (path package). |
| taphra/container | 1.0.0 | MIT | Bundled in `lib/taphra` (path package). |
| taphra/crypt | 1.0.0 | MIT | Bundled in `lib/taphra` (path package). |
| taphra/db | 1.0.0 | MIT | Bundled in `lib/taphra` (path package). |
| taphra/l10n | 1.0.0 | MIT | Bundled in `lib/taphra` (path package). |
| taphra/taphra | 3.0.0 | MIT | Bundled in `lib/taphra` (path package); [github.com/taphra/taphra](https://github.com/taphra/taphra). |
| taphra/validator | 1.0.0 | MIT | Bundled in `lib/taphra` (path package). |

### Development only (not needed to run ScourJet)

| Package | Version | Licence | Notes |
|---|---|---|---|
| myclabs/deep-copy | 1.13.4 | MIT |  |
| nikic/php-parser | v5.7.0 | BSD-3-Clause |  |
| phar-io/manifest | 2.0.4 | BSD-3-Clause |  |
| phar-io/version | 3.2.1 | BSD-3-Clause |  |
| phpunit/php-code-coverage | 11.0.12 | BSD-3-Clause |  |
| phpunit/php-file-iterator | 5.1.1 | BSD-3-Clause |  |
| phpunit/php-invoker | 5.0.1 | BSD-3-Clause |  |
| phpunit/php-text-template | 4.0.1 | BSD-3-Clause |  |
| phpunit/php-timer | 7.0.1 | BSD-3-Clause |  |
| phpunit/phpunit | 11.5.55 | BSD-3-Clause |  |
| sebastian/cli-parser | 3.0.2 | BSD-3-Clause |  |
| sebastian/code-unit | 3.0.3 | BSD-3-Clause |  |
| sebastian/code-unit-reverse-lookup | 4.0.1 | BSD-3-Clause |  |
| sebastian/comparator | 6.3.3 | BSD-3-Clause |  |
| sebastian/complexity | 4.0.1 | BSD-3-Clause |  |
| sebastian/diff | 6.0.2 | BSD-3-Clause |  |
| sebastian/environment | 7.2.1 | BSD-3-Clause |  |
| sebastian/exporter | 6.3.2 | BSD-3-Clause |  |
| sebastian/global-state | 7.0.2 | BSD-3-Clause |  |
| sebastian/lines-of-code | 3.0.1 | BSD-3-Clause |  |
| sebastian/object-enumerator | 6.0.1 | BSD-3-Clause |  |
| sebastian/object-reflector | 4.0.1 | BSD-3-Clause |  |
| sebastian/recursion-context | 6.0.3 | BSD-3-Clause |  |
| sebastian/type | 5.1.3 | BSD-3-Clause |  |
| sebastian/version | 5.0.2 | BSD-3-Clause |  |
| staabm/side-effects-detector | 1.0.5 | MIT |  |
| theseer/tokenizer | 1.3.1 | BSD-3-Clause |  |

## Go (`go/`, optional)

| Module | Licence |
|---|---|
| github.com/jackc/pgx/v5 | MIT |
| github.com/jackc/pgpassfile | MIT |
| github.com/jackc/pgservicefile | MIT |
| github.com/jackc/puddle/v2 | MIT |
| golang.org/x/crypto | BSD-3-Clause |
| golang.org/x/sync | BSD-3-Clause |
| golang.org/x/text | BSD-3-Clause |

## Models service (`deploy/models/`, optional)

Python packages, pinned in `deploy/models/requirements.txt`, and the models the image downloads when it is built.

| Package or model | Licence |
|---|---|
| transformers | Apache-2.0 |
| gliner2 | Apache-2.0 |
| fastapi | MIT |
| uvicorn | BSD-3-Clause |
| numpy | BSD-3-Clause |
| torch (CPU build) | BSD-3-Clause |
| Qwen3-Embedding-0.6B, Qwen3-Reranker-0.6B | Apache-2.0 |
| GLiNER2.5 multilingual | Apache-2.0 |
| multilingual-e5-small | MIT |

## Front end and fonts (in this repository)

| Asset | Licence |
|---|---|
| htmx 2.0.4 (`app/Static/js/htmx.min.js`) | 0BSD |
| Manrope (`app/Static/fonts/manrope-latin.woff2`) | OFL-1.1 (`app/Static/fonts/OFL.txt`) |
| Every other file under `app/Static/` | first-party, AGPL-3.0, except the logos (trademarks, see LICENSING.md) |

## Test tools (in this repository)

| Asset | Licence |
|---|---|
| axe-core 4.14.0 (`test/Http/browser/third-party/axe-core/axe.min.js`), the browser tests' accessibility checks | MPL-2.0 (`test/Http/browser/third-party/axe-core/LICENSE`), used unmodified |
