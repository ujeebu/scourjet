#!/bin/sh
# ScourJet 1.0 beta: the self-hosted installer. Read it before you run it.
#
#   sh install.sh [--dir DIR] [--port PORT] [--bind ADDRESS] [--public-url URL] [--name NAME] [--yes] [--dry-run]
#
# What it does, and nothing else:
#   1. checks: Linux; Docker Engine answers on this machine (never a remote context); Compose 2.20 or later; the port is
#      free; 2 GB of memory and 3 GB free where Docker keeps its images; the folder is empty or a ScourJet install;
#   2. gets the ScourJet image and checks it is for this machine. The 1.0 beta builds it here: it downloads the release's
#      source tarball (the one this installer names, checked against its SHA-256) and builds it with its Dockerfile, or
#      builds the source tree it runs from (sh deploy/selfhost/install.sh in a clone). A release that publishes an image
#      names it here instead, by digest, and it is pulled;
#   3. writes the folder (~/scourjet, mode 700, under umask 077): compose.yaml (taken from the image), .env (mode 600:
#      the port, the image, and new secrets from `scourjet env:init` in the image), backups/;
#   4. starts it (docker compose up -d --wait), then prints the one-time setup link. Provider keys are entered in the
#      browser, never here.
# Run again in the same folder, it upgrades: maintenance on, waits for running searches, stops, backs the data up to
# backups/, gets the new image, starts it, maintenance off. It never rewrites your secrets, and never migrates the
# storage without saying so. It never installs Docker, never asks for sudo, and fetches nothing but the source (or the
# image) and what the image's build needs (the base images, Debian's and PHP's packages). It sends nothing anywhere.
#
# Uninstall: docs/self-hosted/install.md, or the lines this script prints at the end.

set -u

SJ_VERSION='1.0.0-beta.1'
# The install guide of this version, by address: an install made with the one-line command has no docs folder.
SJ_DOCS="https://github.com/ujeebu/scourjet/blob/v$SJ_VERSION/docs/self-hosted/install.md"
# Where the image comes from, stamped by the release (deploy/selfhost/release-assets.sh); all empty in the repository's
# copy, which builds the source tree it sits in (or takes --source or --image):
#   SJ_IMAGE          a published image, <registry>/<name>:<version>@sha256:<manifest-list digest>: pulled;
#   SJ_SOURCE_URL     the release's source tarball, with SJ_SOURCE_SHA256 its checksum: downloaded, checked, built here
#                     (the beta's way: no image is published for it).
SJ_IMAGE=''
SJ_SOURCE_URL=''
SJ_SOURCE_SHA256=''

SJ_MIN_COMPOSE_MINOR=20     # Compose 2.20 (up --wait, --wait-timeout)
SJ_MIN_MEM_MB=1900          # "2 GB" machines report a little less
SJ_MIN_DISK_MB=3072
SJ_DRAIN_SECONDS=600

say()  { printf '%s\n' "$*"; }
step() { printf '\n==> %s\n' "$*"; }
note() { printf '    %s\n' "$*"; }
warn() { printf 'warning: %s\n' "$*" >&2; }
die()  { printf 'error: %s\n' "$*" >&2; exit 1; }

