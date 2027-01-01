#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0
#
# 🛑 SPEC 18.18's permanent integration test, against a RUNNING edge.
#
# SPEC 8.9.8: "A permanent integration test MUST assert, on every driver in the
# CI matrix, that each header is present and not duplicated — allowing multiple
# `Vary` headers with DISTINCT values."
#
# tests/Feature/Serving/HandoffHeaderParityTest.php asserts that the application
# sets the headers and that deploy/nginx.conf names them. It cannot assert that a
# running nginx EMITS them, and that is the half that matters: SPEC 18.18's
# failure mode is "silent security degradation, not a visible error", and a
# configuration that fails to apply looks exactly like one that works.
#
# One script for both drivers, because the assertions are the driver-independent
# part. What differs is which stack is up, and that is the caller's business.
#
# 🛑 It runs OUTSIDE the containers, against a published port, because the two
# drivers differ in where a shell can live: the caddy-intercept image serves
# HTTP itself, while the nginx-accel application image is php-fpm and speaks no
# HTTP at all. Running curl inside the application container would therefore work
# for one driver and not the other, and the point of this script is that both get
# the same assertions.
#
# So seeding is delegated: SEED_CMD names however the caller reaches PHP.
#
# Usage:
#   deploy/verify-edge.sh <base-url> <docs-apex> <driver>
#
# Environment:
#   SEED_CMD  how to run deploy/seed-edge-fixture.php
#             (default: php deploy/seed-edge-fixture.php)
#
# Against the default caddy-intercept stack:
#   SEED_CMD='docker compose exec -T app php deploy/seed-edge-fixture.php' \
#     deploy/verify-edge.sh http://localhost:8080 docup-docs.localhost caddy-intercept
#
# Against the nginx-accel stack:
#   SEED_CMD='docker compose -f compose.nginx.yaml exec -T app php deploy/seed-edge-fixture.php' \
#     deploy/verify-edge.sh http://localhost:8081 docup-docs.localhost nginx-accel

set -euo pipefail

BASE="${1:?usage: verify-edge.sh <base-url> <docs-apex> <driver>}"
APEX="${2:?usage: verify-edge.sh <base-url> <docs-apex> <driver>}"
DRIVER="${3:?usage: verify-edge.sh <base-url> <docs-apex> <driver>}"

FAILURES=0

fail() {
    printf '  FAIL  %s\n' "$1" >&2
    FAILURES=$((FAILURES + 1))
}

pass() {
    printf '  ok    %s\n' "$1"
}

# Header values for one name, one per line, from a saved header dump. Folded to
# lowercase names because HTTP field names are case-insensitive and the two
# edges do not agree on their casing.
header_values() {
    local name="$1" file="$2"
    tr -d '\r' < "$file" \
        | awk -v n="$(printf '%s' "$name" | tr '[:upper:]' '[:lower:]')" \
            'BEGIN{IGNORECASE=1} index(tolower($0), n ":")==1 { sub(/^[^:]*:[ \t]*/, ""); print }'
}

header_count() {
    header_values "$1" "$2" | grep -c . || true
}

printf '\nSPEC 18.18 edge verification — driver=%s base=%s\n\n' "$DRIVER" "$BASE"

# --------------------------------------------------------------- the fixtures
SEED="$(${SEED_CMD:-php deploy/seed-edge-fixture.php})"

field() {
    printf '%s\n' "$SEED" | tr -d '\r' | sed -n "s/^$1=//p"
}

HOST="$(field host)"
PRIVATE_HOST="$(field private_host)"
PRIVATE_SESSION="$(field private_session)"
PUBLIC_PATH="$(field public_path)"
TOKEN="$(field token)"
ARCHIVE="$(field archive)"
UPLOAD_PUBLIC="$(field upload_public)"
UPLOAD_PRIVATE="$(field upload_private)"
APP_HOST="$(field app_host)"

if [[ -z "$HOST" ]] || [[ -z "$PRIVATE_HOST" ]] || [[ -z "$TOKEN" ]] || [[ -z "$APP_HOST" ]]; then
    printf 'the fixture script printed no usable output; cannot continue\n' >&2
    printf '%s\n' "$SEED" >&2
    exit 1
fi

printf 'driver=%s host=%s private=%s\n\n' "$DRIVER" "$HOST" "$PRIVATE_HOST"

req() {
    local host="$1" path="$2" out="$3"
    shift 3
    curl -sS -D "$out" -o /dev/null -H "Host: ${host}" "$@" "${BASE}${path}"
}

