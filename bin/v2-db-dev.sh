#!/usr/bin/env bash
# Engine v2's dev database: PostgreSQL 16 in a Docker container on this machine, the way other apps here
# run theirs. Idempotent: every command can run again.
#
#   bin/v2-db-dev.sh start   [--settings=FILE] [--port=N]   make (first time) or start the container, then
#                                                           make sure the role and the settings file exist
#   bin/v2-db-dev.sh stop                                   stop the container (the data stays in its volume)
#   bin/v2-db-dev.sh status  [--settings=FILE]              the container, its volume, the settings file, a login
#   bin/v2-db-dev.sh new-password [--settings=FILE]         a new password for the role, written to FILE
#                                                           (every other copy of the settings stops working)
#
# The container is scourjet-pg (postgres:16-alpine), bound to 127.0.0.1 only (port 5433 unless --port names
# another when it is first made), its data in the docker volume scourjet-pg-data, restarted unless stopped.
# The database role is scourjet (LOGIN CREATEDB: the CLIs create a missing scourjet_ database, the tests
# their throwaway ones), with a random password. The superuser is reached only with docker exec.
#
# The settings file (default: storage/scourjet/settings/v2-db.env of this checkout, git-ignored, mode 600)
# holds SCOURJET_V2_DB_HOST, _PORT, _USER and _PASSWORD, read by App\Lib\Engine\Store\Db. It is written
# when the role is made; a checkout without one copies another's (cp -p, the same password). This script
# never prints the password, and never passes it on a command line (only through stdin).
set -euo pipefail

CONTAINER=scourjet-pg
VOLUME=scourjet-pg-data
IMAGE=postgres:16-alpine
ROLE=scourjet
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SETTINGS="${ROOT}/storage/scourjet/settings/v2-db.env"
PORT=5433

usage() {
  echo "usage: bin/v2-db-dev.sh start|stop|status|new-password [--settings=FILE] [--port=N]" >&2
  exit 2
}

CMD="${1:-}"; [ -n "${CMD}" ] || usage; shift
for a in "$@"; do
  case "${a}" in
    --settings=*) SETTINGS="${a#--settings=}" ;;
    --port=*) PORT="${a#--port=}" ;;
    *) usage ;;
  esac
done
[[ "${PORT}" =~ ^[0-9]+$ ]] || { echo "--port takes a number" >&2; exit 2; }
command -v docker >/dev/null || { echo "docker is not installed: the dev database runs in a container" >&2; exit 1; }

state() { local s; s="$(docker inspect -f '{{.State.Status}}' "${CONTAINER}" 2>/dev/null || true)"; echo "${s:-missing}"; }
bound_port() { docker inspect -f '{{(index (index .HostConfig.PortBindings "5432/tcp") 0).HostPort}}' "${CONTAINER}" 2>/dev/null || echo "${PORT}"; }

# psql as the superuser inside the container, SQL on stdin.
admin_sql() { docker exec -i "${CONTAINER}" psql -X -q -v ON_ERROR_STOP=1 -U postgres -d postgres; }

wait_ready() {
  for _ in $(seq 1 60); do
    # over TCP: the first start's init server listens on its socket only, and is not the real one
    if docker exec "${CONTAINER}" pg_isready -q -h 127.0.0.1 -U postgres 2>/dev/null; then return 0; fi
    sleep 1
  done
  echo "the database in ${CONTAINER} did not become ready in 60 seconds (docker logs ${CONTAINER})" >&2
  exit 1
}

role_exists() {
  [ "$(docker exec "${CONTAINER}" psql -X -tA -U postgres -d postgres -c "SELECT 1 FROM pg_roles WHERE rolname = '${ROLE}'")" = "1" ]
}

password_in() { sed -n 's/^SCOURJET_V2_DB_PASSWORD=//p' "$1" | tail -n 1; }

new_password() { head -c 64 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 32; }

# Writes the settings file (mode 600) for the password read on stdin.
write_settings() {
  local pw
  IFS= read -r pw
  mkdir -p "$(dirname "${SETTINGS}")"
  ( umask 077
    { echo "# Engine v2's dev database (bin/v2-db-dev.sh): the ${CONTAINER} container. Git-ignored: never commit or print it."
      echo "SCOURJET_V2_DB_HOST=127.0.0.1"
      echo "SCOURJET_V2_DB_PORT=$(bound_port)"
      echo "SCOURJET_V2_DB_USER=${ROLE}"
      printf 'SCOURJET_V2_DB_PASSWORD=%s\n' "${pw}"
    } > "${SETTINGS}.tmp" )
  chmod 600 "${SETTINGS}.tmp"
  mv "${SETTINGS}.tmp" "${SETTINGS}"
}