usage() {
    cat <<EOF
ScourJet installer (1.0 beta)

  sh install.sh [options]

  --dir DIR          where the install lives (default: ~/scourjet)
  --port PORT        the port on this machine (default: 8080)
  --bind ADDRESS     the address it listens on (default: 127.0.0.1, this machine only)
  --public-url URL   the https address a reverse proxy serves it on (https://scourjet.example.com)
  --name NAME        the Compose project name, which names the data volume NAME_data (default: scourjet)
  --source PATH      build the image from this source: a folder (a clone) or the release's .tar.gz
  --image IMAGE      install this image instead of building one (your own build: scourjet:local)
  --stop-passes      upgrade without waiting: running searches stop now (they can be resumed after)
  --yes              do not ask before installing or upgrading
  --dry-run          check, then print what would be written and run; change nothing, print no secret
  --help             this text

Run again in the same folder to upgrade. The rest (backup, restore, uninstall): $SJ_DOCS
EOF
}

# ── Arguments ─────────────────────────────────────────────────────────────────────────────────────────────────────────

parse_args() {
    DIR="${HOME:-}/scourjet"
    NAME='scourjet'
    PORT='8080'
    BIND='127.0.0.1'
    PUBLIC_URL=''
    IMAGE=''
    IMAGE_GIVEN=''
    SOURCE=''
    DRY_RUN=0
    YES=0
    STOP_PASSES=0
    GIVEN_SETTINGS=''
    while [ "$#" -gt 0 ]; do
        case "$1" in
            --dir) need_value "$@"; DIR="$2"; shift 2 ;;
            --dir=*) DIR="${1#*=}"; shift ;;
            --name) need_value "$@"; NAME="$2"; GIVEN_SETTINGS="$GIVEN_SETTINGS --name"; shift 2 ;;
            --name=*) NAME="${1#*=}"; GIVEN_SETTINGS="$GIVEN_SETTINGS --name"; shift ;;
            --port) need_value "$@"; PORT="$2"; GIVEN_SETTINGS="$GIVEN_SETTINGS --port"; shift 2 ;;
            --port=*) PORT="${1#*=}"; GIVEN_SETTINGS="$GIVEN_SETTINGS --port"; shift ;;
            --bind) need_value "$@"; BIND="$2"; GIVEN_SETTINGS="$GIVEN_SETTINGS --bind"; shift 2 ;;
            --bind=*) BIND="${1#*=}"; GIVEN_SETTINGS="$GIVEN_SETTINGS --bind"; shift ;;
            --public-url) need_value "$@"; PUBLIC_URL="$2"; GIVEN_SETTINGS="$GIVEN_SETTINGS --public-url"; shift 2 ;;
            --public-url=*) PUBLIC_URL="${1#*=}"; GIVEN_SETTINGS="$GIVEN_SETTINGS --public-url"; shift ;;
            --image) need_value "$@"; IMAGE_GIVEN="$2"; shift 2 ;;
            --image=*) IMAGE_GIVEN="${1#*=}"; shift ;;
            --source) need_value "$@"; SOURCE="$2"; shift 2 ;;
            --source=*) SOURCE="${1#*=}"; shift ;;
            --stop-passes) STOP_PASSES=1; shift ;;
            --yes|-y) YES=1; shift ;;
            --dry-run) DRY_RUN=1; shift ;;
            --help|-h) usage; exit 0 ;;
            --version) say "$SJ_VERSION"; exit 0 ;;
            *) usage >&2; die "unknown option: $1" ;;
        esac
    done
    [ -n "${HOME:-}" ] || [ "$DIR" != '/scourjet' ] || die "HOME is not set: pass --dir"
    [ -z "$IMAGE_GIVEN" ] || [ -z "$SOURCE" ] || die "pass --image or --source, not both"
    case "$DIR" in /*) ;; *) DIR="$(pwd)/$DIR" ;; esac
    DIR="${DIR%/}"
    printf '%s' "$NAME" | grep -Eq '^[a-z0-9][a-z0-9_-]{0,62}$' \
        || die "--name: lower-case letters, digits, - and _ only (it names the Compose project and its volume)"
    case "$PORT" in ''|*[!0-9]*) die "--port: a number from 1 to 65535" ;; *) ;; esac
    if [ "$PORT" -lt 1 ] || [ "$PORT" -gt 65535 ]; then die "--port: a number from 1 to 65535"; fi
    printf '%s' "$BIND" | grep -Eq '^([0-9]{1,3}\.){3}[0-9]{1,3}$' || die "--bind: an IPv4 address (127.0.0.1, or 0.0.0.0 for every address)"
    if [ -n "$PUBLIC_URL" ]; then
        PUBLIC_URL="${PUBLIC_URL%/}"
        printf '%s' "$PUBLIC_URL" | grep -Eq '^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?$' \
            || die "--public-url: scheme and host only, no path (https://scourjet.example.com)"
    fi
}

need_value() {
    if [ "$#" -lt 2 ] || [ -z "$2" ]; then die "$1 needs a value"; fi
}

# ── Checks ────────────────────────────────────────────────────────────────────────────────────────────────────────────

check_system() {
    step "Checking this machine"
    [ "$(uname -s)" = Linux ] || die "the 1.0 beta installs on Linux only (Docker Engine). On macOS or Windows, see $SJ_DOCS#other-systems"
    command -v docker >/dev/null 2>&1 || die "Docker is not installed. Install Docker Engine (https://docs.docker.com/engine/install/), then run this again. This script never installs it."
    case "${DOCKER_HOST:-}" in
        ''|unix://*) ;;
        *) die "DOCKER_HOST points at another machine ($DOCKER_HOST): run this on the machine ScourJet will run on." ;;
    esac
    sj_ctx_host="$(docker context inspect --format '{{.Endpoints.docker.Host}}' 2>/dev/null || true)"
    case "$sj_ctx_host" in
        ''|unix://*) ;;
        *) die "the current Docker context talks to another machine ($sj_ctx_host): run this on the machine ScourJet will run on, or switch with docker context use default." ;;
    esac
    if ! sj_info="$(docker info --format '{{.OSType}} {{.Architecture}} {{.DockerRootDir}}' 2>&1)"; then
        printf '%s\n' "$sj_info" | tail -n 3 >&2
        die "Docker does not answer (docker info failed): is it running, and may this user use it?"
    fi
    # shellcheck disable=SC2086
    set -- $sj_info
    DOCKER_OS="$1"; DOCKER_ARCH="$2"; DOCKER_ROOT="${3:-}"
    [ "$DOCKER_OS" = linux ] || die "Docker runs $DOCKER_OS containers here; ScourJet needs Linux containers."
    note "Docker Engine: ok ($(docker version --format '{{.Server.Version}}' 2>/dev/null || echo '?'), $DOCKER_ARCH)"
    if [ "$(id -u)" != 0 ] && id -nG 2>/dev/null | tr ' ' '\n' | grep -qx docker; then
        note "(you are in the docker group: that group is root-equivalent on this machine)"
    fi

    sj_compose="$(docker compose version --short 2>/dev/null || true)"
    [ -n "$sj_compose" ] || die "Docker Compose v2 is missing (docker compose). Install the compose plugin, 2.$SJ_MIN_COMPOSE_MINOR or later."
    sj_cv="${sj_compose#v}"
    sj_major="${sj_cv%%.*}"; sj_rest="${sj_cv#*.}"; sj_minor="${sj_rest%%.*}"
    case "$sj_major$sj_minor" in *[!0-9]*|'') die "cannot read the Compose version ($sj_compose): 2.$SJ_MIN_COMPOSE_MINOR or later is needed." ;; *) ;; esac
    if [ "$sj_major" -lt 2 ] || { [ "$sj_major" -eq 2 ] && [ "$sj_minor" -lt "$SJ_MIN_COMPOSE_MINOR" ]; }; then
        die "Docker Compose $sj_compose is too old: 2.$SJ_MIN_COMPOSE_MINOR or later is needed."
    fi
    note "Docker Compose: ok ($sj_compose)"

    sj_mem="$(awk '/^MemTotal:/ { print int($2 / 1024) }' /proc/meminfo 2>/dev/null || echo 0)"
    [ "${sj_mem:-0}" -ge "$SJ_MIN_MEM_MB" ] || die "this machine has ${sj_mem} MB of memory: ScourJet needs 2 GB."
    note "Memory: ok (${sj_mem} MB)"
}

check_disk() {
    sj_free="$(df -Pk "${DOCKER_ROOT:-/}" 2>/dev/null | awk 'NR == 2 { print int($4 / 1024) }')"
    if [ -z "$sj_free" ]; then
        warn "could not read the free space where Docker keeps its images (${DOCKER_ROOT:-?}); about 1 GB is needed for the image."
        return 0
    fi
    [ "$sj_free" -ge "$SJ_MIN_DISK_MB" ] || die "only ${sj_free} MB free where Docker keeps its images (${DOCKER_ROOT}): 3 GB are needed."
    note "Disk: ok (${sj_free} MB free for Docker)"
}

# Whether something listens on TCP port $1 on this machine (any address), from /proc/net (no tool needed).
port_in_use() {
    sj_hex="$(printf '%04X' "$1")"
    for sj_f in /proc/net/tcp /proc/net/tcp6; do
        [ -r "$sj_f" ] || continue
        if awk -v want="$sj_hex" 'NR > 1 && $4 == "0A" { n = split($2, a, ":"); if (toupper(a[n]) == want) found = 1 } END { exit found ? 0 : 1 }' "$sj_f"; then
            return 0
        fi
    done
    return 1
}

check_port() {
    if port_in_use "$PORT"; then
        die "port $PORT is already in use on this machine. Choose another with --port (ScourJet never picks one for you)."
    fi
    note "Port $PORT: free"
}

check_folder() {
    if [ -e "$DIR" ] && [ ! -d "$DIR" ]; then die "$DIR exists and is not a folder."; fi
    if [ -d "$DIR" ] && [ -n "$(ls -A "$DIR" 2>/dev/null)" ]; then
        die "$DIR is not empty and is not a ScourJet install: choose another folder with --dir."
    fi
    if docker volume inspect "${NAME}_data" >/dev/null 2>&1; then
        die "a Docker volume named ${NAME}_data already exists (another install, or one uninstalled with its data kept). Choose another --name, or, if you mean to delete that data, docker volume rm ${NAME}_data."
    fi
    if [ -n "$(docker ps -aq --filter "label=com.docker.compose.project=$NAME" 2>/dev/null)" ]; then
        die "a Compose project named $NAME already exists on this machine: choose another --name."
    fi
    note "Folder: $DIR"
}

# ── The image ─────────────────────────────────────────────────────────────────────────────────────────────────────────

machine_arch() {
    case "$1" in
        x86_64|amd64) echo amd64 ;;
        aarch64|arm64) echo arm64 ;;
        *) echo "$1" ;;
    esac
}

# The source tree this script sits in (<tree>/deploy/selfhost/install.sh, in a clone or the unpacked tarball), or nothing.
script_tree() {
    case "$0" in */install.sh|install.sh) ;; *) return 0 ;; esac
    sj_t="$(cd "$(dirname "$0")/../.." 2>/dev/null && pwd)" || return 0
    if [ -f "$sj_t/Dockerfile" ] && [ -f "$sj_t/composer.json" ] && [ -f "$sj_t/deploy/selfhost/compose.yaml" ]; then
        printf '%s' "$sj_t"
    fi
}