# ------------------------------------------------------------- publish, over HTTP
#
# 🛑 Through the real API, not by calling the Publisher. Laravel's
# `UploadedFile(..., test: true)` bypasses PHP's upload machinery, so a suite
# can exercise the ingestor without ever sending a multipart body, and an
# `upload_max_filesize=2M` in the image would survive it while SPEC 8.19.6
# documents 1 GB. This step sends one.
#
# The archive lives wherever the seeding PHP wrote it, which for a containerised
# run is inside that container. `curl --form` needs it locally, so it is copied
# out through the same channel the seed came from when SEED_CMD is a docker exec.
if [[ -n "${SEED_CMD:-}" ]] && [[ ! -f "$ARCHIVE" ]]; then
    LOCAL_ARCHIVE="$(mktemp /tmp/docup-edge-XXXXXX.tar)"
    # Re-use SEED_CMD's prefix to read the file back out of the container.
    ${SEED_CMD% php*} sh -c "cat ${ARCHIVE}" > "$LOCAL_ARCHIVE"
    ARCHIVE="$LOCAL_ARCHIVE"
fi

if [[ ! -f "$ARCHIVE" ]]; then
    printf 'the fixture archive is not readable at %s\n' "$ARCHIVE" >&2
    exit 1
fi

for pair in "${HOST}|${UPLOAD_PUBLIC}" "${PRIVATE_HOST}|${UPLOAD_PRIVATE}"; do
    h="${pair%%|*}"
    u="${pair##*|}"

    code="$(curl -sS -o /tmp/edge-publish.json -w '%{http_code}' \
        -H "Host: ${h}" \
        -H "Authorization: Bearer ${TOKEN}" \
        -F "archive=@${ARCHIVE}" \
        "${BASE}${u}")"

    if [[ "$code" = "201" ]]; then
        pass "published to ${h} over HTTP (201)"
    else
        fail "publishing to ${h} returned ${code}: $(tr -d '\n' < /tmp/edge-publish.json | head -c 300)"
        printf '\ncannot verify headers without a published document\n' >&2
        exit 1
    fi
done

printf '\n'

# ------------------------------------- SPEC 8.9.8: the handoff is internal ----
#
# 🛑 RM-102 (L-12). The handoff location serves artifact bytes with no
# access decision, so it must answer internal redirects and nothing else.
# Requested directly, a real artifact of the PRIVATE build must not be 200: on
# nginx that is the `internal;` directive, on Caddy it is `file_server` living
# only inside the X-Accel-Redirect handler. Without this request nothing asks
# for /_internal/ at all, and deleting `internal;` would leave this script green. The id is
# the last publish's, which the loop above sends to the private host.
#
# 🛑 The BODY is read, not only the status (RM-426, RM-725; corpus header-011).
# nginx's /_notfound/ location answers 404 by design, so when it leaked a
# private page it leaked it with status 404, and a check for 200 passed. Both
# locations are asked for the same real artifact, on every kind of host: one
# nginx server block answers them all, so a leak on the dashboard's host would
# run an author's script on the dashboard's origin.
#
# The page is read legitimately first. A marker that is not in the page would
# make every check below pass while proving nothing.
HANDOFF_MARKER='<title>Edge</title>'
PRIVATE_BUILD="$(tr -d '\n' < /tmp/edge-publish.json | sed -n 's/.*"build":{"id":"\([0-9a-fA-F-]*\)".*/\1/p')"

if [[ -z "$PRIVATE_BUILD" ]]; then
    fail 'the private publish named no build id, so /_internal/ could not be probed'
else
    curl -sS -o /tmp/edge-marker.b -H "Host: ${HOST}" "${BASE}${PUBLIC_PATH}"

    if ! grep -qF "$HANDOFF_MARKER" /tmp/edge-marker.b; then
        fail "the published page does not contain '${HANDOFF_MARKER}', so the handoff locations could not be probed"
    fi

    for probe_host in "$HOST" "$PRIVATE_HOST" "$APP_HOST"; do
        for location in _internal _notfound; do
            curl -sS --path-as-is -D /tmp/edge-internal.h -o /tmp/edge-internal.b \
                -H "Host: ${probe_host}" "${BASE}/${location}/builds/${PRIVATE_BUILD}/html/index.html"

            if grep -qF "$HANDOFF_MARKER" /tmp/edge-internal.b; then
                fail "🛑 SPEC 8.9.8: /${location}/ on ${probe_host} served a private artifact to a direct request ($(head -1 /tmp/edge-internal.h | tr -d '\r'))"
            elif grep -qiE '^HTTP/[0-9.]+ 200' /tmp/edge-internal.h; then
                fail "🛑 SPEC 8.9.8: /${location}/ on ${probe_host} answered a direct request with 200"
            else
                pass "/${location}/ on ${probe_host} refuses a direct request for a real artifact ($(head -1 /tmp/edge-internal.h | tr -d '\r'))"
            fi
        done
    done
fi

printf '\n'

# ------------------------------------------------- a public document, 200 ----
req "$HOST" "$PUBLIC_PATH" /tmp/edge-public.h

if ! grep -qiE '^HTTP/[0-9.]+ 200' /tmp/edge-public.h; then
    fail "a published document must serve 200 (got: $(head -1 /tmp/edge-public.h | tr -d '\r'))"
else
    pass 'a published document serves 200 through the edge'
fi

