#!/bin/sh
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
#
# 🛑 SPEC 8.12.22's containment proof, as the thing that actually fetches.
#
#   "The system MUST ship automated proof of its own containment: a boot-time
#    **and** CI check that fetches a known-private asset through the real edge
#    with no credentials and **fails on any 200**."
#
# This is that check, and both halves of the sentence run it. compose.yaml's
# one-shot `containment` service runs it on every start of the stack, through
# the app container's own edge; CI runs it against both edge drivers
# (.github/workflows/gate.yml) (C-06).
#
# It is a shell script rather than PHP for a reason worth stating: SPEC 8.3.9
# routes every outbound request from the application through the one
# HardenedEgressClient, which denies private and loopback addresses by design —
# every address the edge has. Letting PHP curl the edge would mean adding a
# second entry to an allowlist whose own architecture test says that an
# allowlist growing by one legitimate case per phase stops being a gate.
#
# So the application plans and records (`docup:containment`) and this fetches.
#
# 🛑 TWO halves, because a refusal alone cannot tell containment from an outage.
#
#   positive: the asset, with NO credentials  -> must not be 200
#   negative: the same asset, WITH a session  -> must be 200
#
# Without the negative control a probe cannot tell containment from an outage.
# An installation whose documentation host is misconfigured refuses
# *everything*, and the positive half passes on it forever — so the refusal
# proves nothing until something proves the asset was reachable at all.
#
# The negative half needs a reader session, which only exists once SPEC 8.12.10's
# handoff has run, so it is OPTIONAL here: pass a session handle in
# DOCUP_CONTAINMENT_SESSION and it is exercised. A production boot has none, and
# the positive half alone is still SPEC 8.12.22's own sentence.
#
# 🛑 The handle MUST be a session for the asset the plan chose — the application
# picks what to probe (the oldest non-public published project), not the caller,
# so a handle for some other project is refused and reported as a failed
# control. That is correct rather than inconvenient: a session that does not
# open the probed asset is indistinguishable from one that cannot.
#
# CI therefore runs the two halves in two places: deploy/verify-edge.sh carries
# both against its own seeded fixture, where plan and session are the same
# project by construction, and this script runs the positive half against
# whatever the installation actually holds.
#
# Usage:
#   deploy/containment-self-test.sh                  # uses https://<host>
#   DOCUP_CONTAINMENT_SCHEME=http  ...               # a laptop without TLS
#   DOCUP_CONTAINMENT_SCHEME=auto  ...               # http for a .localhost
#                                                    # host, https for others
#   DOCUP_CONTAINMENT_BASE=http://127.0.0.1:8080 ... # a fixed edge address,
#                                                    # Host header from the plan
#   DOCUP_CONTAINMENT_EDGE=app ...                   # connect to this host (or
#                                                    # host:port), keeping the
#                                                    # planned host as the TLS
#                                                    # name and the Host header
#   DOCUP_CONTAINMENT_WAIT=180 ...                   # wait up to this many
#                                                    # seconds for the edge
#   ARTISAN="docker compose exec -T app php artisan" ...

set -eu

ARTISAN="${ARTISAN:-php artisan}"
SCHEME="${DOCUP_CONTAINMENT_SCHEME:-https}"
CURL_OPTS="${DOCUP_CONTAINMENT_CURL_OPTS:--sS -o /dev/null -k --max-time 10}"
WAIT="${DOCUP_CONTAINMENT_WAIT:-0}"
EDGE="${DOCUP_CONTAINMENT_EDGE:-}"

fail() { printf 'containment: FAIL %s\n' "$1" >&2; }
pass() { printf 'containment: ok   %s\n' "$1"; }

# Refused before anything runs, because each would otherwise be word-split
# into curl's arguments or into arithmetic.
case "$WAIT" in
    '' | *[!0-9]*)
        fail "DOCUP_CONTAINMENT_WAIT must be a whole number of seconds, not '${WAIT}'"
        exit 1
        ;;
esac

case "$EDGE" in
    *[!A-Za-z0-9.:_-]*)
        fail "DOCUP_CONTAINMENT_EDGE must be a host or host:port, not '${EDGE}'"
        exit 1
        ;;
esac

if [ -n "$EDGE" ] && [ -n "${DOCUP_CONTAINMENT_BASE:-}" ]; then
    fail 'set DOCUP_CONTAINMENT_BASE or DOCUP_CONTAINMENT_EDGE, not both'
    exit 1
