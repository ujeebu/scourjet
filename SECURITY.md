# Security Policy

## Reporting a vulnerability

Please do not open a public issue for security problems.

Email **[support@ujeebu.com](mailto:support@ujeebu.com)**, with "ScourJet security" in the subject, and:

- what you found and where (file, endpoint or feature);
- steps to reproduce, or a proof of concept;
- the version or commit you tested.

We aim to acknowledge a report within 3 working days and to tell you what we plan to do within 10. Please give us a
reasonable time to fix the problem before you disclose it publicly. We will credit you in the release notes if you
want us to.

## Supported versions

Security fixes go to the latest release and the `main` branch. ScourJet 1.0 is a beta.

## Running ScourJet safely

- **Self-hosted ScourJet has no sign-in.** Anyone who can reach its web port can start searches, which spend your
  provider keys, and read every result. Keep it on `127.0.0.1` (the quickstart does), or put it behind your own
  authentication (a reverse proxy with sign-in, a VPN). Never expose it to the internet as it is.
- **Set `SCOURJET_HASH_SALT`** to a long random value before you run it in production mode
  (`SCOURJET_MODE=production`): the app refuses to start without it. For example: `openssl rand -hex 32`.
- **Keep keys out of the repository.** Put them in `.env` (git-ignored) or in your service's environment, or save
  them in Settings, which stores them under `storage/` (git-ignored). Never commit them.

## Scope

In scope: this repository's code and its default configuration.

Out of scope: problems in third-party services you connect to ScourJet (scraping or AI providers), and deployments
that expose the app without authentication or with weak secrets.