# SPEC 8.9.1: a file whose name has to be escaped in an address. The application
# escapes the storage key in X-Accel-Redirect and both drivers decode it, so a
# driver that stopped doing so answers 404 here and nowhere above.
if curl -sS -H "Host: ${HOST}" "${BASE}${PUBLIC_PATH}assets/%C3%89cran%201%20(draft).txt" | grep -qF EDGE-ESCAPED-NAME; then
    pass 'a file name with a space and an accent is served'
else
    fail 'a file name with a space and an accent must be served'
fi

# 🛑 The whole point: every preserved header present, exactly once.
#
# Content-Encoding and Cache-Tag are conditional — one needs a sidecar, the
# other a publicly cacheable response — so they are asserted where they apply
# rather than here.
for h in Cache-Control CDN-Cache-Control Content-Type ETag X-Content-Type-Options; do
    n="$(header_count "$h" /tmp/edge-public.h)"

    if [[ "$n" -eq 1 ]]; then
        pass "${h} present exactly once"
    else
        fail "${h} appeared ${n} times (SPEC 8.9.8 requires exactly one)"
    fi
done

# 🛑 Vary may appear more than once, but only with DISTINCT values. Two
# identical values are a duplicate, not the semantic union SPEC 8.9.8 permits —
# which is a real bug this script found on caddy-intercept.
VARY_TOTAL="$(header_count Vary /tmp/edge-public.h)"
VARY_UNIQUE="$(header_values Vary /tmp/edge-public.h | tr ',' '\n' | sed 's/^ *//;s/ *$//' \
    | tr '[:upper:]' '[:lower:]' | grep -c . || true)"
VARY_DEDUPED="$(header_values Vary /tmp/edge-public.h | tr ',' '\n' | sed 's/^ *//;s/ *$//' \
    | tr '[:upper:]' '[:lower:]' | sort -u | grep -c . || true)"

if [[ "$VARY_TOTAL" -ge 1 ]] && [[ "$VARY_UNIQUE" -eq "$VARY_DEDUPED" ]]; then
    pass "Vary carries ${VARY_DEDUPED} distinct value(s) with no duplicate"
else
    fail "Vary repeats a value ($(header_values Vary /tmp/edge-public.h | tr '\n' '|'))"
fi

if header_values Vary /tmp/edge-public.h | grep -qi 'accept-encoding'; then
    pass 'Vary includes Accept-Encoding (SPEC 8.9.13)'
else
    fail 'Vary must include Accept-Encoding'
fi

# SPEC 9.3.3: a public response carries cache tags scoped to mount, project,
# version and build.
for scope in 'm-' 'p-' 'v-' 'b-'; do
    if header_values Cache-Tag /tmp/edge-public.h | grep -q -- "$scope"; then
        pass "Cache-Tag carries the ${scope} scope"
    else
        fail "Cache-Tag must carry a ${scope} scope (SPEC 9.3.3)"
    fi
done

# 🛑 The internal path must never reach the reader. SPEC 8.9.8 requires the
# handoff location to be externally unreachable, which is easier to keep true
# when nobody has been handed its address.
if header_count X-Accel-Redirect /tmp/edge-public.h | grep -q '^0$'; then
    pass 'X-Accel-Redirect is stripped before the reader sees it'
else
    fail 'X-Accel-Redirect leaked to the reader'
fi

# SPEC 8.9.8: the payoff. The edge's file server answers ranges, which is what
# proves the bytes never went through PHP.
if header_values Accept-Ranges /tmp/edge-public.h | grep -qi bytes; then
    pass 'Accept-Ranges: bytes — the edge is serving the file'
else
    fail 'Accept-Ranges must be bytes; the edge is not serving the file'
fi

# ------------------------- 🛑 a PRIVATE document, SPEC 8.12.22 and 9.3.2 ----
#
# The single most important assertion in this file.
#
# 🛑 SPEC 12.3 refuses an anonymous request for a `members` project at the first
# conjunct, so the edge answers the project's `deny_status`. That is SPEC
# 8.12.22's containment property, stated there as "fetches a known-private asset
# through the real edge with no credentials and **fails on any 200**", and the
# assertion is exactly that sentence. It is stronger than checking a private
# 200's headers (SPEC 18.18's re-emission): a 404 cannot leak a document,
# however its headers are mangled.
#
# The private cache directives are still checked, on the refusal rather than on
# a 200, because `CachePolicy::forAbsence()` decides them and SPEC 9.3.2 applies
# to a refusal about something private just as it does to the document.
req "$PRIVATE_HOST" "$PUBLIC_PATH" /tmp/edge-private.h

# 🛑 SPEC 8.12.22: fails on any 200.
STATUS_PRIVATE="$(head -1 /tmp/edge-private.h | tr -d '\r')"

