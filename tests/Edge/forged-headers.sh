#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
#
# 🛑 A header the application trusts cannot be sent by a client (SPEC 8.9.5,
# RM-288).
#
#   tests/Edge/forged-headers.sh <base url> <documentation host>
#
# InboundHeaderStripTest reads the two edges' configuration. This sends the
# headers through a running edge and reads the names PHP was given. Each is
# sent in two spellings, because PHP cannot tell `X-DocUp-Project` from
# `X_DocUp_Project` and an edge that removes the first may pass the second.
#
# `docker compose` must be the edge job's, with compose.headers.yaml over it.
set -euo pipefail

BASE="$1"
HOST="$2"
cd "$(dirname "$0")/../.."

# The names are Caddy's own list, so one added there is sent here. The
# `X-Accel-*` family is the five names nginx acts on.
NAMES="$(sed -n 's/^[[:space:]]*request_header -\(X-[A-Za-z-]*[A-Za-z]\)$/\1/p' deploy/Caddyfile | sort -u)
X-Accel-Redirect X-Accel-Buffering X-Accel-Charset X-Accel-Expires X-Accel-Limit-Rate"

ARGS=()
WANTED=0
for name in $NAMES; do
    ARGS+=(-H "${name}: forged" -H "${name//-/_}: forged")
    WANTED=$((WANTED + 1))
done

if [ "$WANTED" -lt 15 ]; then
    echo "only ${WANTED} names were read from deploy/Caddyfile, so this would prove little" >&2
    exit 1
fi

docker compose exec -T app rm -f /tmp/docup-headers

# The application was started a moment ago, so it is asked until it answers.
SEEN=''
for _ in $(seq 1 15); do
    curl -sS -H "Host: ${HOST}" -H 'X-DocUp-Signature: control' "${ARGS[@]}" "${BASE}/?record-headers=1" > /dev/null || true
    SEEN="$(docker compose exec -T app sh -c 'cat /tmp/docup-headers 2> /dev/null || true' | tr -d '\r')"
    [ -z "$SEEN" ] || break
    sleep 2
done

# 🛑 The control. Without it a recorder that wrote nothing would pass.
if ! grep -qx 'HTTP_X_DOCUP_SIGNATURE' <<< "$SEEN"; then
    echo 'X-DocUp-Signature is allowed through and did not arrive, so nothing was measured' >&2
    exit 1
fi

FAILED=0
for name in $NAMES; do
    key="HTTP_$(tr 'a-z-' 'A-Z_' <<< "$name")"
    if grep -qx "$key" <<< "$SEEN"; then
        echo "🛑 ${name} from a client reached the application" >&2
        FAILED=1
    fi
done

[ "$FAILED" -eq 0 ] || exit 1
echo "${WANTED} forged headers sent in two spellings; none reached the application"