fi

# ---------------------------------------------------------------- the plan
PLAN="$($ARTISAN docup:containment --plan 2>/dev/null | tr -d '\r')"

field() { printf '%s\n' "$PLAN" | sed -n "s/^$1=//p"; }

STATE="$(field state)"

if [ "$STATE" = "unprobeable" ]; then
    # RM-492: private documentation exists and none of it is served anywhere a
    # probe could reach, so nothing leaks and nothing can be proved. doctor warns.
    pass 'private documentation exists but none is served where it could be probed; see docup:doctor'
    exit 0
fi

if [ "$STATE" = "not_applicable" ]; then
    # 🛑 Not a pass and not a failure. An installation serving only public
    # documentation has no known-private asset, and saying so is honest where
    # claiming a pass would be a green light nobody earned.
    pass 'nothing private is published; SPEC 8.12.22 has nothing to probe'
    exit 0
fi

HOST="$(field host)"
PATH_UNDER_TEST="$(field path)"

if [ -z "$HOST" ] || [ -z "$PATH_UNDER_TEST" ]; then
    fail 'the application printed no usable plan'
    printf '%s\n' "$PLAN" >&2
    exit 1
fi

# 🛑 `auto` is what the start-up service uses: plain HTTP for a `.localhost`
# host and HTTPS for every other. The Caddyfile answers plain HTTP for any other
# host with a 308 to HTTPS, and a probe that follows nothing would record that
# 308 as a refusal: a pass earned by the redirect, not by the application.
# RFC 6761 keeps `.localhost` off the public internet, which is why the
# Caddyfile can exempt it and why this can rely on it.
if [ "$SCHEME" = "auto" ]; then
    case "$HOST" in
        localhost | *.localhost) SCHEME=http ;;
        *) SCHEME=https ;;
    esac
fi

# 🛑 The Host header is always the planned host, even when the request goes to
# a fixed address. SPEC 8.9.4 resolves a project from the host and the path and
# from nothing else, so probing an IP without the Host header would exercise
# SPEC 8.9.3's unknown-host 404 and pass for entirely the wrong reason.
#
# DOCUP_CONTAINMENT_EDGE does the same for HTTPS, which a Host header cannot:
# the connection goes to the edge's address while the URL keeps the planned
# host, so the TLS server name the edge picks a certificate by is the planned
# host's too. `host` keeps the URL's port; `host:port` names one.
CONNECT_TO=""

if [ -n "${DOCUP_CONTAINMENT_BASE:-}" ]; then
    URL="${DOCUP_CONTAINMENT_BASE}${PATH_UNDER_TEST}"
    HOST_HEADER="-H Host:${HOST}"
else
    URL="${SCHEME}://${HOST}${PATH_UNDER_TEST}"
    HOST_HEADER=""

    case "$EDGE" in
        '') ;;
        *:*) CONNECT_TO="--connect-to ::${EDGE}" ;;
        *) CONNECT_TO="--connect-to ::${EDGE}:" ;;
    esac
fi

printf 'containment: probing %s (host %s)\n' "$URL" "$HOST"

# One fetch, printed as the three-digit status it got.
#
# 🛑 `|| true`, and never `|| printf '000'`. curl writes `000` through `-w`
# itself when no response arrives, and exits non-zero; the old fallback then
# appended a second one, so an unreachable edge came out as `000000`, missed
# the unreachable branch below and reached `--record` as a status the
# application read as 0 (C-06). Anything that is not three digits is
# treated as no response.
fetch() {
    # shellcheck disable=SC2086
    CODE="$(curl $CURL_OPTS $CONNECT_TO $HOST_HEADER -w '%{http_code}' "$@" || true)"

    case "$CODE" in
        [0-9][0-9][0-9]) printf '%s' "$CODE" ;;
        *) printf '000' ;;
    esac
}

# ------------------------------------------- the positive half: no credentials
# 🛑 Bounded. At start-up the probe can run before the edge answers, so it
# retries while nothing has reached the application — no response at all, or a
# gateway status from an edge with nothing behind it yet, or a 500 from an
# application still starting (RM-801) — for at most
# DOCUP_CONTAINMENT_WAIT seconds, then takes what it has. 503 is not retried:
# §8.12.19's degraded binding refuses with a 503 on purpose. The default is 0,
# one attempt, which is what CI and an operator at a terminal want.
DEADLINE=$(($(date +%s) + WAIT))