case "$STATUS_PRIVATE" in
    *' 200'*)
        fail "🛑 SPEC 8.12.22: a known-private asset served 200 with no credentials — ${STATUS_PRIVATE}" ;;
    *' 404'*)
        pass 'SPEC 8.12.22: a known-private asset is refused through the real edge with no credentials' ;;
    *)
        # 403 and 401 are permitted outcomes in their own narrow cases
        # (SPEC 8.12.23), and neither serves the document — so this is not a
        # containment failure, but it is not the configuration under test
        # either and must not pass silently.
        fail "a private asset must be refused; expected 404, got ${STATUS_PRIVATE}" ;;
esac

for axis in Cache-Control CDN-Cache-Control; do
    v="$(header_values "$axis" /tmp/edge-private.h | tr '[:upper:]' '[:lower:]')"

    if printf '%s' "$v" | grep -q 'private' && printf '%s' "$v" | grep -q 'no-store'; then
        pass "${axis} is private, no-store on a non-public project"
    else
        fail "${axis} must be private and no-store, got: ${v:-<absent>}"
    fi

    if printf '%s' "$v" | grep -q 'public'; then
        fail "${axis} must not be public on a non-public project"
    fi
done

if header_values Vary /tmp/edge-private.h | grep -qi cookie; then
    pass 'Vary includes Cookie on a private response (SPEC 9.3.2)'
else
    fail 'Vary must include Cookie on a private response'
fi

# SPEC 9.3.2: "and never a cache tag". A tag is a purge handle, and a private
# response carrying one has told the CDN it is cacheable content worth tracking.
if [[ "$(header_count Cache-Tag /tmp/edge-private.h)" -eq 0 ]]; then
    pass 'a private response carries no cache tag'
else
    fail 'a private response must carry no Cache-Tag'
fi

# --------------------------- 🛑 the NEGATIVE CONTROL, SPEC 8.12.22 ---------
#
# 🛑 **The refusal above is necessary; this is what makes it evidence.**
#
# The assertion above is SPEC 8.12.22's own sentence and it is necessary, but on
# its own it cannot tell containment from an outage: an installation whose
# documentation host is misconfigured refuses *everything*, and the positive
# half passes on it forever. The two halves together say what the requirement
# means — the asset is reachable, and it is reachable only with credentials.
#
#   positive: no credentials  -> not 200   (asserted above)
#   negative: a real session  -> 200       (asserted here)
#
# The session comes from deploy/seed-edge-fixture.php, which establishes it
# through `ReaderSessions::establish()` so the handle's hashing, the per-origin
# scoping and the cookie name are all the real ones.
if [[ -z "$PRIVATE_SESSION" ]]; then
    fail '🛑 SPEC 8.12.22: the fixture printed no reader session, so the negative control cannot run'