# Sets the role's password (creating the role when missing) to the one read on stdin.
set_role_password() {
  local pw
  IFS= read -r pw
  [[ "${pw}" =~ ^[A-Za-z0-9]{16,}$ ]] || { echo "the password is not 16 or more letters and digits" >&2; exit 1; }
  printf "DO \$\$ BEGIN IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = '%s') THEN CREATE ROLE %s LOGIN CREATEDB; END IF; END \$\$;\nALTER ROLE %s LOGIN CREATEDB PASSWORD '%s';\n" \
    "${ROLE}" "${ROLE}" "${ROLE}" "${pw}" | admin_sql
}

# 0 when the settings file's password logs in as the role over TCP (the password goes in on stdin).
login_ok() {
  password_in "${SETTINGS}" | docker exec -i "${CONTAINER}" sh -c \
    'IFS= read -r p; PGPASSWORD="$p" psql -X -tA -h 127.0.0.1 -U '"${ROLE}"' -d postgres -c "SELECT 1"' 2>/dev/null | grep -qx 1
}

start() {
  case "$(state)" in
    missing)
      if (exec 3<>"/dev/tcp/127.0.0.1/${PORT}") 2>/dev/null; then
        echo "port ${PORT} on 127.0.0.1 is taken: pick another with --port=N" >&2; exit 1
      fi
      # The superuser's password is random and kept nowhere: it is reached only through docker exec.
      POSTGRES_PASSWORD="$(new_password)" docker run -d --name "${CONTAINER}" \
        --restart unless-stopped \
        -p "127.0.0.1:${PORT}:5432" \
        -v "${VOLUME}:/var/lib/postgresql/data" \
        -e POSTGRES_PASSWORD \
        -e POSTGRES_INITDB_ARGS="--encoding=UTF8 --locale=C" \
        --log-opt max-size=5m --log-opt max-file=2 \
        "${IMAGE}" \
        -c shared_buffers=32MB -c max_wal_size=64MB -c min_wal_size=32MB \
        -c wal_level=minimal -c max_wal_senders=0 -c synchronous_commit=off >/dev/null
      echo "made ${CONTAINER} (${IMAGE}) on 127.0.0.1:${PORT}, data in the volume ${VOLUME}" ;;
    running) ;;
    *) docker start "${CONTAINER}" >/dev/null; echo "started ${CONTAINER}" ;;
  esac
  wait_ready
  if role_exists; then
    if [ -f "${SETTINGS}" ]; then
      if login_ok; then echo "role ${ROLE}: the settings file logs in (${SETTINGS})"; else
        echo "the settings file ${SETTINGS} does not log in as ${ROLE}: copy a working one (cp -p), or run new-password" >&2; exit 1
      fi
    else
      echo "role ${ROLE} exists but ${SETTINGS} is missing: copy another checkout's (cp -p .../storage/scourjet/settings/v2-db.env), or run new-password (other copies then stop working)" >&2
      exit 1
    fi
  else
    pw="$(new_password)"
    printf '%s\n' "${pw}" | set_role_password
    printf '%s\n' "${pw}" | write_settings
    unset pw
    echo "made role ${ROLE}; its settings are in ${SETTINGS} (mode 600)"
  fi
  echo "ready: 127.0.0.1:$(bound_port)"
}

case "${CMD}" in
  start) start ;;
  stop)
    if [ "$(state)" = running ]; then docker stop "${CONTAINER}" >/dev/null; echo "stopped ${CONTAINER}"; else echo "${CONTAINER} is $(state)"; fi ;;
  status)
    s="$(state)"
    echo "container ${CONTAINER}: ${s}$([ "${s}" = missing ] || echo " (127.0.0.1:$(bound_port))")"
    size="$(docker system df -v --format '{{range .Volumes}}{{if eq .Name "'"${VOLUME}"'"}}{{.Size}}{{end}}{{end}}' 2>/dev/null || true)"
    echo "volume ${VOLUME}: ${size:-not found}"
    if [ -f "${SETTINGS}" ]; then
      echo "settings: ${SETTINGS} (mode $(stat -c %a "${SETTINGS}"))"
      if [ "${s}" = running ]; then
        if login_ok; then echo "login as ${ROLE}: ok"; else echo "login as ${ROLE}: refused"; exit 1; fi
      fi
    else
      echo "settings: none at ${SETTINGS}"
    fi
    [ "${s}" = running ] || exit 1 ;;
  new-password)
    [ "$(state)" = running ] || { echo "${CONTAINER} is not running: bin/v2-db-dev.sh start" >&2; exit 1; }
    pw="$(new_password)"
    printf '%s\n' "${pw}" | set_role_password
    printf '%s\n' "${pw}" | write_settings
    unset pw
    echo "new password for ${ROLE}, written to ${SETTINGS} (other copies of the settings stop working)" ;;
  *) usage ;;
esac