# Where the image comes from, first match wins: --image (used, pulled if missing); --source (a folder or a tarball,
# built); the source tree this script sits in (built); the release's stamped image (pulled); the release's stamped
# source tarball (downloaded, checked, built). Sets IMAGE, and BUILD_KIND (tree, tarball, url; empty: no build) with
# BUILD_SRC. A tree builds as scourjet:local, a release's tarball as scourjet:<version>.
choose_image() {
    BUILD_KIND=''
    BUILD_SRC=''
    if [ -n "$IMAGE_GIVEN" ]; then IMAGE="$IMAGE_GIVEN"; return 0; fi
    if [ -n "$SOURCE" ]; then
        case "$SOURCE" in /*) ;; *) SOURCE="$(pwd)/$SOURCE" ;; esac
        if [ -d "$SOURCE" ]; then BUILD_KIND=tree; BUILD_SRC="${SOURCE%/}"; IMAGE='scourjet:local'
        elif [ -f "$SOURCE" ]; then BUILD_KIND=tarball; BUILD_SRC="$SOURCE"; IMAGE="scourjet:$SJ_VERSION"
        else die "--source: no such folder or file: $SOURCE"
        fi
        return 0
    fi
    sj_tree="$(script_tree)"
    if [ -n "$sj_tree" ]; then BUILD_KIND=tree; BUILD_SRC="$sj_tree"; IMAGE='scourjet:local'; return 0; fi
    if [ -n "$SJ_IMAGE" ]; then IMAGE="$SJ_IMAGE"; return 0; fi
    if [ -n "$SJ_SOURCE_URL" ]; then BUILD_KIND=url; BUILD_SRC="$SJ_SOURCE_URL"; IMAGE="scourjet:$SJ_VERSION"; return 0; fi
    die "this copy of install.sh names no source and no image (the release's copy does): run it from a source tree (sh deploy/selfhost/install.sh), or pass --source FOLDER|TARBALL, or --image IMAGE"
}

# A private work folder for the download and the unpacked source, removed when the script ends.
work_dir() {
    [ -n "${SJ_WORK:-}" ] && return 0
    SJ_WORK="$(mktemp -d "${TMPDIR:-/tmp}/scourjet-install.XXXXXX")" || die "could not make a temporary folder (set TMPDIR to another place)"
    trap 'rm -rf "$SJ_WORK"' EXIT
    trap 'exit 130' INT TERM
}

# Downloads $1 to $2 over https only (redirects too), with curl or wget.
download() {
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL --proto '=https' --proto-redir '=https' -o "$2" "$1"
    elif command -v wget >/dev/null 2>&1; then
        wget -q --https-only -O "$2" "$1"
    else
        return 1
    fi
}

# Builds IMAGE from BUILD_SRC: a tree as it is; a tarball (BUILD_KIND tarball, or url once downloaded) after its checksum
# is checked against the release's and it is unpacked. A tarball's image carries its checksum as a label, so running the
# same release's installer again reuses that image instead of building it again.
build_image() {
    sj_label=''
    if [ "$BUILD_KIND" = tree ]; then
        sj_ctx="$BUILD_SRC"
    else
        if [ "$BUILD_KIND" = url ]; then
            work_dir
            sj_tar="$SJ_WORK/source.tar.gz"
            note "Downloading $BUILD_SRC"
            download "$BUILD_SRC" "$sj_tar" || die "could not download $BUILD_SRC (it needs curl or wget). Download it from the release page and pass it: --source FILE"
        else
            sj_tar="$BUILD_SRC"
        fi
        sj_sha="$(sha_of "$sj_tar")"
        [ -n "$sj_sha" ] || die "could not read $sj_tar (sha256sum is needed)"
        if [ -n "$SJ_SOURCE_SHA256" ] && [ "$sj_sha" = "$SJ_SOURCE_SHA256" ]; then
            note "Source: checksum ok (sha256 $sj_sha)"
        elif [ "$BUILD_KIND" = url ]; then
            die "the downloaded source does not match this release's checksum (sha256 ${SJ_SOURCE_SHA256:-none named}, got $sj_sha): nothing was installed."
        elif [ -n "$SJ_SOURCE_SHA256" ]; then
            warn "$sj_tar is not this release's source tarball (sha256 $sj_sha): building it anyway, as you asked."
        else
            note "Source: $sj_tar (sha256 $sj_sha)"
        fi
        if [ "$(docker image inspect --format '{{index .Config.Labels "com.scourjet.source.sha256"}}' "$IMAGE" 2>/dev/null)" = "$sj_sha" ]; then
            note "Image: $IMAGE (built from this source already)"
            return 0
        fi
        work_dir
        sj_ctx="$SJ_WORK/src"
        mkdir "$sj_ctx" || die "could not make $sj_ctx"
        sj_list="$(tar -tzf "$sj_tar" 2>/dev/null)" || die "$sj_tar is not a .tar.gz this script can read"
        if printf '%s\n' "$sj_list" | grep -Eq '^/|(^|/)\.\.(/|$)'; then die "$sj_tar holds paths outside its own folder: refused"; fi
        # The files keep the tarball's modes (the image's user reads them), whatever this shell's umask is.
        (umask 022 && tar -xzf "$sj_tar" -C "$sj_ctx" --no-same-owner) || die "could not unpack $sj_tar"
        set -- "$sj_ctx"/*
        if [ "$#" -eq 1 ] && [ -d "$1" ]; then sj_ctx="$1"; fi
        [ -f "$sj_ctx/Dockerfile" ] || die "$sj_tar has no Dockerfile at its top: not a ScourJet source tarball"
        sj_label="com.scourjet.source.sha256=$sj_sha"
    fi
    note "Building $IMAGE from $sj_ctx (a few minutes the first time: the base images and the packages are downloaded)"
    if [ -n "$sj_label" ]; then
        docker build --build-arg "SCOURJET_VERSION=$SJ_VERSION" --label "$sj_label" -t "$IMAGE" "$sj_ctx" || die "the image did not build (its log is above)"
    else
        docker build --build-arg "SCOURJET_VERSION=$SJ_VERSION" -t "$IMAGE" "$sj_ctx" || die "the image did not build (its log is above)"
    fi
}

# Gets IMAGE (builds it, or pulls it unless it is here), checks its platform, sets IMAGE_ID and IMAGE_VERSION.
get_image() {
    sj_ref="$IMAGE"
    if [ -n "$BUILD_KIND" ]; then
        if [ "$DRY_RUN" = 1 ]; then
            case "$BUILD_KIND" in
                url) note "Image: would download $BUILD_SRC, check it is sha256 $SJ_SOURCE_SHA256, and build $sj_ref from it" ;;
                *) note "Image: would build $sj_ref from $BUILD_SRC" ;;
            esac
            IMAGE_ID=''; IMAGE_VERSION="$SJ_VERSION"
            return 0
        fi
        build_image
    elif docker image inspect "$sj_ref" >/dev/null 2>&1; then
        note "Image: $sj_ref (already on this machine)"
    elif [ "$DRY_RUN" = 1 ]; then
        note "Image: would pull $sj_ref"
        IMAGE_ID=''; IMAGE_VERSION="$SJ_VERSION"
        return 0
    else
        note "Pulling $sj_ref"
        docker pull "$sj_ref" || die "could not pull $sj_ref: can this machine reach the registry?"
    fi
    sj_plat="$(docker image inspect --format '{{.Os}}/{{.Architecture}}' "$sj_ref")"
    sj_want="linux/$(machine_arch "$DOCKER_ARCH")"
    [ "$sj_plat" = "$sj_want" ] || die "the image is for $sj_plat; this machine needs $sj_want."
    IMAGE_ID="$(docker image inspect --format '{{.Id}}' "$sj_ref")"
    IMAGE_VERSION="$(docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.version"}}' "$sj_ref" 2>/dev/null || true)"
    [ -n "$IMAGE_VERSION" ] || IMAGE_VERSION='unknown'
}

# compose.yaml as the image ships it.
image_compose() {
    docker run --rm --network none --entrypoint cat "$1" /app/deploy/selfhost/compose.yaml
}

# ── Files ─────────────────────────────────────────────────────────────────────────────────────────────────────────────

# Writes stdin to $1 through a temporary name in the same folder, then renames it (mode 600 under umask 077).
write_file() {
    sj_tmp="$1.tmp.$$"
    if cat > "$sj_tmp" && mv -f "$sj_tmp" "$1"; then return 0; fi
    rm -f "$sj_tmp"
    die "could not write $1"
}

# The value of KEY in the .env file $1 (the last line naming it), never by sourcing the file.
env_value() {
    sed -n "s/^$2=//p" "$1" | tail -n 1 | sed -e "s/^'\(.*\)'$/\1/" -e 's/^"\(.*\)"$/\1/'
}

# Sets KEY=VALUE in the .env file $1: replaces its line, or appends one. Every other line is kept as it is.
env_set() {
    awk -v k="$2" -v v="$3" 'BEGIN { done = 0 } index($0, k "=") == 1 { if (!done) print k "=" v; done = 1; next } { print } END { if (!done) print k "=" v }' "$1" | write_file "$1"
    chmod 600 "$1"
}

sha_of() {
    sha256sum "$1" 2>/dev/null | cut -d' ' -f1
}

dc() {
    (cd "$DIR" && docker compose "$@")
}

# ── Install ───────────────────────────────────────────────────────────────────────────────────────────────────────────

ask() {
    [ "$YES" = 1 ] && return 0
    sj_answer=''
    if [ -t 0 ]; then
        printf '%s [y/N] ' "$1"; read -r sj_answer
    elif [ -r /dev/tty ]; then
        printf '%s [y/N] ' "$1" > /dev/tty; read -r sj_answer < /dev/tty
    else
        die "no terminal to ask on: run again with --yes"
    fi
    case "$sj_answer" in y|Y|yes|YES|Yes) return 0 ;; *) say "Nothing was changed."; exit 1 ;; esac
}

fresh_install() {
    check_port
    check_disk
    check_folder
    [ "$BIND" = 127.0.0.1 ] || warn "ScourJet will listen on $BIND:$PORT, not only on this machine. Put a TLS reverse proxy in front of it ($SJ_DOCS#reverse-proxy) and keep the port closed to the internet."

    step "Getting the image"
    # A build takes minutes: asked before it starts, not after.
    sj_asked=0
    if [ -n "$BUILD_KIND" ] && [ "$DRY_RUN" != 1 ]; then
        ask "Build the ScourJet $SJ_VERSION image here (a few minutes) and install it in $DIR, on $BIND:$PORT?"
        sj_asked=1
    fi
    get_image

    if [ "$DRY_RUN" = 1 ]; then dry_run_install; return 0; fi
    [ "$sj_asked" = 1 ] || ask "Install ScourJet $IMAGE_VERSION in $DIR, on $BIND:$PORT?"

    step "Writing $DIR"
    umask 077
    mkdir -p "$DIR/backups" || die "could not make $DIR"
    chmod 700 "$DIR" "$DIR/backups"
    sj_secrets="$(docker run --rm --network none "$IMAGE" scourjet env:init)" || die "the image could not make the secrets (scourjet env:init)"
    for sj_k in SCOURJET_MODE SCOURJET_HASH_SALT SCOURJET_APP_KEY; do
        printf '%s\n' "$sj_secrets" | grep -q "^$sj_k=." || die "scourjet env:init gave no $sj_k"
    done
    image_compose "$IMAGE" | write_file "$DIR/compose.yaml"
    {
        say "# ScourJet settings, written by install.sh $SJ_VERSION on $(date -u '+%Y-%m-%d %H:%M UTC'). Keep this file private (mode 600)."
        say "# Change a setting here, then run: docker compose up -d ($SJ_DOCS#settings)."
        say "COMPOSE_PROJECT_NAME=$NAME"
        say "SCOURJET_IMAGE=$IMAGE"
        say "SCOURJET_BIND=$BIND"
        say "SCOURJET_PORT=$PORT"
        say "SCOURJET_PUBLIC_URL=$PUBLIC_URL"
        printf '%s\n' "$sj_secrets"
    } | write_file "$DIR/.env"
    chmod 600 "$DIR/.env" "$DIR/compose.yaml"
    write_marker "$(sha_of "$DIR/compose.yaml")"
    note "compose.yaml, .env (mode 600), backups/"

    step "Starting ScourJet"
    start_stack
    print_link
    print_after
}

# The install's record: the version installed, and the hash of the compose.yaml the installer last wrote ($1), so an
# upgrade knows whether that file was changed by hand.
write_marker() {
    {
        say "# ScourJet install, written by install.sh: what it installed. Do not edit."
        say "SJ_INSTALLED_VERSION=$IMAGE_VERSION"
        say "SJ_COMPOSE_SHA256=$1"
    } | write_file "$DIR/.scourjet-install"
}

start_stack() {
    if ! dc up -d --wait --wait-timeout 180; then
        dc logs --no-color --tail 40 app >&2 || true
        die "ScourJet did not become healthy. Its log is above; $SJ_DOCS#troubleshooting"
    fi
}

print_link() {
    sj_out="$(dc exec -T app scourjet setup:token --json 2>/dev/null)"
    sj_code=$?
    sj_base="${PUBLIC_URL:-http://localhost:$PORT}"
    if [ "$sj_code" = 3 ]; then
        step "ScourJet is running: sign in at $sj_base/login"
        return 0
    fi
    sj_url="$(printf '%s' "$sj_out" | sed -n 's/.*"url":"\([^"]*\)".*/\1/p')"
    [ -n "$sj_url" ] || die "could not make the setup link: run  cd $DIR && docker compose exec app scourjet setup:token"
    step "ScourJet is running. Open this link within 60 minutes to set it up (it works once):"
    say ""
    say "    $sj_url"
    say ""
    say "ScourJet needs an AI (Anthropic, OpenAI, or an OpenAI-compatible endpoint such as a model on your own machine) and a"
    say "way to read the web: one Ujeebu key for search and pages (Ujeebu makes ScourJet), or the page and search APIs you"
    say "already use (ScrapingBee, ZenRows, Zyte API, ScraperAPI, Firecrawl, Bright Data, Serper, SerpApi), or the built-in"
    say "fetcher for pages."
    say "Each provider bills you directly."
    say "You choose them in the browser; you can also add them later."
    if [ -n "${SSH_CONNECTION:-}" ] && [ -z "$PUBLIC_URL" ]; then
        # shellcheck disable=SC2086
        set -- $SSH_CONNECTION
        say ""
        say "You are on this machine over SSH. On your own computer, run this first, then open the link there:"
        say "    ssh -N -o ExitOnForwardFailure=yes -L $PORT:127.0.0.1:$PORT $(id -un)@${3:-this-server}"
        say "Use port $PORT on both ends: ScourJet answers only on localhost:$PORT. If it is taken on your computer, free it, or set"
        say "SCOURJET_PORT in $DIR/.env to a port free on both, run docker compose up -d there, and make a new link (below)."
    fi
    say "A new link, if this one expires: cd $DIR && docker compose exec app scourjet setup:token"
}

