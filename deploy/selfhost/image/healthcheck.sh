#!/bin/sh
# Docker's health check: nginx answers and PHP serves /health (200 once the storage, the startup check and both are fine).
# The Host is a loopback name on the port the browser uses, so the sign-in gate's Host rule lets it in.
exec curl -fsS -o /dev/null -m 4 -H "Host: localhost:${SCOURJET_PORT:-8080}" http://127.0.0.1:8080/health