else
    req "$PRIVATE_HOST" "$PUBLIC_PATH" /tmp/edge-private-auth.h \
        -H "Cookie: __Host-docup_rsess=${PRIVATE_SESSION}"

    STATUS_AUTHED="$(head -1 /tmp/edge-private-auth.h | tr -d '\r')"

    case "$STATUS_AUTHED" in
        *' 200'*)
            pass 'SPEC 8.12.22 negative control: the same asset IS served to a member, so the refusal is a decision' ;;
        *)
            fail "🛑 SPEC 8.12.22 negative control: a member was refused (${STATUS_AUTHED}) — the positive half proves nothing" ;;
    esac

    # 🛑 And a member's 200 is still private on both axes. SPEC 9.3.2 is about
    # the response, not about the reader: a document served to one member must
    # not enter a shared cache where the next reader could be served it.
    #
    # 🛑 Present, private and no-store, once each, and Vary naming Cookie: the
    # 304's assertions. "Not public" alone passed an edge that dropped
    # CDN-Cache-Control altogether, which is the failure deploy/nginx.conf
    # records as measured (RM-779, B44-6).
    for axis in Cache-Control CDN-Cache-Control; do
        v="$(header_values "$axis" /tmp/edge-private-auth.h | tr '[:upper:]' '[:lower:]')"

        if [[ "$(header_count "$axis" /tmp/edge-private-auth.h)" -eq 1 ]] \
            && printf '%s' "$v" | grep -q 'private' \
            && printf '%s' "$v" | grep -q 'no-store' \
            && ! printf '%s' "$v" | grep -q 'public'; then
            pass "${axis} is private and no-store, once, on a member's private 200"
        else
            fail "🛑 ${axis} must be private and no-store, once, on a member's private 200, got: ${v:-nothing}"
        fi
    done

    if header_values Vary /tmp/edge-private-auth.h | grep -qi 'cookie'; then
        pass "Vary names Cookie on a member's private 200"
    else
        fail "🛑 Vary must name Cookie on a member's private 200 (got: $(header_values Vary /tmp/edge-private-auth.h))"
    fi

    if [[ "$(header_count Cache-Tag /tmp/edge-private-auth.h)" -eq 0 ]]; then
        pass "a member's private 200 carries no cache tag"
    else
        fail "a member's private 200 must carry no Cache-Tag"
    fi

    # 🛑 And the grant arrived. SPEC 8.12.11 materialises the decision as a
    # token in a cookie, and the whole Tier A/B/C ladder rests on it being set
    # on the response that served the bytes — which is a property of the real
    # edge, because a proxy that drops Set-Cookie would break authorisation
    # without breaking this request.
    if header_values Set-Cookie /tmp/edge-private-auth.h | grep -q '__Host-docup_grant='; then
        pass 'SPEC 8.12.11: the grant cookie survives the edge'
    else
        fail '🛑 SPEC 8.12.11: no __Host-docup_grant on a member read — the edge dropped Set-Cookie'
    fi

    # 🛑 And the member's revalidation is as private as the member's 200
    # (SPEC 8.9.9, SPEC 9.3.2, RM-263). A 304 updates the headers a cache
    # stored, and it is the answer a repeat reader gets most often. A driver
    # that loses or rewrites a directive on the 304 path makes a private
    # document cacheable on the one request nobody looks at.
    PRIVATE_ETAG="$(header_values ETag /tmp/edge-private-auth.h | head -1)"

    if [[ -z "$PRIVATE_ETAG" ]]; then
        fail "a member's private 200 carries no ETag, so its 304 cannot be checked"
    else
        req "$PRIVATE_HOST" "$PUBLIC_PATH" /tmp/edge-private-304.h \
            -H "Cookie: __Host-docup_rsess=${PRIVATE_SESSION}" \
            -H "If-None-Match: ${PRIVATE_ETAG}"

        if grep -qiE '^HTTP/[0-9.]+ 304' /tmp/edge-private-304.h; then
            pass "a member's repeat request is 304 (SPEC 8.9.9)"

            for axis in Cache-Control CDN-Cache-Control; do
                v="$(header_values "$axis" /tmp/edge-private-304.h | tr '[:upper:]' '[:lower:]')"

                if printf '%s' "$v" | grep -q 'private' \
                    && printf '%s' "$v" | grep -q 'no-store' \
                    && ! printf '%s' "$v" | grep -q 'public'; then
                    pass "${axis} is private and no-store on a member's 304"
                else
                    fail "🛑 ${axis} must be private and no-store on a member's 304, got: ${v:-nothing}"
                fi
            done

            if header_values Vary /tmp/edge-private-304.h | grep -qi 'cookie'; then
                pass "Vary names Cookie on a member's 304"
            else
                fail "🛑 Vary must name Cookie on a member's 304 (got: $(header_values Vary /tmp/edge-private-304.h))"
            fi

            if [[ "$(header_count Cache-Tag /tmp/edge-private-304.h)" -eq 0 ]]; then
                pass "a member's 304 carries no cache tag"
            else
                fail "a member's 304 must carry no Cache-Tag"
            fi
        else
            fail "a member's repeat request must be 304 (got: $(head -1 /tmp/edge-private-304.h | tr -d '\r'))"
        fi
    fi
fi

# ------------------------------------------- SPEC 18.18 on the 304 path ------
#
# 🛑 SPEC 8.9.9 makes 304 the COMMON case for a repeat reader, so this is the
# path most responses take — and it is the one where the headers are easiest to
# lose: **nginx omits an `add_header` on a 304 unless it carries `always`**, so
# a config that forgot it passes every check above and fails here. That is the
# property under test and it is a property of the driver, not of the document.
#
# 🛑 **On the PUBLIC host**, because an anonymous reader cannot obtain a
# private 200 to revalidate (SPEC 8.12.22, above) and therefore
# cannot obtain a private ETag. The `always` concern is unchanged — a dropped
# `Cache-Control` on a 304 is a dropped header whatever the project's
# visibility — so moving the probe keeps the driver property covered. The
# private combination on a 304, `private, no-store` with `Vary: Cookie`, is
# checked above with the member's session (RM-263).
ETAG="$(header_values ETag /tmp/edge-public.h | head -1 | tr -d "\r")"

if [[ -z "$ETAG" ]]; then
    fail 'the public response carries no ETag, so the 304 path cannot be checked'
else
    req "$HOST" "$PUBLIC_PATH" /tmp/edge-304.h -H "If-None-Match: ${ETAG}"

    if grep -qiE '^HTTP/[0-9.]+ 304' /tmp/edge-304.h; then
        pass 'a repeat request is 304 (SPEC 8.9.9)'

        # 🛑 Present at all is the assertion. A 304 that lost `Cache-Control`
        # is a 304 the edge dropped an `add_header` from, and the next one it
        # drops is on a private response.
        for axis in Cache-Control CDN-Cache-Control; do
            v="$(header_values "$axis" /tmp/edge-304.h)"

            if [[ -n "$v" ]]; then
                pass "${axis} survives the 304 (SPEC 18.18: nginx needs \`always\`)"
            else
                fail "${axis} was dropped on the 304; the driver is missing \`always\`"
            fi
        done

        if header_values Vary /tmp/edge-304.h | grep -qi 'accept-encoding'; then
            pass 'Vary survives the 304'
        else
            fail "Vary was dropped on the 304 (got: $(header_values Vary /tmp/edge-304.h))"
        fi
    else
        fail "a repeat request must be 304 (got: $(head -1 /tmp/edge-304.h | tr -d '\r'))"
    fi