print_after() {
    sj_img="$(env_value "$DIR/.env" SCOURJET_IMAGE)"
    sj_name="$(env_value "$DIR/.env" COMPOSE_PROJECT_NAME)"
    # After an upgrade the image before it is kept to go back to: the uninstall names it too.
    sj_prev="$(env_value "$DIR/.env" SCOURJET_IMAGE_PREVIOUS)"
    [ "$sj_prev" != "$sj_img" ] || sj_prev=''
    cat <<EOF

Day to day, from $DIR:
    docker compose ps        docker compose logs -f app        docker compose stop        docker compose start
Upgrade: run a newer release's install.sh with --dir $DIR
Backup, restore and settings: $SJ_DOCS
Uninstall (the data stays in the volume ${sj_name}_data; .env and backups/ stay in $DIR):
    cd $DIR && docker compose down && docker image rm $sj_img${sj_prev:+ $sj_prev}
To delete the data too: cd $DIR && docker compose down --volumes, then remove $DIR
Docker keeps the image build's cache: docker builder prune frees it (for every image built on this machine).
EOF
}

dry_run_install() {
    step "Dry run: nothing was written or started"
    say "Would make $DIR (mode 700) and $DIR/backups (700), under umask 077, and write:"
    say ""
    say "--- $DIR/compose.yaml (mode 600, taken from the image)"
    if [ -n "${IMAGE_ID:-}" ]; then image_compose "$IMAGE"; else say "(the image's deploy/selfhost/compose.yaml, once it is built or pulled)"; fi
    say "--- $DIR/.env (mode 600)"
    say "COMPOSE_PROJECT_NAME=$NAME"
    say "SCOURJET_IMAGE=$IMAGE"
    say "SCOURJET_BIND=$BIND"
    say "SCOURJET_PORT=$PORT"
    say "SCOURJET_PUBLIC_URL=$PUBLIC_URL"
    say "SCOURJET_MODE=production"
    say "SCOURJET_HASH_SALT=<48 random characters, made by: docker run --rm --network none $IMAGE scourjet env:init>"
    say "SCOURJET_APP_KEY=<64 random hex characters, made by the same command>"
    say "--- $DIR/.scourjet-install (the version installed, the hash of compose.yaml)"
    say ""
    say "Then run:"
    say "    cd $DIR && docker compose up -d --wait --wait-timeout 180"
    say "    cd $DIR && docker compose exec -T app scourjet setup:token --json     (prints the setup link)"
}

