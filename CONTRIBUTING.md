# Contributing to ScourJet

Thanks for helping. This guide is short on purpose.

## Before you start

- Open an issue first for anything bigger than a small fix, so we can agree on the approach.
- Security problems: do not file an issue; see [SECURITY.md](SECURITY.md).
- By taking part you agree to follow the [Code of Conduct](CODE_OF_CONDUCT.md).

## Licence of contributions and the CLA

ScourJet is released under the GNU Affero General Public License v3 ([LICENSE](LICENSE)). A few parts are under the
Apache License 2.0; [LICENSING.md](LICENSING.md) lists which. A contribution to a file is released under that file's
licence.

Before we can merge your first pull request, you sign our Contributor License Agreement ([docs/legal/CLA.md](docs/legal/CLA.md)),
once, for all your contributions. The CLA bot ([.github/workflows/cla.yml](.github/workflows/cla.yml)) comments on your
pull request with a link; you sign by replying with this sentence:

> I have read the CLA Document and I hereby sign the CLA

Reply `recheck` if the bot missed it. Your GitHub account name and id, the date and the pull request are recorded in
`signatures/version1/cla.json` on this repository's `cla-signatures` branch, in public. You keep the copyright in your
work. The CLA gives Prodacity LLC, which maintains ScourJet, the right to use your contribution in the open-source
project and also in the hosted service and its closed extras, and to release it under other licences later. Without
it we could not accept outside code into a project that also runs as a commercial service.

If you contribute as part of your job, make sure your employer agrees; a company can sign for its employees by
writing to [support@ujeebu.com](mailto:support@ujeebu.com) first.

## Setting up

You need PHP 8.4 with the `mbstring`, `intl`, `zip`, `pcntl`, `gd` and `pdo_sqlite` extensions, and Composer.
Everything else is in the repository or comes from Composer, the Taphra framework included (`taphra/taphra`, from
Packagist).

```bash
composer install
cp .env.example .env     # fill in the keys you need
vendor/bin/phpunit       # or, faster: php bin/test-parallel.php --jobs=4
```

The suite needs no network and no API key: a guard fails any test that reaches another host. It needs no `.git`
either. In a container, start it with `docker run --init`, so the worker processes the tests start and stop are
reaped. Some tests need more and skip, each saying why, when it is missing:

- **PostgreSQL** (engine v2's stores and ledgers): PostgreSQL 16 and PHP's `pdo_pgsql`. With Docker,
  `bin/v2-db-dev.sh start` runs one in the `scourjet-pg` container (127.0.0.1:5433, data in the volume
  `scourjet-pg-data`) and writes its settings to the git-ignored `storage/scourjet/settings/v2-db.env` (mode 600).
  `bin/v2-db-dev.sh status` and `stop` too; every command is safe to run again.
- **Chrome and Node** (the browser tests of the web pages).

The Go layer (`go/`, optional) has its own tests: `cd go && go test ./...`; the ones that need PostgreSQL skip
without it.

A change to the framework itself goes to Taphra's own repository,
[github.com/taphra/taphra](https://github.com/taphra/taphra); ScourJet takes it with its next release from Packagist.

## Making a change

1. Fork the repository and create a branch from `main`.
2. Keep the change focused: one fix or feature per pull request.
3. Add or update tests for behaviour you change. The suite must pass without network access or paid API keys.
4. Follow the style of the surrounding code (PSR-12, strict types, no dead code).
5. Write a clear commit message that says what changed and why.
6. Open a pull request describing the change and how you tested it, and sign the CLA when the bot asks.

## Never commit

API keys, `.env` files, scraped data, pages or personal data from real sites, or anything from `storage/`. Test
fixtures use made-up businesses and people (`example.test`, `.example` addresses).