fi

# ----------------------------------------------- SPEC 8.9.6, before anything --
#
# The rejection must come from the application, through the edge, unchanged.
#
# 🛑 `--path-as-is` is mandatory and this check is worthless without it. curl
# resolves dot segments CLIENT-side by default, so the first version of this
# probe sent `/etc/passwd` and recorded the honest 404 as a failure to reject a
# traversal. Browsers normalise too — which is the whole reason SPEC 8.9.6
# exists: the requests that arrive non-canonical come from clients that do not,
# so this script has to behave like one of those.
#
# Five forms, because they fail different branches of the gate and an edge that
# normalised before PHP would pass the first and fail the rest. The last four
# are refused by the Caddyfile's refuse_encoded_separators under caddy-intercept
# and by the application under nginx-accel, with the same rule names (RM-290).
for probe in \
    '/en/latest/../../etc/passwd' \
    '/en/latest/%2e%2e/%2e%2e/etc/passwd' \
    '/en/latest/..%2f..%2fetc/passwd' \
    '/en/latest/%2E%2E/etc/passwd' \
    '/en/latest/..%2F..%2Fetc/passwd'
do
    curl -sS --path-as-is -D /tmp/edge-traversal.h -o /dev/null \
        -H "Host: ${HOST}" "${BASE}${probe}"

    if grep -qiE '^HTTP/[0-9.]+ 400' /tmp/edge-traversal.h; then
        pass "400 at the edge: ${probe}"
    else
        fail "${probe} must be 400 (got: $(head -1 /tmp/edge-traversal.h | tr -d '\r'))"
    fi

    # 🛑 And the rejection must NAME its rule. SPEC 8.9.6 puts this gate ahead of
    # every cache lookup and resolution, and a 400 with no reason cannot be told
    # apart from a 400 that happened later for some other cause — which is the
    # difference between an auditable ordering and an assumed one.
    reason="$(header_values X-DocUp-Resolver /tmp/edge-traversal.h | tr -d '\r')"

    case "$reason" in
        path.*) pass "the rejection names its rule: ${reason}" ;;
        *)      fail "X-DocUp-Resolver must name a path rule (got: '${reason}')" ;;
    esac
done

# ------------------------------------------------- SPEC 8.9.3, the hard 404 ---
req "nothing.${APEX}" '/en/latest/' /tmp/edge-unknown.h

if grep -qiE '^HTTP/[0-9.]+ 404' /tmp/edge-unknown.h; then
    pass 'an unknown host is a hard 404 and serves no default project'
else
    fail "an unknown host must be 404 (got: $(head -1 /tmp/edge-unknown.h | tr -d '\r'))"
fi

# ------------------------------------- SPEC 8.11.5, the build's own 404.html ---
#
# ADR 0014. A missing page in the public project, whose build ships a
# 404.html with no root-absolute reference: the edge must serve THAT page, with
# status 404, through the same internal location as every artifact. Then the
# two ways an edge gets this wrong once the status is overridden: a matching
# If-None-Match turning it into a bodiless 404, and a Range into a partial one.
NOTFOUND_URL="${BASE}${PUBLIC_PATH}no-such-page/"

for variant in plain conditional range; do
    case "$variant" in
        plain)       extra=() ;;
        conditional) extra=(-H 'If-None-Match: *') ;;
        range)       extra=(-H 'Range: bytes=0-3') ;;
    esac

    curl -sS -D /tmp/edge-404.h -o /tmp/edge-404.b -H "Host: ${HOST}" "${extra[@]}" "$NOTFOUND_URL"

    if ! grep -qiE '^HTTP/[0-9.]+ 404' /tmp/edge-404.h; then
        fail "SPEC 8.11.5 (${variant}): a missing page must be 404 (got: $(head -1 /tmp/edge-404.h | tr -d '\r'))"
    elif ! grep -q 'EDGE-BUILD-404-MARKER' /tmp/edge-404.b; then
        fail "SPEC 8.11.5 (${variant}): the 404 must carry the build's own 404.html, whole"
    elif grep -qi '^X-Accel-Redirect:' /tmp/edge-404.h; then
        fail "SPEC 8.9.8 (${variant}): the internal path leaked on the 404"
    else
        pass "SPEC 8.11.5 (${variant}): a missing page is the build's own 404.html, with status 404"
    fi
done