# ── Upgrade ───────────────────────────────────────────────────────────────────────────────────────────────────────────

running() {
    [ -n "$(dc ps -q --status running app 2>/dev/null)" ]
}

# Waits until no pass, planner or pass end runs (scourjet runs:active), up to SJ_DRAIN_SECONDS.
drain() {
    sj_waited=0
    while :; do
        sj_active="$(dc exec -T app scourjet runs:active --json 2>/dev/null || true)"
        sj_n="$(printf '%s' "$sj_active" | sed -n 's/.*"passes":\([0-9]*\),"planning":\([0-9]*\),"pass_ends":\([0-9]*\).*/\1 \2 \3/p')"
        if [ -z "$sj_n" ]; then warn "could not ask what is running (scourjet runs:active): going on"; return 0; fi
        # shellcheck disable=SC2086
        set -- $sj_n
        [ "$(( $1 + $2 + $3 ))" -eq 0 ] && return 0
        if [ "$sj_waited" -ge "$SJ_DRAIN_SECONDS" ]; then
            say "Still running after $SJ_DRAIN_SECONDS seconds: $1 pass(es), $2 planning, $3 pass end(s)."
            say "Maintenance stays on, so no new pass starts and the searches stop after the pass they are in."
            say "Run this again later, or with --stop-passes to stop them now (they can be resumed after the upgrade)."
            say "To cancel the upgrade instead: cd $DIR && docker compose exec app scourjet maintenance off"
            exit 1
        fi
        [ "$(( sj_waited % 30 ))" -eq 0 ] && note "waiting for $1 pass(es), $2 planning, $3 pass end(s) to finish (Stop them in the browser, or Ctrl-C)"
        sleep 5
        sj_waited=$(( sj_waited + 5 ))
    done
}

