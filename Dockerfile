# ScourJet 1.0 beta, self-hosted: one image, one `app` container. nginx, PHP-FPM's two pools (pages, live streams) and
# the scheduler run under one supervisor in one process namespace (Stop finds a pass's worker through /proc).
#
#   docker build -t scourjet:local .            (from the public export tree: the repository root)
#
# Inputs are pinned: both base images by their multi-platform index digest (the tag beside it is for people), the PHP
# packages by composer.lock, Taphra by the copy under lib/taphra. Debian's packages (nginx, tini, the libraries of the
# extensions) come from the base image's Debian release at build time. Builds with the classic builder and with
# BuildKit; both bases publish linux/amd64 and linux/arm64.
#
# At run time (compose.yaml): uid 10001, read-only root, tmpfs for /tmp, /run/scourjet and app/tmp, the data volume at
# /data, no capabilities, no Docker socket. docs/self-hosted/install.md says the rest.

ARG PHP_IMAGE=php:8.4.28-fpm-trixie@sha256:89598ce2b089ebe8dd3772f7188a2d47300145fbcea6578de2db96c8e8f026bb
ARG COMPOSER_IMAGE=composer:2.11.3@sha256:4e5f671c4a5784b422c20fcb993a38da96529438889dbce40be27c452d18dd6d

FROM ${COMPOSER_IMAGE} AS composer

# ── The runtime base: PHP 8.4 FPM with intl, zip, pcntl and gd (mbstring, curl, sodium and posix are built in), nginx, tini ──
FROM ${PHP_IMAGE} AS base
RUN set -eux; \
    savedAptMark="$(apt-mark showmanual)"; \
    apt-get update; \
    apt-get install -y --no-install-recommends libicu-dev libzip-dev libpng-dev; \
    docker-php-ext-install -j"$(nproc)" intl zip pcntl gd; \
    # Keep the libraries the extensions link against, drop their -dev packages (the docker-library recipe).
    apt-mark auto '.*' > /dev/null; \
    apt-mark manual $savedAptMark > /dev/null; \
    ldd "$(php -r 'echo ini_get("extension_dir");')"/*.so \
      | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
      | sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual > /dev/null; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
    apt-get install -y --no-install-recommends nginx tini; \
    rm -rf /var/lib/apt/lists/* /usr/src/php.tar.xz /tmp/*; \
    # The build test: every extension ScourJet needs is loaded, and password_hash has Argon2id.
    php -r 'foreach (["intl", "zip", "pcntl", "gd", "mbstring", "curl", "sodium", "posix", "Zend OPcache"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "missing extension $e\n"); exit(1); } } if (!defined("PASSWORD_ARGON2ID")) { fwrite(STDERR, "no PASSWORD_ARGON2ID\n"); exit(1); }'; \
    nginx -v; tini --version

# ── The application: code and vendor/ (no dev packages), Taphra installed from lib/taphra ──
FROM base AS build
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_HOME=/tmp/composer COMPOSER_CACHE_DIR=/tmp/composer/cache
# unzip keeps the packages' file modes (this stage is not shipped).
RUN apt-get update && apt-get install -y --no-install-recommends unzip && rm -rf /var/lib/apt/lists/*
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
WORKDIR /app
COPY composer.json composer.lock ./
COPY lib/ lib/
RUN composer install --no-dev --no-interaction --no-progress --prefer-dist --no-scripts --no-autoloader
COPY app/ app/
COPY bin/ bin/
RUN set -eux; \
    composer dump-autoload --no-dev --optimize --no-interaction; \
    # vendor/ holds copies of the path packages (symlink false): lib/ is not needed at run time.
    rm -rf lib /tmp/composer; \
    # app/tmp (Taphra's caches and logs) is a tmpfs at run time; the folders are there without it too.
    mkdir -p app/tmp/Log app/tmp/Filecache; \
    test -f vendor/taphra/taphra/taphra/bootstrap.php

# ── The image ──
FROM base
ARG SCOURJET_VERSION=1.0.0-beta.1
LABEL org.opencontainers.image.title="ScourJet" \
      org.opencontainers.image.description="Describe the data you need, get a table of rows with their sources (self-hosted)" \
      org.opencontainers.image.version="${SCOURJET_VERSION}" \
      org.opencontainers.image.licenses="AGPL-3.0-only"

RUN set -eux; \
    groupadd --system --gid 10001 scourjet; \
    useradd --system --uid 10001 --gid 10001 --home-dir /nonexistent --no-create-home --shell /usr/sbin/nologin scourjet; \
    # The base image's FPM pools and nginx's default site are not used: this image's configuration replaces them.
    rm -f /usr/local/etc/php-fpm.d/* /etc/nginx/sites-enabled/* /etc/nginx/conf.d/*

COPY --from=build /app /app
# The licences and notices ship with the code (whichever of these files the tree has).
COPY LICENSE* NOTICE* THIRD-PARTY* /app/
# The installer takes compose.yaml from the image it installs, so the two always match.
COPY deploy/selfhost/compose.yaml /app/deploy/selfhost/compose.yaml
COPY deploy/selfhost/image/php-fpm.conf /usr/local/etc/php-fpm.conf
COPY deploy/selfhost/image/php.ini /usr/local/etc/php/conf.d/zz-scourjet.ini
COPY deploy/selfhost/image/nginx.conf /etc/nginx/nginx.conf
COPY deploy/selfhost/image/scourjet-fastcgi.conf /etc/nginx/scourjet-fastcgi.conf
COPY deploy/selfhost/image/entrypoint.sh /usr/local/bin/scourjet-entrypoint
COPY deploy/selfhost/image/scourjet /usr/local/bin/scourjet
COPY deploy/selfhost/image/healthcheck.sh /usr/local/bin/scourjet-health

RUN set -eux; \
    chmod 755 /usr/local/bin/scourjet-entrypoint /usr/local/bin/scourjet /usr/local/bin/scourjet-health; \
    # The code belongs to root and is read-only for the app; only these belong to it (tmpfs or the volume at run time).
    mkdir -p /data /run/scourjet /app/storage; \
    chown 10001:10001 /data /run/scourjet; \
    chown -R 10001:10001 /app/app/tmp; \
    chmod 700 /data /run/scourjet; \
    # A path that falls back to <root>/storage/scourjet lands in the volume too.
    ln -s /data/storage /app/storage/scourjet

ENV SCOURJET_VERSION=${SCOURJET_VERSION} \
    SCOURJET_MODE=production \
    SCOURJET_STORAGE=/data/storage \
    SCOURJET_MAX_PASSES_PER_SERVER=1 \
    SCOURJET_WORKER_MEMORY_LIMIT=512M \
    HOME=/tmp \
    TMPDIR=/tmp

USER 10001:10001
WORKDIR /app
# Both servers accept their configuration as this user.
RUN mkdir -p /tmp/nginx && php-fpm --test --fpm-config /usr/local/etc/php-fpm.conf && nginx -t -e stderr -c /etc/nginx/nginx.conf && rm -rf /tmp/nginx
EXPOSE 8080
STOPSIGNAL SIGTERM
HEALTHCHECK --interval=30s --timeout=5s --start-period=120s --retries=3 CMD ["/usr/local/bin/scourjet-health"]
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/scourjet-entrypoint"]
CMD ["serve"]