# ------------------------------- SPEC 9.2: the 500 MB byte handoff ---------
#
# §9.2's last budget: "PHP memory flat" for a 500 MB artifact, with `Range`.
# Measured once by hand in P04 and never again. Here it is part of every run,
# on both drivers.
#
# 🛑 A proof by contradiction, as ADR 0001 made it on 200 MB at 16M. The
# image's memory_limit is read first and must sit well below the artifact:
# then a 200 carrying every byte, and a 206 carrying the exact slice, cannot
# have been held in PHP's memory. A limit of -1 or one above the artifact
# would let the same responses arrive through PHP, so either voids this leg
# rather than passing it.
#
# Incompressible bytes, because the ingestor sidecars compressible types
# (§8.9.13), and a sidecar would serve something other than the file.
# Last in the script, because it republishes the public project.
#
# EDGE_LARGE_MB overrides the size for a quick local run; CI uses the default.
LARGE_MB="${EDGE_LARGE_MB:-500}"
LARGE_BYTES=$((LARGE_MB * 1024 * 1024))
LARGE_DIR="$(mktemp -d /tmp/docup-edge-large-XXXXXX)"

if [[ -n "${SEED_CMD:-}" ]]; then
    LIMIT="$(${SEED_CMD% php*} php -r 'echo ini_get("memory_limit");' | tr -d '\r')"
else
    LIMIT="$(php -r 'echo ini_get("memory_limit");')"
fi

case "$LIMIT" in
    *G|*g) LIMIT_BYTES=$(( ${LIMIT%?} * 1024 * 1024 * 1024 )) ;;
    *M|*m) LIMIT_BYTES=$(( ${LIMIT%?} * 1024 * 1024 )) ;;
    *K|*k) LIMIT_BYTES=$(( ${LIMIT%?} * 1024 )) ;;
    -1|'') LIMIT_BYTES=-1 ;;
    *) LIMIT_BYTES="$LIMIT" ;;
esac

if [[ "$LIMIT_BYTES" -le 0 ]] || [[ $((LIMIT_BYTES * 2)) -gt "$LARGE_BYTES" ]]; then
    fail "🛑 SPEC 9.2: PHP memory_limit is ${LIMIT:-unset}; it must be under half of ${LARGE_MB} MB for the handoff to prove anything"
else
    pass "SPEC 9.2: PHP memory_limit ${LIMIT}, under half the ${LARGE_MB} MB artifact"

    mkdir -p "$LARGE_DIR/tree"
    tar -xf "$ARCHIVE" -C "$LARGE_DIR/tree"
    head -c "$LARGE_BYTES" /dev/urandom > "$LARGE_DIR/tree/html/large.bin"
    tar --format=ustar --owner=0 --group=0 -cf "$LARGE_DIR/large.tar" -C "$LARGE_DIR/tree" html

    started="$(date +%s)"
    code="$(curl -sS -o /tmp/edge-large-publish.json -w '%{http_code}' \
        -H "Host: ${HOST}" \
        -H "Authorization: Bearer ${TOKEN}" \
        -F "archive=@${LARGE_DIR}/large.tar" \
        "${BASE}${UPLOAD_PUBLIC}")"

    if [[ "$code" = "201" ]]; then
        pass "SPEC 9.2: a ${LARGE_MB} MB artifact published over HTTP (201, $(( $(date +%s) - started )) s)"

        LARGE_PATH="${PUBLIC_PATH%/}/large.bin"
        started="$(date +%s)"
        code="$(curl -sS -o "$LARGE_DIR/got.bin" -w '%{http_code}' -H "Host: ${HOST}" "${BASE}${LARGE_PATH}")"
        got="$(wc -c < "$LARGE_DIR/got.bin" | tr -d ' ')"

        if [[ "$code" = "200" ]] && [[ "$got" = "$LARGE_BYTES" ]] \
            && cmp -s "$LARGE_DIR/got.bin" "$LARGE_DIR/tree/html/large.bin"; then
            pass "SPEC 9.2: the ${LARGE_MB} MB artifact downloaded whole and byte-identical (200, $(( $(date +%s) - started )) s)"
        else
            fail "🛑 SPEC 9.2: the ${LARGE_MB} MB download returned ${code} with ${got} of ${LARGE_BYTES} bytes, or different bytes"
        fi

        # One MiB in, ten bytes: P04's own request. curl, not req(): req()
        # discards the body, and the body is what is compared.
        curl -sS -D /tmp/edge-large-range.h -o "$LARGE_DIR/range.bin" \
            -H "Host: ${HOST}" -H 'Range: bytes=1048576-1048585' "${BASE}${LARGE_PATH}"

        if grep -qiE '^HTTP/[0-9.]+ 206' /tmp/edge-large-range.h \
            && grep -qiE "^Content-Range: bytes 1048576-1048585/${LARGE_BYTES}"$'\r'"?$" /tmp/edge-large-range.h \
            && cmp -s "$LARGE_DIR/range.bin" <(tail -c +1048577 "$LARGE_DIR/tree/html/large.bin" | head -c 10); then
            pass "SPEC 9.2: a Range request answers 206 with the exact slice of the ${LARGE_MB} MB artifact"
        else
            fail "🛑 SPEC 9.2: the Range request did not answer 206 with bytes 1048576-1048585/${LARGE_BYTES} (got: $(head -1 /tmp/edge-large-range.h | tr -d '\r'))"
        fi
    else
        fail "SPEC 9.2: publishing the ${LARGE_MB} MB artifact returned ${code}: $(tr -d '\n' < /tmp/edge-large-publish.json | head -c 300)"
    fi
