#!/bin/sh
# The self-hosted release's assets, made in a checkout of the public repository once the release is tagged:
#
#   sh deploy/selfhost/release-assets.sh <out dir> [--ref=v<version>] [--repo=ujeebu/scourjet]
#                                                  [--image=<registry>/<name>:<version>@sha256:<manifest-list digest>]
#
# writes into <out dir>:
#   scourjet-<version>.tar.gz   the release's source (git archive of the tag, under scourjet-<version>/; gzip -n: no
#                               file name or time in it, so the same tag gives the same file);
#   install.sh                  stamped with the version, the tarball's download address on the release page and its
#                               SHA-256: it downloads that tarball, checks it and builds the image on the person's machine
#                               (the beta's way; the build installs the PHP packages, Taphra among them, from Packagist as
#                               the tarball's composer.lock names them, so the lock may name no path package). With
#                               --image (once an image is published, by tag and manifest-list digest) it is stamped with
#                               that image too, and pulls it instead of building;
#   compose.yaml                as the image ships it;
#   SHA256SUMS                  over the three.
# The version is install.sh's SJ_VERSION, and must be the Dockerfile's SCOURJET_VERSION; the tag is v<version> unless
# --ref names another. Run in a tree that is not a git checkout (bin/export-public.php's output, to rehearse a release),
# the tarball holds the tree's files as they are, in name order, owned by 0:0 and dated SOURCE_DATE_EPOCH (default 0),
# without vendor/, storage/, .env or app/tmp's caches. The README's front door is "download install.sh and SHA256SUMS,
# sha256sum -c, read, run" (docs/self-hosted/install.md). Nothing is pushed or published here.
set -eu

out=''
ref=''
repo='ujeebu/scourjet'
image=''
for a in "$@"; do
    case "$a" in
        --ref=*) ref="${a#*=}" ;;
        --repo=*) repo="${a#*=}" ;;
        --image=*) image="${a#*=}" ;;
        --*) echo "unknown option: $a" >&2; exit 2 ;;
        *) [ -z "$out" ] || { echo "one out dir only" >&2; exit 2; }; out="$a" ;;
    esac
done
if [ -z "$out" ]; then
    echo "usage: sh deploy/selfhost/release-assets.sh <out dir> [--ref=v<version>] [--repo=owner/name] [--image=<image>:<version>@sha256:<digest>]" >&2
    exit 2
fi
here="$(cd "$(dirname "$0")" && pwd)"
root="$(cd "$here/../.." && pwd)"

version="$(sed -n "s/^SJ_VERSION='\([^']*\)'$/\1/p" "$here/install.sh")"
printf '%s' "$version" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$' || { echo "install.sh names no version (SJ_VERSION)" >&2; exit 1; }
grep -q "^ARG SCOURJET_VERSION=$version$" "$root/Dockerfile" || { echo "the Dockerfile's SCOURJET_VERSION is not $version (install.sh's SJ_VERSION)" >&2; exit 1; }
printf '%s' "$repo" | grep -Eq '^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$' || { echo "--repo: owner/name" >&2; exit 2; }
ref_given="$ref"
ref="${ref:-v$version}"
if [ -n "$image" ]; then
    printf '%s' "$image" | grep -Eq '^[a-z0-9./_-]+:[0-9A-Za-z._-]+@sha256:[0-9a-f]{64}$' \
        || { echo "--image must name the image by tag and manifest-list digest: <image>:<version>@sha256:<64 hex>" >&2; exit 2; }
    tag="${image%@*}"
    [ "${tag##*:}" = "$version" ] || { echo "--image's tag is ${tag##*:}, not $version" >&2; exit 1; }
fi
tarball="scourjet-$version.tar.gz"
mkdir -p "$out"
out="$(cd "$out" && pwd)"
if [ "$(git -C "$root" rev-parse --show-toplevel 2>/dev/null || true)" = "$root" ]; then
    git -C "$root" rev-parse --verify --quiet "$ref^{commit}" > /dev/null \
        || { echo "$ref is not a commit of $root: tag the release first (git tag -a v$version), or pass --ref" >&2; exit 1; }
    git -C "$root" archive --format=tar --prefix="scourjet-$version/" "$ref" | gzip -n -9 > "$out/$tarball"
else
    [ -z "$ref_given" ] || { echo "--ref needs a git checkout; $root is not one" >&2; exit 2; }
    case "$out/" in "$root"/*) echo "the out dir goes outside the tree ($root)" >&2; exit 2 ;; *) ;; esac
    ref="the tree $root (not a git checkout)"
    list="$out/.files.$$"
    (cd "$root" && find . -mindepth 1 \( -path ./vendor -o -path ./storage -o -path ./.git \) -prune \
        -o \( -path './app/tmp/*' -type f ! -name .gitkeep \) -o -name .env -o -name .phpunit.result.cache -o -print \
        | LC_ALL=C sort) > "$list"
    tar -C "$root" --no-recursion -T "$list" --owner=0 --group=0 --numeric-owner --mode=u+rw,go+r,go-w \
        --mtime="@${SOURCE_DATE_EPOCH:-0}" --transform="s|^\\./|scourjet-$version/|" -cf - | gzip -n -9 > "$out/$tarball"
    rm -f "$list"
fi
tar -tzf "$out/$tarball" | grep -qx "scourjet-$version/Dockerfile" || { echo "$tarball has no Dockerfile: the archive failed" >&2; exit 1; }
# The image build installs every PHP package, Taphra included, from Packagist: a path package (a folder on the machine
# that made the lock) cannot be installed there.
lock="$(tar -xzOf "$out/$tarball" "scourjet-$version/composer.lock" 2>/dev/null)" \
    || { rm -f "$out/$tarball"; echo "$tarball has no composer.lock: the image build installs the PHP packages by it" >&2; exit 1; }
if printf '%s\n' "$lock" | grep -Eq '"type": *"path"'; then
    rm -f "$out/$tarball"
    echo "composer.lock names a path package: the image build installs every package, Taphra included, from Packagist (require it from there and update the lock first)" >&2
    exit 1
fi
sha="$(sha256sum "$out/$tarball" | cut -d' ' -f1)"
url="https://github.com/$repo/releases/download/v$version/$tarball"

sed -e "s|^SJ_SOURCE_URL=''$|SJ_SOURCE_URL='$url'|" -e "s|^SJ_SOURCE_SHA256=''$|SJ_SOURCE_SHA256='$sha'|" \
    -e "s|^SJ_IMAGE=''$|SJ_IMAGE='$image'|" "$here/install.sh" > "$out/install.sh"
grep -q "^SJ_SOURCE_URL='$url'$" "$out/install.sh" || { echo "install.sh was not stamped (its SJ_SOURCE_URL line changed?)" >&2; exit 1; }
grep -q "^SJ_SOURCE_SHA256='$sha'$" "$out/install.sh" || { echo "install.sh was not stamped (its SJ_SOURCE_SHA256 line changed?)" >&2; exit 1; }
grep -q "^SJ_IMAGE='$image'$" "$out/install.sh" || { echo "install.sh was not stamped (its SJ_IMAGE line changed?)" >&2; exit 1; }
cp "$here/compose.yaml" "$out/compose.yaml"
(cd "$out" && sha256sum install.sh compose.yaml "$tarball" > SHA256SUMS)
echo "$out: $tarball (sha256 $sha, from $ref), install.sh ($version, builds from $url${image:+, pulls $image}), compose.yaml, SHA256SUMS"
