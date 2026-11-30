#!/usr/bin/env bash
# Real-server smoke: boots the app under PHP's built-in server (the actual deploy/test-link
# path) and asserts the key routes serve. PHPUnit/HttpTestCase run under the CLI SAPI and do
# NOT exercise this path — several real bugs (autoload order, the .htaccess/__Uu__ rewrite,
# error-handler-on-deprecations, a framework CacheRules TypeError) only surface here. Run this
# after any change to app/Static/* or the request/bootstrap path.
#
# Usage: bin/smoke-server.sh [port]
set -u
PORT="${1:-8231}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
LOG="$(mktemp)"

php -S "127.0.0.1:${PORT}" -t "${ROOT}/app/Static" "${ROOT}/app/Static/router.php" >"${LOG}" 2>&1 &
PID=$!
trap 'kill "${PID}" 2>/dev/null; rm -f "${LOG}"' EXIT
sleep 1.5

fail=0
check() { # path expected_code label
  local code; code="$(curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:${PORT}$1")"
  if [ "${code}" = "$2" ]; then printf '  OK   %-18s %s\n' "$1" "${code}"
  else printf '  FAIL %-18s got %s, want %s\n' "$1" "${code}" "$2"; fail=1; fi
}

echo "Smoke (php -S on :${PORT}):"
check /health           200   # JSON API
check /v2/status        404   # the API answers only in the hosted edition
check /searches         200   # HTML shell
check /projects         302   # legacy -> /searches
check /                 200   # home composer
check /css/scourjet.css 404   # legacy stylesheet is gone
check /css/sj.css       200   # design system
check /js/sj.js         200
check /js/palette.js    200
check /js/workbook.js   200
check /js/details.js    200
check /searches/palette.json 200
check /notifications 200   # bell feed (JSON)
check /img/email-logo.png 200
check /img/brand/scourjet-logo.svg 200
check /favicon.svg       200
check /fonts/manrope-latin.woff2 200
check /signin           404   # account screens exist only in the hosted edition
check /auth/callback    404   # Ujeebu's sign-in return: hosted only
check /billing/done     404   # Ujeebu's checkout return: hosted only
check /about           404   # the hosted landing page: hosted only (/ stays the home composer)
check /policy          200   # the usage policy: both editions
check /policy/review   404   # asking for a review of a refusal: hosted only

if [ "${fail}" -ne 0 ]; then echo "SMOKE FAILED — server log:"; tail -20 "${LOG}"; exit 1; fi
echo "Smoke passed."