while :; do
    STATUS="$(fetch "$URL")"

    case "$STATUS" in
        000 | 500 | 502 | 504) ;;
        *) break ;;
    esac

    if [ "$(date +%s)" -ge "$DEADLINE" ]; then
        break
    fi

    printf 'containment: the edge answered %s; retrying for up to %ss\n' "$STATUS" "$WAIT"
    sleep 5
done

if [ "$STATUS" = "000" ]; then
    # Unreachable is a failure, not a skip. SPEC 8.12.22 is proof of
    # containment; an unreachable edge proves nothing and must not look green.
    fail "the edge was unreachable at ${URL}"
    $ARTISAN docup:containment --record --status=0 --host="$HOST" >/dev/null 2>&1 || true
    exit 1
fi

# 🛑 RM-722: a redirect to HTTPS at the same address proves nothing either.
# It is what the edge answers a plain-HTTP request it was not told arrived
# as HTTPS, before it decides anything about the asset; recorded as a
# refusal, it looked like containment. Behind a proxy that ends TLS, the
# probe has to come the readers' way: through the proxy.
case "$STATUS" in
    301 | 302 | 303 | 307 | 308)
        # shellcheck disable=SC2086
        LOCATION="$(curl $CURL_OPTS $CONNECT_TO $HOST_HEADER -w '%{redirect_url}' "$URL" 2>/dev/null || true)"
        case "$LOCATION" in
            "https://${HOST}"/* | "https://${HOST}")
                fail "the edge redirected the probe to ${LOCATION}, which proves nothing; behind a proxy that ends TLS, set DOCUP_CONTAINMENT_EDGE to nothing so the probe goes through it, as readers do"
                $ARTISAN docup:containment --record --status=0 --host="$HOST" >/dev/null 2>&1 || true
                exit 1
                ;;
        esac
        ;;
esac

# ------------------------------- 🛑 the derived surfaces: no credentials either
# S1-11, S1-12. The cross-reference map, the inventory and the provenance
# document of a private version each reach its content, so a probe of the page
# alone would pass with all three answering 200. The plan
# names one path of each, already checked against the router's patterns, and
# each must be refused exactly as the page is. The verdict is still the
# application's: the statuses go to `--record` below.
DERIVED_ARGS=""

for PROBE in $(field probe); do
    if [ -n "${DOCUP_CONTAINMENT_BASE:-}" ]; then
        PROBE_URL="${DOCUP_CONTAINMENT_BASE}${PROBE}"
    else
        PROBE_URL="${SCHEME}://${HOST}${PROBE}"
    fi

    PROBE_STATUS="$(fetch "$PROBE_URL")"

    printf 'containment: derived %s answered %s\n' "$PROBE" "$PROBE_STATUS"
    DERIVED_ARGS="${DERIVED_ARGS} --derived=${PROBE}=${PROBE_STATUS}"
done

# ------------------------------------------ the negative half: with a session
NEGATIVE_ARG=""

if [ -n "${DOCUP_CONTAINMENT_SESSION:-}" ]; then
    CREDENTIALLED="$(fetch -H "Cookie: __Host-docup_rsess=${DOCUP_CONTAINMENT_SESSION}" "$URL")"

    printf 'containment: credentialed read answered %s\n' "$CREDENTIALLED"
    NEGATIVE_ARG="--negative=${CREDENTIALLED}"
else
    printf 'containment: no DOCUP_CONTAINMENT_SESSION; the negative control is skipped\n'
fi

# 🛑 The verdict is the APPLICATION's, not this script's. `docup:containment
# --record` holds SPEC 8.12.22's rule ("fails on any 200") and exits non-zero
# on a failure, so there is one place that decides and this script's exit
# status is that decision.
# shellcheck disable=SC2086
if $ARTISAN docup:containment --record --status="$STATUS" --host="$HOST" $NEGATIVE_ARG $DERIVED_ARGS; then
    pass "SPEC 8.12.22: anonymous request for a known-private asset answered ${STATUS}"
    exit 0
fi

fail "SPEC 8.12.22: containment is not proven (anonymous status ${STATUS})"
exit 1
