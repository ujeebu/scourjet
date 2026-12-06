# Installing ScourJet (self-hosted, 1.0 beta)

ScourJet runs on your own machine as one Docker container. Your searches, rows and settings stay on that machine; the
AI and the page fetching are done by two providers you bring your own keys for. This page covers the install, the
upgrade, backups, the reverse proxy and the uninstall. The sign-in gate, the setup flow and the `scourjet` command are in
[gate-and-setup.md](gate-and-setup.md).

ScourJet is built on [Taphra](https://github.com/taphra/taphra), an open-source PHP framework ([taphra.dev](https://taphra.dev)).
The image build installs it from Packagist with the other PHP packages, so there is nothing else to install.

## Requirements

| | |
|---|---|
| System | Linux, 64-bit: x86-64 or ARM64 (aarch64). Other systems: see [Other systems](#other-systems). |
| Docker | Docker Engine with the Compose plugin **2.20 or later**, on this machine (not a remote Docker context). The installer never installs Docker and never uses sudo. |
| Memory | 2 GB. The container is capped at 1.5 GB by default (one search pass at a time). |
| Disk | 3 GB free where Docker keeps its images (the image takes about 850 MB; building it leaves about 1.2 GB more in Docker's build cache), plus room for your data. |
| Accounts | An AI (**Anthropic**, **OpenAI**, or an OpenAI-compatible endpoint: a model on your own machine, OpenRouter, Groq...) and a way to read pages (**Ujeebu**, which also searches and makes ScourJet; or ScrapingBee, ZenRows, Zyte API, ScraperAPI, Firecrawl, Bright Data or the built-in fetcher, with Serper, SerpApi, ScrapingBee, Firecrawl or Bright Data to search). Each bills you directly. You choose them in the browser after the install, or later: [providers.md](providers.md). |
| Network | The install downloads the release's source and builds the image on this machine, which downloads the base images (Docker Hub), Debian's packages and the PHP packages (Packagist). After that ScourJet calls only your providers, Ujeebu's public site guides once a day once you have added a Ujeebu key, and the free data APIs a search uses (the full list is on the `/privacy` page of your install). No telemetry, no update check. |

Members of the `docker` group are root-equivalent on the machine: give that group only to people you would give root.

## Install

One command:

```sh
curl -fsSL https://scourjet.com/install.sh | sh
```

`https://scourjet.com/install.sh` sends to `install.sh` on the newest release on GitHub, pre-releases included. To pin a
version, use that release's own address:

```sh
curl -fsSL https://github.com/ujeebu/scourjet/releases/download/v1.0.0-beta.2/install.sh | sh
```

Either way the installer checks the source it downloads against the checksum built into it (below). Piping to `sh`
trusts scourjet.com and the release host with what runs on your machine. To read the script first, **download, check,
read, run**: from the [release page](https://github.com/ujeebu/scourjet/releases/tag/v1.0.0-beta.2), download
`install.sh` and `SHA256SUMS`, then:

```sh
sha256sum -c SHA256SUMS --ignore-missing   # install.sh: OK
less install.sh                            # read what it does (about 700 lines of sh)
sh install.sh
```

**The image is built on your machine.** The release's `install.sh` names its source tarball
(`scourjet-1.0.0-beta.2.tar.gz`, on the same release page) and its SHA-256. The installer downloads it, refuses it if the
checksum differs, unpacks it and builds the image with the `Dockerfile` in it, as `scourjet:1.0.0-beta.2`. The first
build takes a few minutes. Running the same installer again reuses that image.

Other ways to get the image:

- **From a clone** (or the unpacked tarball): `sh deploy/selfhost/install.sh` builds the tree it sits in, as
  `scourjet:local`. Running it again after a change rebuilds and upgrades (with a backup first).
- **From a tarball you already have**: `sh install.sh --source scourjet-1.0.0-beta.2.tar.gz` (checked against the
  release's checksum; a different file is built only after a warning).
- **An image of your own**: `--image IMAGE`.
- A later release that publishes an image stamps its `install.sh` with it, by tag and manifest-list digest, and the
  installer pulls it instead of building.

Signatures are not checked by the installer in the beta (see [Supply chain](#supply-chain)).

### What it does

1. **Checks**: Linux; Docker answers on this machine (it refuses a `DOCKER_HOST` or a Docker context that points
   elsewhere); Compose 2.20 or later; the port is free (a taken port is an error naming `--port`, never a silent pick);
   2 GB of memory; 3 GB free where Docker keeps its images; the folder is empty or is a ScourJet install, and no other
   install already uses the name.
2. **Gets the image**: builds it (the release's source tarball, downloaded and checked, or the tree it runs from), or
   pulls the one it names, and checks it is built for this machine. A build is asked for before it starts.
3. **Writes the folder** (`~/scourjet`, mode 700, every file under umask 077, each written to a temporary name and
   renamed): `compose.yaml` (taken from the image, so the two always match), `.env` (mode 600), `backups/` (700) and
   `.scourjet-install` (what it installed). The secrets in `.env` are made by `scourjet env:init` inside the image.
4. **Starts it** (`docker compose up -d --wait`) and waits until it is healthy.
5. **Prints the setup link**: `http://localhost:<port>/setup#t=...`. It works once, for 60 minutes. Run over SSH, it
   also prints the `ssh -L` line that brings the port to your own computer, on the same port: ScourJet answers only on
   `localhost:<port>`.

No provider key is asked for in the terminal.

### Options

| Option | Default | |
|---|---|---|
| `--dir DIR` | `~/scourjet` | where the install lives |
| `--port PORT` | `8080` | the port on this machine |
| `--bind ADDRESS` | `127.0.0.1` | the address it listens on. Anything but 127.0.0.1 makes it reachable from other machines: put a TLS reverse proxy in front instead (below). |
| `--public-url URL` | none | the https address a reverse proxy serves it on, `https://scourjet.example.com` |
| `--name NAME` | `scourjet` | the Compose project name. It names the data volume (`NAME_data`), so two installs never share data. |
| `--source PATH` | the release's tarball | build the image from this source: a folder (a clone) or a source tarball |
| `--image IMAGE` | none | install this image instead of building one, for example your own build: `--image scourjet:local` |
| `--yes` | | do not ask before installing or upgrading (needed when there is no terminal) |
| `--dry-run` | | check, then print the files and the commands it would run, and change nothing. It never prints a secret. |
| `--stop-passes` | | upgrade without waiting for running searches (below) |

### The first open

Open the link. Setup has three steps: the admin password (12 characters or more), your two keys with a free **Check**
for each (or **Later**: the demo and every page stay open, new searches wait for the keys), and the finish screen with
the demo search. After that, `/setup` is gone for good: a lost password is reset on the machine with
`docker compose exec app scourjet password`.

A new setup link, if the first one expired or was lost (only until setup is finished):

```sh
cd ~/scourjet && docker compose exec app scourjet setup:token
```

## Day to day

From the install folder:

```sh
docker compose ps                    # status and health
docker compose logs -f app           # the log: requests, the scheduler, starts and stops
docker compose stop                  # stop (running searches are interrupted; Retry or Resume them after)
docker compose start                 # start
docker compose exec app scourjet help
```

The container restarts by itself after a crash or a reboot (`restart: unless-stopped`).

## What is where

| Where | What |
|---|---|
| `~/scourjet/` (700) | `compose.yaml`, `.env` (600), `backups/` (700), `.scourjet-install`, and your own `compose.override.yaml` if you add one |
| Docker volume `<name>_data`, at `/data` in the container | `storage/`: searches, rows, runs, plans, events, cost records, settings with your provider keys, the password hash and sessions, the knowledge copy; `storage/meta/`: the setup state, maintenance, the storage format |

Only a local Docker volume is supported for the data in the beta (no NFS or SMB, and no bind mount of a folder of your
own unless it belongs to uid 10001).

## Settings

Everything is in `.env`. After a change, apply it with `docker compose up -d` (it recreates the container; running
searches are interrupted).

| Variable | Default | |
|---|---|---|
| `SCOURJET_PORT`, `SCOURJET_BIND` | `8080`, `127.0.0.1` | where the browser reaches it |
| `SCOURJET_PUBLIC_URL` | empty | the reverse proxy's https address: the only other address the app answers on, and the origin forms must come from |
| `SCOURJET_TRUSTED_PROXIES` | empty | the reverse proxy's exact address as the container sees it (below) |
| `SCOURJET_MAX_PASSES_PER_SERVER` | `1` | search passes at once. Each takes up to `SCOURJET_WORKER_MEMORY_LIMIT` (512M): raise `SCOURJET_MEMORY` with it |
| `SCOURJET_MEMORY` | `1536m` | the container's memory cap (a Compose setting) |
| `SCOURJET_SCHEDULER_INTERVAL` | `900` | seconds between scheduler ticks (scheduled searches, the daily site-guide refresh once a Ujeebu key is set, the daily model-list refresh); `0` turns the scheduler off |
| `SJ_FEATURES_OFF` | empty | engine features to turn off, a comma list. Questions first (`understand_first`) is on by default: a new search reads your request with the AI planner and asks you up to three questions where it leaves something open (what one row is, a name it does not know, a choice with a large effect on the results), before it searches, reads or spends anything else; the plan card shows the choices it made. `SJ_FEATURES_OFF=understand_first` plans a new search straight from its request |
| `SCOURJET_HASH_SALT`, `SCOURJET_APP_KEY` | made at install | the salt keys the rate-limit records; the app key signs the sign-in cookie. A new app key signs everyone out, nothing else. |
| `SCOURJET_IMAGE`, `SCOURJET_IMAGE_PREVIOUS` | set by the installer | the image running now, and the one before the last upgrade |

Local changes to the container itself (another network, a CPU limit) go in `compose.override.yaml` beside
`compose.yaml`: Compose reads both, and an upgrade never touches yours.

## Upgrade

Run the newer release's `install.sh` with the same folder:

```sh
sh install.sh --dir ~/scourjet
```

It finds the install and upgrades it, explicitly and never on its own. First it gets the new image (it builds it, as
above, while the running version keeps serving), then:

1. **Maintenance on**: nothing new starts (new searches, plan starts and passes are refused with "ScourJet is being
   updated"; pages still open; the scheduler dispatches nothing).
2. **Waits for running searches** to finish their pass, up to 10 minutes, saying what still runs. Stop them in the
   browser, or pass `--stop-passes` to stop them now (they are marked interrupted and can be resumed after). If they are
   still running after 10 minutes it stops there, with maintenance left on, and says how to go on or cancel.
3. **Stops** the container (no writer left).
4. **Backs up** the data, cold, to `backups/pre-upgrade-<from>-to-<to>-<time>.tar.gz` (mode 600), after a free-space check.
5. **Switches the image** in `.env` (`SCOURJET_IMAGE`, keeping the old one as `SCOURJET_IMAGE_PREVIOUS`; a rebuild of a
   clone under the same `scourjet:local` keeps the old one as `scourjet:previous`; no other line changes, no secret is
   remade) and `compose.yaml` (replaced only if you never edited it; otherwise the new one is
   written beside it as `compose.yaml.new` and yours is kept).
6. **Migrations**: only if the new image has a `scourjet migrate` step (1.0 beta has none). The installer says so before
   it runs it; a failed migration leaves ScourJet stopped, with the way back printed. The container itself never
   migrates: it refuses to serve a storage that needs a migration or that a newer version wrote.
7. **Starts** the new version, still in maintenance, waits until it is healthy, then **maintenance off**.

Re-running the same release's installer only makes sure ScourJet runs, and prints the setup link if setup is not done.

**Going back** is explicit: set `SCOURJET_IMAGE` in `.env` to the `SCOURJET_IMAGE_PREVIOUS` value and run
`docker compose up -d`. If the newer version changed the stored data, restore the pre-upgrade backup first (below);
searches run and money spent since the upgrade are then gone from the records.

## Backup and restore

**What a backup holds**: the whole `storage/` folder, so your searches, rows, runs, cost records, settings **with your
provider keys**, and the password hash. Keep it as secret as the keys. The maintenance flag is left out, so a restored
install never comes back in maintenance.

**What it does not hold**: `.env`. You do not need it: a restore under a fresh `.env` works, and the only cost is
signing in again (the app key signs the cookie; the salt only keys the rate-limit records).

A backup now, while ScourJet runs (records are renamed into place and logs written a line at a time, so a live copy is
consistent enough to restore; for a cold one, `docker compose stop` first and use `run --rm --no-deps` as below):

```sh
cd ~/scourjet && umask 077
docker compose exec -T app tar -C /data --exclude=storage/meta/maintenance.json -czf - storage > backups/scourjet-$(date -u +%Y%m%d-%H%M%S).tar.gz
```

Check there is room first (`docker compose exec app du -sh /data/storage` against `df -h backups`). There is no nightly
backup in the beta: run the line above from your own cron if you want one, and copy `backups/` off the machine.

**Restore** a backup file `FILE`:

```sh
cd ~/scourjet
tar -tzf FILE > /dev/null && tar -tzf FILE | grep -Ev '^storage(/|$)'   # must print nothing: the archive lists cleanly, every path under storage/
docker compose exec app df -h /data                                     # room for the archive unpacked, beside the current data
docker compose stop app
docker compose run --rm --no-deps -T --entrypoint sh app -c 'mv /data/storage "/data/storage.before-restore-$(date -u +%Y%m%d-%H%M%S)" && tar -C /data -xzf -' < FILE
docker compose start app
```

The data it replaces is kept beside it in the volume as `storage.before-restore-<time>`; delete it with
`docker compose exec app rm -rf /data/storage.before-restore-<time>` once you are sure. A backup made by a newer
version than the image is refused at start ("written by a newer ScourJet"): start that newer image, or restore an older
backup.

## Uninstall

```sh
cd ~/scourjet
docker compose down              # removes the container and its network; your data stays in the volume
docker image rm "$(sed -n 's/^SCOURJET_IMAGE=//p' .env)"
```

The data volume (`scourjet_data`, or `<name>_data`), `.env` and `backups/` stay, so a later `docker compose up -d` in
this folder brings everything back. To delete everything:

```sh
cd ~/scourjet && docker compose down --volumes && cd .. && rm -rf ~/scourjet
```

Two things stay in Docker either way. After an upgrade, the image before it, kept to go back to (`SCOURJET_IMAGE_PREVIOUS`
in `.env`): `docker image rm "$(sed -n 's/^SCOURJET_IMAGE_PREVIOUS=//p' .env)"` removes it (before you delete the folder).
And the build's cache (about 1.2 GB): `docker builder prune` frees it, for every image built on this machine, not only
ScourJet's.

## Reverse proxy

To reach ScourJet from other machines, keep it on 127.0.0.1 and put a TLS reverse proxy in front. ScourJet always
asks for its password, but the proxy brings https: the sign-in cookie is then `Secure` and `__Host-` prefixed.

1. In `.env`: `SCOURJET_PUBLIC_URL=https://scourjet.example.com`, and the proxy's address in
   `SCOURJET_TRUSTED_PROXIES`, exactly (no ranges). A proxy on the same machine reaches the container through Docker's
   bridge, so the container sees the bridge's gateway: pin the network's subnet in `compose.override.yaml` so that
   address never changes, and name only that one address:

   ```yaml
   networks:
     default:
       ipam:
         config:
           - subnet: 172.31.240.0/28
   ```

   with `SCOURJET_TRUSTED_PROXIES=172.31.240.1`. Then `docker compose up -d`.
2. The proxy passes `Host` unchanged, sets `X-Forwarded-Proto`, leaves `Origin` and `Sec-Fetch-*` alone, and does not
   buffer the live stream (`/datasets/<id>/stream`, Server-Sent Events: a keep-alive every 15 seconds; each stream ends
   after about a minute and resumes by `Last-Event-ID`).

nginx:

```nginx
server {
    listen 443 ssl;
    server_name scourjet.example.com;
    # ssl_certificate ...; ssl_certificate_key ...;
    client_max_body_size 25m;
    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_http_version 1.1;
        proxy_buffering off;
        proxy_read_timeout 3600s;
    }
}
```

Apache (with `mod_proxy_http` and `mod_headers`):

```apache
<VirtualHost *:443>
    ServerName scourjet.example.com
    # SSLEngine on ...
    ProxyPreserveHost On
    RequestHeader set X-Forwarded-Proto "https"
    ProxyPass        / http://127.0.0.1:8080/ flushpackets=on timeout=3600
    ProxyPassReverse / http://127.0.0.1:8080/
</VirtualHost>
```

Check: `https://scourjet.example.com/health` answers `{"status":"ok"}`, the sign-in works, and a search page shows its
progress live.

## The container

One `app` container from one image: nginx on port 8080, PHP-FPM with two pools (`ui` for pages and actions, `stream`
for the live progress streams, so open tabs can never take the workers that Stop and sign-in need) and the scheduler,
under one supervisor, in one process namespace (Stop finds a search's worker process through `/proc`).

- **User and files**: it runs as uid 10001 on a read-only root filesystem. It writes only to the data volume (`/data`)
  and three tmpfs mounts (`/tmp`, `/run/scourjet`, `/app/app/tmp`). All capabilities are dropped, `no-new-privileges`
  is set, memory and process counts are capped, and there is no Docker socket in it.
- **Secrets**: `.env` reaches the container's environment (so `docker inspect` shows it to anyone who may use Docker).
  The web workers do not inherit it: at start the container writes an allowlist (`SCOURJET_*`, `UJEEBU_*`,
  `ANTHROPIC_*`, `SJ_*`) to a mode-600 file on its own tmpfs, which PHP-FPM's pools name (`env[SCOURJET_ENV_FILE]`).
- **Start**, before anything is served: the data folder must be writable and in a format this image reads; runs a stop
  or a crash left "running" are marked interrupted at once (`scourjet runs:reconcile`), the demo search is imported
  once, and the maintenance the last stop set is turned off (maintenance set by you or an upgrade stays on).
- **Stop** (`docker compose stop`, within the 60 seconds Compose gives it): maintenance on, the scheduler's tick
  finishes, running passes and planners are stopped (pass ends get up to 30 seconds), then nginx and PHP-FPM finish their
  requests. If nginx, PHP-FPM or the supervisor dies, the container exits and Docker restarts it.
- **Health**: `/health` through nginx and PHP, every 30 seconds (`docker compose ps` shows it).
- **Logs**: requests (path only, never the query), the scheduler and PHP's errors go to `docker compose logs`, rotated
  at 5 x 10 MB. Each search's run log stays in the data volume.

### Building the image

The installer builds it (above). By hand, from the public source tree (the build installs the PHP packages,
[Taphra](https://github.com/taphra/taphra) among them, from Packagist):

```sh
docker build -t scourjet:local .
sh deploy/selfhost/install.sh --image scourjet:local
```

The base images are pinned by digest in the `Dockerfile`, the PHP packages (Taphra included) by `composer.lock`. The
build fails if an extension ScourJet needs is missing or `password_hash` lacks Argon2id. Docker keeps the build's
layers to make the next build faster: `docker builder prune` frees that space (for every image built on this machine,
not only ScourJet's).

## Manual install, without the script

```sh
mkdir -m 700 ~/scourjet && cd ~/scourjet
# IMAGE: your build (Building the image, above), for example scourjet:local
# compose.yaml: from the release page, or from the image:
docker run --rm --network none --entrypoint cat IMAGE /app/deploy/selfhost/compose.yaml > compose.yaml
(umask 077; { echo "SCOURJET_IMAGE=IMAGE"; echo "SCOURJET_PORT=8080"; docker run --rm --network none IMAGE scourjet env:init; } > .env.tmp && mv .env.tmp .env)
docker compose up -d --wait
docker compose exec app scourjet setup:token
```

`env:init` starts nothing and touches no storage. Without `COMPOSE_PROJECT_NAME` in `.env`, the folder's name is the
project name (and names the volume).

`install.sh` upgrades only the installs it made (it finds them by their `.scourjet-install`). A manual install is
upgraded by hand, the same steps: `docker compose exec app scourjet maintenance on`, wait until
`docker compose exec app scourjet runs:active` says nothing runs, `docker compose stop`, a backup (above, with
`run --rm --no-deps`), the new `SCOURJET_IMAGE` in `.env`, `docker compose up -d --wait`, then
`docker compose exec app scourjet maintenance off`.

## Supply chain

Release assets are versioned and immutable: `install.sh`, `compose.yaml`, the source tarball and `SHA256SUMS` over the
three. `https://scourjet.com/install.sh` only redirects to `install.sh` on a release of `github.com/ujeebu/scourjet`,
never to another host, repository or file. `install.sh` names the source tarball by its SHA-256 and builds nothing
else (a release that publishes an image names it by its manifest-list digest); it checks the image's platform. The
build inputs are pinned (base image digests, `composer.lock`); Debian's packages come from the base image's Debian
release at build time. The installer does not verify signatures in the beta: checking `SHA256SUMS` proves the download
is intact, not who made it.

## Other systems

The 1.0 beta supports Linux with Docker Engine. Docker Desktop on macOS or Windows, WSL2, OrbStack, Colima, rootless
Docker and Podman are **unverified**: the image may work there, but the installer refuses anything but Linux, and the
manual install above is at your own risk. The installer builds the image for the machine it runs on: linux/amd64,
or linux/arm64 on a 64-bit ARM machine (both base images publish both).

Running from source without Docker (PHP 8.4 with intl, zip, pcntl, gd and mbstring, `composer install`, `php -S` with
the router and the scheduler from cron) is for developers: it runs in development mode, without the sign-in gate unless
`SCOURJET_LOCAL_GATE=1`, and must never be reachable from another machine.

## Troubleshooting

| What you see | What to do |
|---|---|
| `port 8080 is already in use` | pick another: `--port 8181` |
| Over SSH, the `ssh -L` line stops with `Address already in use`, or the browser says "ScourJet does not answer on this address" | ScourJet answers only on `localhost:<port>`, the port it was installed with, so the tunnel uses that port on your computer too. Free it there, or set `SCOURJET_PORT` in `.env` to a port free on both machines, run `docker compose up -d`, and, before setup is done, make a new setup link (`docker compose exec app scourjet setup:token`). |
| `Docker does not answer` | start Docker (`systemctl status docker`), or add your user to the `docker` group (root-equivalent) |
| The install waits, then "did not become healthy" | `docker compose logs app`: the lines starting `scourjet: not serving:` say why |
| `not serving: The storage folder /data/storage is not writable` | the data volume was replaced by a folder of your own: it must belong to uid 10001 (`chown -R 10001:10001` that folder), or go back to the named volume |
| `not serving: ... written by a newer ScourJet` | you started an older image on newer data: set `SCOURJET_IMAGE` back, or restore a backup made before the upgrade |
| "ScourJet is being updated" in the browser | maintenance is on (an upgrade stopped half way, or you set it): `docker compose exec app scourjet maintenance status`, then `... maintenance off` |
| The setup link says it expired or was used | `docker compose exec app scourjet setup:token` (only before setup is finished) |
| Lost the admin password | `docker compose exec app scourjet password` (signs every browser out) |
| `400` behind a proxy | the proxy changes `Host`: keep it (`ProxyPreserveHost On`, `proxy_set_header Host $host`) and set `SCOURJET_PUBLIC_URL` |
| `403` on every form behind a proxy | the browser's origin is not `SCOURJET_PUBLIC_URL` (scheme, host and port must match), or the proxy strips `Origin` |
| The progress does not update live behind a proxy | the proxy buffers the stream: `proxy_buffering off` (nginx), `flushpackets=on` (Apache) |
| A search stopped with "interrupted" after a restart | expected: a stop or a crash interrupts the pass it was in. Retry or Resume it. |
