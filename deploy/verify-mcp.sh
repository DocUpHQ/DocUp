#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
#
# The official MCP client against a running DocUp (SPEC 8.24.3, 8.24.19).
#
# Brings up compose.mcp.yaml's stack, seeds it, and runs
# tests/Conformance/mcp-client.mjs in a container that can reach nothing but
# DocUp's TLS front. That script says what is checked; this one only gets it
# there. The gate's `mcp` job runs it.
#
#   bash deploy/verify-mcp.sh          # leaves the stack up
#
# Needs: the image built, `composer install`, `npm ci` and `npm run build`, and
# an .env with the database passwords.

set -euo pipefail
cd "$(dirname "$0")/.."

COMPOSE="${DOCUP_COMPOSE:-docker compose -f compose.yaml -f compose.source.yaml -f compose.mcp.yaml}"
export MSYS_NO_PATHCONV=1

log() { printf 'verify-mcp: %s\n' "$1"; }

# Retried because the database takes its time on a cold runner.
retry() {
  for _ in $(seq 1 30); do
    if "$@" >/dev/null 2>&1; then return 0; fi
    sleep 2
  done
  "$@"
}

bash deploy/mcp-test-setup.sh
$COMPOSE up -d db cache app mcp-edge

log 'creating the test database'
retry $COMPOSE exec -T -e "MYSQL_PWD=${DB_ROOT_PASSWORD:-docup-root}" db mysql -u root -e \
  "CREATE DATABASE IF NOT EXISTS docup_test DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
   GRANT ALL PRIVILEGES ON docup_test.* TO 'docup'@'%';"
retry $COMPOSE exec -T app php artisan migrate --force --no-interaction

# 🛑 The application verifies the AI application's certificate like any other,
# so its container trusts the rig's CA rather than being told not to check.
$COMPOSE cp deploy/mcp-tls/ca.crt app:/usr/local/share/ca-certificates/docup-mcp-conformance.crt
$COMPOSE exec -T -u root app update-ca-certificates >/dev/null 2>&1

log 'seeding'
FIXTURE="$($COMPOSE exec -T app php deploy/seed-mcp-fixture.php)"

log 'the official client'
printf '%s' "$FIXTURE" | $COMPOSE run --rm -T mcp-client node tests/Conformance/mcp-client.mjs