upgrade() {
    if [ ! -f "$DIR/.env" ] || [ ! -f "$DIR/compose.yaml" ]; then
        die "$DIR looks like a ScourJet install but has no .env or compose.yaml: restore them, or install in another folder."
    fi
    [ -z "$GIVEN_SETTINGS" ] || warn "ignored on an existing install:$GIVEN_SETTINGS. Change the setting in $DIR/.env, then: cd $DIR && docker compose up -d"
    NAME="$(env_value "$DIR/.env" COMPOSE_PROJECT_NAME)"
    PORT="$(env_value "$DIR/.env" SCOURJET_PORT)"
    PORT="${PORT:-8080}"
    PUBLIC_URL="$(env_value "$DIR/.env" SCOURJET_PUBLIC_URL)"
    sj_old="$(env_value "$DIR/.env" SCOURJET_IMAGE)"
    sj_old_version="$(env_value "$DIR/.scourjet-install" SJ_INSTALLED_VERSION)"
    note "Install: $DIR (project ${NAME:-?}, version ${sj_old_version:-?})"

    step "Getting the image"
    [ -z "$BUILD_KIND" ] || [ "$DRY_RUN" = 1 ] || check_disk
    get_image
    sj_running_id="$(docker inspect --format '{{.Image}}' "$(dc ps -aq app 2>/dev/null | head -n 1)" 2>/dev/null || true)"
    if [ "$sj_old" = "$IMAGE" ] && { [ -z "$sj_running_id" ] || [ "$sj_running_id" = "${IMAGE_ID:-}" ]; }; then
        step "ScourJet $IMAGE_VERSION is installed already: making sure it runs"
        [ "$DRY_RUN" = 1 ] && { say "Would run: cd $DIR && docker compose up -d --wait"; return 0; }
        start_stack
        print_link
        print_after
        return 0
    fi

    sj_backup="$DIR/backups/pre-upgrade-${sj_old_version:-unknown}-to-$IMAGE_VERSION-$(date -u '+%Y%m%d-%H%M%S').tar.gz"
    if [ "$DRY_RUN" = 1 ]; then
        step "Dry run: the upgrade from ${sj_old_version:-?} to $IMAGE_VERSION would run"
        say "    docker compose exec -T app scourjet maintenance on --note='upgrade to $IMAGE_VERSION'"
        say "    docker compose exec -T app scourjet runs:active --json      (until nothing runs, up to $SJ_DRAIN_SECONDS s)"
        say "    docker compose stop app"
        say "    docker compose run --rm --no-deps -T --entrypoint tar app -C /data --exclude=storage/meta/maintenance.json -czf - storage > $sj_backup"
        say "    .env: SCOURJET_IMAGE=$IMAGE, SCOURJET_IMAGE_PREVIOUS=$sj_old   (every other line kept)"
        say "    compose.yaml: the new image's, if yours is unchanged (else written beside it as compose.yaml.new)"
        say "    scourjet migrate, only if the new image has migrations (it says so first)"
        say "    docker compose up -d --wait; docker compose exec -T app scourjet maintenance off"
        return 0
    fi
    ask "Upgrade ScourJet in $DIR from ${sj_old_version:-?} to $IMAGE_VERSION? It stops for about a minute."

    if running; then
        step "Maintenance on: nothing new starts"
        dc exec -T app scourjet maintenance on "--note=upgrade to $IMAGE_VERSION" >/dev/null || die "could not turn maintenance on"
        if [ "$STOP_PASSES" = 1 ]; then note "--stop-passes: running searches stop now"; else drain; fi
    fi

    step "Stopping"
    dc stop app >/dev/null || die "could not stop ScourJet"

    step "Backing up the data to $sj_backup"
    sj_need_kb="$(dc run --rm --no-deps -T --entrypoint du app -sk /data 2>/dev/null | awk '{ print $1 }' | tail -n 1)"
    sj_have_kb="$(df -Pk "$DIR/backups" | awk 'NR == 2 { print $4 }')"
    if [ -n "$sj_need_kb" ] && [ -n "$sj_have_kb" ] && [ "$sj_have_kb" -lt "$(( sj_need_kb + 102400 ))" ]; then
        die "not enough space in $DIR/backups for the backup (${sj_need_kb} KB of data, ${sj_have_kb} KB free). ScourJet is stopped; start it again with: cd $DIR && docker compose start"
    fi
    umask 077
    # The maintenance flag is left out: a restored backup must not come back in maintenance.
    if ! dc run --rm --no-deps -T --entrypoint tar app -C /data --exclude=storage/meta/maintenance.json --exclude=storage/meta/maintenance.json.lock -czf - storage > "$sj_backup.partial"; then
        rm -f "$sj_backup.partial"
        die "the backup failed. ScourJet is stopped and unchanged; start it again with: cd $DIR && docker compose start"
    fi
    mv -f "$sj_backup.partial" "$sj_backup"
    note "$(du -h "$sj_backup" | cut -f1) written"

    step "Switching to $IMAGE_VERSION"
    # A rebuild under the same tag (scourjet:local) moved the tag: the image that ran keeps a name of its own to go back to.
    sj_prev="$sj_old"
    if [ "$sj_old" = "$IMAGE" ] && [ -n "$sj_running_id" ] && [ "$sj_running_id" != "$IMAGE_ID" ]; then
        sj_prev="${IMAGE%:*}:previous"
        docker tag "$sj_running_id" "$sj_prev" || die "could not tag the image that ran as $sj_prev"
        note "the image that ran is now $sj_prev"
    fi
    env_set "$DIR/.env" SCOURJET_IMAGE_PREVIOUS "$sj_prev"
    env_set "$DIR/.env" SCOURJET_IMAGE "$IMAGE"
    sj_recorded="$(env_value "$DIR/.scourjet-install" SJ_COMPOSE_SHA256)"
    if [ -z "$sj_recorded" ] || [ "$(sha_of "$DIR/compose.yaml")" = "$sj_recorded" ]; then
        image_compose "$IMAGE" | write_file "$DIR/compose.yaml"
        sj_recorded="$(sha_of "$DIR/compose.yaml")"
        note "compose.yaml: the new version's"
    else
        image_compose "$IMAGE" | write_file "$DIR/compose.yaml.new"
        warn "compose.yaml was changed by hand, so it is kept; the new version's is compose.yaml.new beside it. Keep your changes in compose.override.yaml instead."
    fi
    chmod 600 "$DIR/compose.yaml" 2>/dev/null || true

    if docker run --rm --network none "$IMAGE" scourjet help 2>/dev/null | grep -q '^ *migrate '; then
        step "This version changes the storage format: running scourjet migrate (the backup above is the way back)"
        if ! dc run --rm --no-deps -T app scourjet migrate; then
            die "the migration failed; ScourJet stays stopped. To go back: set SCOURJET_IMAGE=$sj_old in $DIR/.env, restore $sj_backup ($SJ_DOCS#backup-and-restore), then docker compose up -d."
        fi
    fi

    step "Starting $IMAGE_VERSION"
    start_stack
    dc exec -T app scourjet maintenance off >/dev/null || warn "maintenance is still on: cd $DIR && docker compose exec app scourjet maintenance off"
    write_marker "$sj_recorded"
    say ""
    say "Upgraded to $IMAGE_VERSION. To go back: set SCOURJET_IMAGE to the SCOURJET_IMAGE_PREVIOUS value in $DIR/.env, then"
    say "docker compose up -d; if the new version changed your data, restore $sj_backup first ($SJ_DOCS#backup-and-restore)."
    print_link
    print_after
}

# ── Main ──────────────────────────────────────────────────────────────────────────────────────────────────────────────

main() {
    parse_args "$@"
    choose_image
    say "ScourJet installer $SJ_VERSION$( [ "$DRY_RUN" = 1 ] && printf ' (dry run)')"
    check_system
    if [ -f "$DIR/.scourjet-install" ]; then upgrade; else fresh_install; fi
}

main "$@"