fi

rm -rf "$LARGE_DIR"

# ----------------------------------------- SPEC 9.3.5: slow request bodies ----
#
# 🛑 RM-478. More unfinished POSTs than PHP can have threads, from callers nobody
# knows, each sending another byte every second. An ordinary request has to be
# answered while they are open. On the edge this replaces, it never was.
#
# The addresses are the ones an attacker would choose: any page, and the ones that
# accept an archive or a webhook, with an invented token and id and a body that
# says it is large, which PHP reads for itself.
HOSTPORT="${BASE#*://}"
HOSTPORT="${HOSTPORT%%/*}"
EDGE_ADDR="${HOSTPORT%%:*}"
EDGE_PORT="${HOSTPORT##*:}"
[[ "$EDGE_PORT" = "$HOSTPORT" ]] && EDGE_PORT=80

hold_slow_posts() {
    local label="$1" path="$2" length="$3" header="$4" count=80 fd i code took
    local -a held=()

    for ((i = 0; i < count; i++)); do
        exec {fd}<>"/dev/tcp/${EDGE_ADDR}/${EDGE_PORT}"
        printf 'POST %s HTTP/1.1\r\nHost: %s\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: %s\r\n%s\r\na=' \
            "$path" "$APP_HOST" "$length" "$header" >&"$fd"
        held+=("$fd")
    done

    (
        trap '' PIPE
        while sleep 1; do
            for fd in "${held[@]}"; do printf 'x' >&"$fd" || true; done
        done
    ) 2> /dev/null &
    local drip=$!

    sleep 3
    code="$(curl -sS -m 8 -o /dev/null -w '%{http_code}' -H "Host: ${APP_HOST}" "${BASE}/_/health" 2> /dev/null || true)"
    took="$(curl -sS -m 8 -o /dev/null -w '%{time_total}' -H "Host: ${APP_HOST}" "${BASE}/_/health" 2> /dev/null || true)"

    kill "$drip" 2> /dev/null || true
    wait "$drip" 2> /dev/null || true
    for fd in "${held[@]}"; do exec {fd}>&-; done

    if [[ "$code" = "200" ]]; then
        pass "SPEC 9.3.5: ${count} slow POSTs ${label} hold up nobody else (health answered in ${took} s)"
    else
        fail "🛑 SPEC 9.3.5: with ${count} slow POSTs ${label} open, /_/health answered '${code}' and not 200"
    fi
}

hold_slow_posts 'to an ordinary page' '/' 500000 ''
hold_slow_posts 'to an upload address' "$UPLOAD_PUBLIC" 5000000 $'Authorization: Bearer docup_pat_unknown\r\n'
hold_slow_posts 'to the dashboard upload address' '/o/x/projects/y/versions/z/uploads' 5000000 ''
hold_slow_posts 'to a webhook' '/_/webhook/0192f0a0-0000-7000-8000-000000000001' 5000000 ''

# The size, on the driver whose configuration sets one for each kind of request.
# nginx reads every body to disk first and has one limit for all of them.
if [[ "$DRIVER" = "caddy-intercept" ]]; then
    head -c 2000000 /dev/zero > /tmp/edge-body.bin
    size_of() {
        curl -sS -o /tmp/edge-body.out -w '%{http_code}' -H "Host: ${APP_HOST}" "$@" || true
    }

    code="$(size_of --data-binary @/tmp/edge-body.bin "${BASE}/login")"
    [[ "$code" = "413" ]] && pass 'SPEC 9.3.5: a 2 MB body to an ordinary page is refused (413)' \
        || fail "SPEC 9.3.5: a 2 MB body to an ordinary page answered ${code} and not 413"

    code="$(size_of -H 'Transfer-Encoding: chunked' --data-binary @/tmp/edge-body.bin "${BASE}/login")"
    [[ "$code" = "413" ]] && pass 'SPEC 9.3.5: and so is one that does not say how long it is' \
        || fail "SPEC 9.3.5: a 2 MB chunked body answered ${code} and not 413"

    code="$(size_of -H 'Authorization: Bearer docup_pat_unknown' -F "archive=@/tmp/edge-body.bin" "${BASE}${UPLOAD_PUBLIC}")"
    if [[ "$code" = "401" ]] && grep -q unauthenticated /tmp/edge-body.out; then
        pass 'SPEC 8.19.6: an archive with an unknown token is told so (401), not that it is too large'
    else
        fail "SPEC 8.19.6: an archive with an unknown token answered ${code} and not 401"
    fi
fi

# ----------------------------------------------------------------- the result
printf '\n'

if [[ "$FAILURES" -gt 0 ]]; then
    printf '%s: %d assertion(s) failed\n\n' "$DRIVER" "$FAILURES" >&2
    exit 1
fi

printf '%s: every SPEC 18.18 assertion passed\n\n' "$DRIVER"
