#!/bin/sh
# ScourJet self-hosted image: the entrypoint (under tini, PID 1, which reaps orphaned workers).
#   (no command) or serve   start ScourJet: bin/scourjet-serve.php checks the storage, writes the web workers'
#                           environment, reconciles the runs a stop left, then supervises PHP-FPM, nginx and the scheduler
#   scourjet <command>      the self-hosted CLI, starting nothing (env:init touches no storage either)
#   anything else           run as given (a shell for troubleshooting, tar for a backup)
set -eu

# The folders the tmpfs mounts hide: nginx's temporary files, Taphra's caches and logs. (Without the mounts, as in a
# plain `docker run`, they are already there or cannot be made; either way nothing to do.)
mkdir -p /tmp/nginx /app/app/tmp/Filecache /app/app/tmp/Log 2>/dev/null || true

if [ "$#" -eq 0 ] || [ "$1" = serve ]; then
    exec php /app/bin/scourjet-serve.php
fi
exec "$@"
