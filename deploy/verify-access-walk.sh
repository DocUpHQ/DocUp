#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 The DocUp contributors
# SPDX-License-Identifier: Apache-2.0

# ------------------------------------------------------------------------------
# §17's second Phase 42 exit criterion, against a real Keycloak.
# ------------------------------------------------------------------------------
#
# > "Using only the dashboard, a new operator creates an OIDC binding, completes
# > its test login against CI's Keycloak, writes a policy, issues a share link
# > and revokes it — and a reader's access changes at each step. The same walk
# > succeeds using only the API, and again using only the CLI."
#
# Three walks over three projects the seed left bare — a private version, no
# binding, no policy — one per interface. Each walk is the same sentence:
#
#   1. a reader sees nothing;
#   2. an OIDC binding is created, moved to `verifying` and probed;
#   3. activation is REFUSED, because nobody has signed in through it;
#   4. the operator's test login is completed at Keycloak, by this script
#      playing the browser, and activation now succeeds;
#   5. the reader still sees nothing: a binding alone grants nothing;
#   6. a policy and a rule naming the binding are written, and the reader
#      signs in at Keycloak and reads;
#   7. a share-link binding is made active the same way (its test login is a
#      link issued on it, presented), the rule is REPLACED by one admitting
#      the realm or a link — §8.12.6's first matching rule decides, so a second
#      rule for the same version would never be reached — and a link is
#      issued: a stranger holding the link reads;
#   8. the link is revoked: the stranger, link and cookie in hand, reads
#      nothing.
#
# 🛑 **Each interface on its own.** The dashboard walk uses the dashboard's own
# routes, signed in with a password and carrying its XSRF token, as the Vue
# forms do; the API walk uses only a bearer token; the CLI walk uses only
# `php artisan`. No walk reads the database, and none borrows a step from
# another, so a missing screen, endpoint or command fails exactly one walk.
#
# The browser is `deploy/verify-oidc.sh`'s, sourced: its per-origin cookie jar,
# `hop`, and `sign_in`, whose reasons are written down there.
#
# Usage, after the OIDC job's setup and `deploy/seed-oidc-fixture.php`:
#   set -a; . /tmp/oidc-hosts.env; set +a
#   bash deploy/verify-access-walk.sh
#
# Environment (all printed by the seed):
#   DOCUP_WALK_ORG, DOCUP_WALK_EMAIL, DOCUP_WALK_PASSWORD, DOCUP_WALK_TOKEN
#   DOCUP_WALK_{DASH,API,CLI}_{HOST,PROJECT,SLUG}
#   DOCUP_COMPOSE   the compose command for the CLI walk

set -euo pipefail

# shellcheck source=deploy/verify-oidc.sh
source "$(dirname "$0")/verify-oidc.sh"

COMPOSE="${DOCUP_COMPOSE:-docker compose -f compose.yaml -f compose.source.yaml -f compose.oidc.yaml}"
APP_HOST="${DOCUP_WALK_APP_HOST:-docup.localhost}"
ISSUER="https://keycloak:8443/realms/acme"
CLIENT_ID="docup-acme"
CLIENT_SECRET="acme-client-secret-for-tests-only"
IDP_USER="reader-at-acme"
IDP_PASSWORD="acme-reader-password-for-tests-only"

ORG="${DOCUP_WALK_ORG:?run deploy/seed-oidc-fixture.php and export its output}"

# ---------------------------------------------------------------- the reader

# Forget one origin's cookies: a different person, or the same person later
# without what they were holding.
forget_host() {
    local key
    for key in "${!COOKIES[@]}"; do
        case "$key" in
            "$1|"*) unset "COOKIES[$key]" ;;
        esac
    done
}

# Follow one redirect on a host, whose Location may be a path.
follow() {
    local host="$1" next
    next="$(location)"
    case "$next" in
        /*) next="https://${host}${next}" ;;
    esac
    hop "$next"
}

# What a stranger with no cookies sees at the private version.
stranger_sees() {
    local label="$1" host="$2" expected="$3"
    forget_host "$host"
    hop "https://${host}/en/v1/"
    if [ "$(status)" = "$expected" ]; then
        pass "$label"
    else
        fail "${label} — answered $(status), not ${expected}"
    fi
}

# A stranger opens a share link: the conversion redirect, then the page.
link_reads() {
    local label="$1" host="$2" secret="$3" expected="$4"
    forget_host "$host"
    hop "https://${host}/en/v1/?docup_share=${secret}"
    if [ "$(status)" = 302 ]; then
        follow "$host"
    fi
    if [ "$(status)" = "$expected" ]; then
        pass "$label"
    else
        fail "${label} — answered $(status), not ${expected}"
    fi
}

# The same stranger, later, with the cookie the conversion gave them.
cookie_reads() {
    local label="$1" host="$2" expected="$3"
    hop "https://${host}/en/v1/"
    if [ "$(status)" = "$expected" ]; then
        pass "$label"
    else
        fail "${label} — answered $(status), not ${expected}"
    fi
}

# The reader signs in at Keycloak and reads; `sign_in` asserts every hop.
reader_signs_in() {
    forget_host "$2"
    forget_host "keycloak:8443"
    sign_in acme "$2" "$IDP_USER" "$IDP_PASSWORD" || fail "$1"
}

# ---------------------------------------------------------------- the operator at Keycloak

# 🛑 The operator's half of §8.12.19: open the URL DocUp gave, sign in at the
# provider, and land on DocUp's one callback. A fresh provider session each
# time, so a single sign-on left over from an earlier step cannot complete a
# test login nobody typed a password for.
test_login_at_keycloak() {
    local label="$1" authorise="$2"
    case "$authorise" in
        "${ISSUER}/protocol/openid-connect/auth"*) : ;;
        *) fail "${label}: the test login did not send the operator to the acme realm (${authorise})"; return 1 ;;
    esac
    printf '%s' "$authorise" | grep -q 'code_challenge_method=S256' \
        || { fail "${label}: the test login's request carries no S256 challenge"; return 1; }

    forget_host "keycloak:8443"
    hop "$authorise"
    [ "$(status)" = 200 ] || { fail "${label}: Keycloak's login page answered $(status)"; return 1; }

    local action
    action="$(
        tr -d '\n' < "$WORK/body" \
            | sed -E 's#.*<form[^>]*action="([^"]*login-actions/authenticate[^"]*)".*#\1#' \
            | sed 's/&amp;/\&/g'
    )"
    case "$action" in
        https://keycloak:8443/*) : ;;
        *) fail "${label}: could not find Keycloak's login form"; return 1 ;;
    esac

    hop "$action" POST "username=${IDP_USER}&password=${IDP_PASSWORD}&credentialId="
    local callback
    callback="$(location)"
    case "$callback" in
        "https://${APP_HOST}/_/auth/oidc/callback/"*"?"*) : ;;
        *) fail "${label}: Keycloak answered $(status) → ${callback}, not DocUp's callback"; return 1 ;;
    esac

    hop "$callback"
    if [ "$(status)" = 302 ] && location | grep -q 'status=binding-test-login-passed'; then
        pass "${label}: the operator's test login completed at Keycloak"
    else
        fail "${label}: the callback answered $(status) → $(location)"
        return 1
    fi
}

# ---------------------------------------------------------------- JSON

# A value out of the last response body, by a dotted path.
json() {
    python3 - "$WORK/body" "$1" <<'PY'
import json, sys
value = json.load(open(sys.argv[1]))
for key in sys.argv[2].split('.'):
    value = value[int(key)] if isinstance(value, list) else value[key]
print(json.dumps(value) if isinstance(value, (dict, list)) else value)
PY
}

expect() {
    local code="$1" label="$2"
    if [ "$(status)" = "$code" ]; then
        pass "$label"
    else
        fail "${label} — answered $(status), not ${code}: $(head -c 300 "$WORK/body")"
        return 1
    fi
}

# §8.12.5's requirement admitting a reader of the realm OR a holder of a link.
either_requirement() {
    printf '{"any":[{"leaf":"binding","binding_id":"%s"},{"leaf":"share","binding_id":"%s"}]}' "$1" "$2"
}

either_rule() {
    printf '{"label":"admit acme or a link","effect":"allow","requirement":%s,"versions":["v1"]}' "$(either_requirement "$1" "$2")"
}

# ================================================================ the API walk

api() {
    local -a args=(-sS -o "$WORK/body" -D "$WORK/headers" --max-time 60 -X "$1"
        -H "Host: ${APP_HOST}" -H 'X-Forwarded-Proto: https'
        -H "Authorization: Bearer ${DOCUP_WALK_TOKEN}" -H 'Accept: application/json')
    [ -z "${3:-}" ] || args+=(-H 'Content-Type: application/json' --data "$3")
    curl "${args[@]}" "${EDGE}$2" || true
}

walk_api() {
    local host="$DOCUP_WALK_API_HOST" base="/api/v3/projects/${DOCUP_WALK_API_PROJECT}"
    printf '\nThe API walk — %s\n' "$host"

    stranger_sees 'api: before anything, the private version is not there' "$host" 404

    api POST "$base/bindings" "{\"type\":\"oidc\",\"name\":\"acme realm\",\"config\":{\"issuer\":\"${ISSUER}\",\"client_id\":\"${CLIENT_ID}\",\"provisioning\":\"create_reader\"},\"secrets\":{\"client_secret\":\"${CLIENT_SECRET}\"}}"
    expect 201 'api: an OIDC binding is created' || return 1
    local oidc
    oidc="$(json data.id)"

    api POST "$base/bindings/${oidc}/transition" '{"state":"verifying"}'
    expect 200 'api: the binding moves to verifying' || return 1
    api POST "$base/bindings/${oidc}/probe"
    expect 200 'api: the binding is probed' || return 1

    api POST "$base/bindings/${oidc}/transition" '{"state":"active"}'
    expect 422 'api: activation is refused before anybody has signed in through it' || return 1

    api POST "$base/bindings/${oidc}/test-login"
    expect 201 'api: a test login is started' || return 1
    test_login_at_keycloak 'api' "$(json test_login.url)" || return 1

    api POST "$base/bindings/${oidc}/transition" '{"state":"active"}'
    expect 200 'api: and now the binding becomes active' || return 1

    stranger_sees 'api: an active binding alone grants nothing' "$host" 404

    api POST "$base/reader-policy" '{}'
    expect 201 'api: a policy is written' || return 1
    api POST "$base/reader-policy/rules" "{\"label\":\"admit acme\",\"effect\":\"allow\",\"requirement\":{\"leaf\":\"binding\",\"binding_id\":\"${oidc}\"},\"versions\":[\"v1\"]}"
    expect 201 'api: a rule admits the binding' || return 1
    local realm_rule
    realm_rule="$(json data.id)"

    reader_signs_in 'api: the reader signs in at Keycloak and reads' "$host"

    api POST "$base/bindings" '{"type":"shared_link","name":"links","shareable":true}'
    expect 201 'api: a share-link binding is created' || return 1
    local link
    link="$(json data.id)"
    api POST "$base/bindings/${link}/transition" '{"state":"verifying"}'
    expect 200 'api: it moves to verifying' || return 1
    api POST "$base/bindings/${link}/probe"
    expect 200 'api: it is probed' || return 1

    local expires
    expires="$(date -u -d '+2 days' +%Y-%m-%dT%H:%M:%SZ)"
    api POST "$base/share-credentials" "{\"binding_id\":\"${link}\",\"kind\":\"shared_link\",\"label\":\"test login\",\"expires_at\":\"${expires}\"}"
    expect 201 'api: a link for the test login is issued' || return 1
    api POST "$base/bindings/${link}/test-login" "{\"credential\":\"$(json secret)\"}"
    expect 201 'api: the share-link binding passes its test login' || return 1
    api POST "$base/bindings/${link}/transition" '{"state":"active"}'
    expect 200 'api: and becomes active' || return 1
    api DELETE "$base/reader-policy/rules/${realm_rule}"
    expect 204 'api: the realm-only rule is removed' || return 1
    api POST "$base/reader-policy/rules" "$(either_rule "$oidc" "$link")"
    expect 201 'api: one rule admits the realm or a share link' || return 1

    api POST "$base/share-credentials" "{\"binding_id\":\"${link}\",\"kind\":\"shared_link\",\"label\":\"for a stranger\",\"expires_at\":\"${expires}\"}"
    expect 201 'api: a share link is issued' || return 1
    local secret credential
    secret="$(json secret)"
    credential="$(json data.id)"
    link_reads 'api: a stranger with the link reads' "$host" "$secret" 200

    api DELETE "$base/share-credentials/${credential}"
    expect 204 'api: the link is revoked' || return 1
    cookie_reads "api: the stranger's cookie stops working at once" "$host" 404
    link_reads 'api: and the link itself is dead' "$host" "$secret" 404
}

# ================================================================ the CLI walk

cli() {
    # shellcheck disable=SC2086
    $COMPOSE exec -T app php artisan "$@" --no-interaction
}

cli_step() {
    local label="$1"
    shift
    if cli "$@" > "$WORK/body" 2> "$WORK/stderr"; then
        pass "$label"
    else
        fail "${label}: $(head -c 300 "$WORK/stderr") $(head -c 300 "$WORK/body")"
        return 1
    fi
}

walk_cli() {
    local host="$DOCUP_WALK_CLI_HOST" project="${ORG}/${DOCUP_WALK_CLI_SLUG}" as="--as=${DOCUP_WALK_EMAIL}"
    printf '\nThe CLI walk — %s\n' "$host"

    stranger_sees 'cli: before anything, the private version is not there' "$host" 404

    printf '%s\n' "$CLIENT_SECRET" | cli docup:auth:create "$project" oidc 'acme realm' \
        "--config=issuer=${ISSUER}" "--config=client_id=${CLIENT_ID}" '--config=provisioning=create_reader' \
        --secret=client_secret "$as" --json > "$WORK/body" 2> "$WORK/stderr" \
        && pass 'cli: an OIDC binding is created, its secret read from standard input' \
        || { fail "cli: docup:auth:create failed: $(head -c 300 "$WORK/stderr")"; return 1; }
    local oidc
    oidc="$(json data.id)"

    cli_step 'cli: the binding moves to verifying' docup:auth:transition "$oidc" verifying "$as" || return 1
    cli_step 'cli: the binding is probed' docup:auth:probe "$oidc" || return 1

    if cli docup:auth:transition "$oidc" active "$as" > "$WORK/body" 2>&1; then
        fail 'cli: activation succeeded before anybody signed in through the binding'
        return 1
    fi
    pass 'cli: activation is refused before anybody has signed in through it'

    cli_step 'cli: a test login is started' docup:auth:test-login "$oidc" "$as" --json || return 1
    test_login_at_keycloak 'cli' "$(json url)" || return 1
    cli_step 'cli: and now the binding becomes active' docup:auth:transition "$oidc" active "$as" || return 1

    stranger_sees 'cli: an active binding alone grants nothing' "$host" 404

    cli_step 'cli: a policy is written' docup:policy:create "$project" "$as" || return 1
    cli_step 'cli: a rule admits the binding' docup:policy:rule-add "$project" 'admit acme' \
        "--requirement={\"leaf\":\"binding\",\"binding_id\":\"${oidc}\"}" --only-version=v1 "$as" --json || return 1
    local realm_rule
    realm_rule="$(json data.id)"

    reader_signs_in 'cli: the reader signs in at Keycloak and reads' "$host"

    cli_step 'cli: a share-link binding is created' docup:auth:create "$project" shared_link links --shareable "$as" --json || return 1
    local link
    link="$(json data.id)"
    cli_step 'cli: it moves to verifying' docup:auth:transition "$link" verifying "$as" || return 1
    cli_step 'cli: it is probed' docup:auth:probe "$link" || return 1
    cli_step 'cli: a link for the test login is issued' docup:share-links:issue "$project" "$link" 'test login' --expires='+2 days' "$as" --json || return 1
    # 🛑 Read before the pipe: the pipeline's redirect truncates the file the
    # left-hand side would be reading, and the two run at the same time.
    local test_secret
    test_secret="$(json secret)"
    printf '%s\n' "$test_secret" | cli docup:auth:test-login "$link" "$as" --credential > "$WORK/body" 2> "$WORK/stderr" \
        && pass 'cli: the share-link binding passes its test login, the link read from standard input' \
        || { fail "cli: the credential test login failed: $(head -c 300 "$WORK/stderr")"; return 1; }
    cli_step 'cli: and becomes active' docup:auth:transition "$link" active "$as" || return 1
    cli_step 'cli: the realm-only rule is removed' docup:policy:rule-remove "$project" "$realm_rule" "$as" || return 1
    cli_step 'cli: one rule admits the realm or a share link' docup:policy:rule-add "$project" 'admit acme or a link' \
        "--requirement=$(either_requirement "$oidc" "$link")" --only-version=v1 "$as" || return 1

    cli_step 'cli: a share link is issued' docup:share-links:issue "$project" "$link" 'for a stranger' --expires='+2 days' "$as" --json || return 1
    local secret credential
    secret="$(json secret)"
    credential="$(json id)"
    link_reads 'cli: a stranger with the link reads' "$host" "$secret" 200

    cli_step 'cli: the link is revoked' docup:share-links:revoke "$project" "$credential" "$as" || return 1
    cookie_reads "cli: the stranger's cookie stops working at once" "$host" 404
    link_reads 'cli: and the link itself is dead' "$host" "$secret" 404
}

# ================================================================ the dashboard walk

# The XSRF token the Vue forms send: Laravel's cookie, URL-decoded.
xsrf() {
    python3 -c 'import sys, urllib.parse; print(urllib.parse.unquote(sys.argv[1]))' \
        "${COOKIES["${APP_HOST}|XSRF-TOKEN"]:-}"
}

# One form submission, as the browser sends it.
dash() {
    local path="$1" data="${2:-}"
    curl -sS -o "$WORK/body" -D "$WORK/headers" --max-time 60 -X POST \
        -H "Host: ${APP_HOST}" -H 'X-Forwarded-Proto: https' \
        -H "Cookie: $(cookie_header "$APP_HOST")" \
        -H "X-XSRF-TOKEN: $(xsrf)" \
        -H "Referer: https://${APP_HOST}${ACCESS}" \
        -H 'Content-Type: application/x-www-form-urlencoded' \
        --data "$data" \
        "${EDGE}${path}" || true
    remember_cookies "$APP_HOST"
}

urlencode() {
    python3 -c 'import sys, urllib.parse; print(urllib.parse.quote(sys.argv[1], safe=""))' "$1"
}

# The Access screen's props, as the Vue page receives them.
access_props() {
    hop "https://${APP_HOST}${ACCESS}"
    [ "$(status)" = 200 ] || { fail "dashboard: the Access screen answered $(status)"; return 1; }
    python3 - "$WORK/body" > "$WORK/props" <<'PY'
import html, json, re, sys
page = open(sys.argv[1], encoding='utf-8').read()
match = re.search(r'<script[^>]*data-page="app"[^>]*>(.*?)</script>', page, re.S)
raw = match.group(1) if match else html.unescape(re.search(r'data-page="([^"]*)"', page).group(1))
print(json.dumps(json.loads(raw)['props']))
PY
    cp "$WORK/props" "$WORK/body"
}

binding_named() {
    access_props || return 1
    python3 - "$WORK/props" "$1" <<'PY'
import json, sys
props = json.load(open(sys.argv[1]))
print(next(b['id'] for b in props['bindings'] if b['name'] == sys.argv[2]))
PY
}

dash_step() {
    local label="$1" path="$2" data="${3:-}"
    dash "$path" "$data"
    if [ "$(status)" = 302 ]; then
        pass "$label"
    else
        fail "${label} — answered $(status)"
        return 1
    fi
}

walk_dashboard() {
    local host="$DOCUP_WALK_DASH_HOST"
    ACCESS="/o/${ORG}/projects/${DOCUP_WALK_DASH_SLUG}/access"
    printf '\nThe dashboard walk — %s\n' "$host"

    stranger_sees 'dashboard: before anything, the private version is not there' "$host" 404

    hop "https://${APP_HOST}/login"
    expect 200 'dashboard: the sign-in page renders' || return 1
    dash /login "email=$(urlencode "$DOCUP_WALK_EMAIL")&password=$(urlencode "$DOCUP_WALK_PASSWORD")"
    [ "$(status)" = 302 ] && pass 'dashboard: the operator signs in with a password' \
        || { fail "dashboard: sign-in answered $(status)"; return 1; }

    dash_step 'dashboard: an OIDC binding is created' "${ACCESS}/bindings" \
        "type=oidc&name=$(urlencode 'acme realm')&issuer=$(urlencode "$ISSUER")&client_id=${CLIENT_ID}&client_secret=$(urlencode "$CLIENT_SECRET")&provisioning=create_reader" || return 1
    local oidc
    oidc="$(binding_named 'acme realm')" || { fail 'dashboard: the new binding is not on the Access screen'; return 1; }

    dash_step 'dashboard: the binding moves to verifying' "${ACCESS}/bindings/${oidc}" '_method=PATCH&state=verifying' || return 1
    dash_step 'dashboard: the binding is probed' "${ACCESS}/bindings/${oidc}/probe" || return 1

    dash "${ACCESS}/bindings/${oidc}" '_method=PATCH&state=active'
    access_props || return 1
    if [ "$(python3 -c 'import json,sys; p=json.load(open(sys.argv[1])); print(next(b["state"] for b in p["bindings"] if b["id"]==sys.argv[2]))' "$WORK/props" "$oidc")" = verifying ]; then
        pass 'dashboard: activation is refused before anybody has signed in through it'
    else
        fail 'dashboard: activation succeeded before anybody signed in through the binding'
        return 1
    fi

    dash "${ACCESS}/bindings/${oidc}/test-login"
    [ "$(status)" = 302 ] || { fail "dashboard: starting the test login answered $(status)"; return 1; }
    test_login_at_keycloak 'dashboard' "$(location)" || return 1
    case "$(location)" in
        *"${ACCESS}?status=binding-test-login-passed") pass 'dashboard: the provider returns the operator to the Access screen' ;;
        *) fail "dashboard: the test login returned to $(location), not the Access screen" ;;
    esac

    dash_step 'dashboard: and now the binding becomes active' "${ACCESS}/bindings/${oidc}" '_method=PATCH&state=active' || return 1

    stranger_sees 'dashboard: an active binding alone grants nothing' "$host" 404

    dash_step 'dashboard: a policy is written' "${ACCESS}/policy" || return 1
    dash_step 'dashboard: a rule admits the binding' "${ACCESS}/policy/rules" \
        "label=$(urlencode 'admit acme')&effect=allow&versions=v1&requirement=$(urlencode "{\"leaf\":\"binding\",\"binding_id\":\"${oidc}\"}")" || return 1

    reader_signs_in 'dashboard: the reader signs in at Keycloak and reads' "$host"

    dash_step 'dashboard: a share-link binding is created' "${ACCESS}/bindings" 'type=shared_link&name=links&shareable=1' || return 1
    local link
    link="$(binding_named links)" || { fail 'dashboard: the share-link binding is not on the Access screen'; return 1; }
    dash_step 'dashboard: it moves to verifying' "${ACCESS}/bindings/${link}" '_method=PATCH&state=verifying' || return 1
    dash_step 'dashboard: it is probed' "${ACCESS}/bindings/${link}/probe" || return 1

    local expires
    expires="$(date -u -d '+2 days' +%Y-%m-%dT%H:%M:%SZ)"
    dash_step 'dashboard: a link for the test login is issued' "${ACCESS}/share-links" \
        "binding_id=${link}&kind=shared_link&label=$(urlencode 'test login')&expires_at=${expires}" || return 1
    access_props || return 1
    dash_step 'dashboard: the share-link binding passes its test login' "${ACCESS}/bindings/${link}/test-login" \
        "credential=$(urlencode "$(json issuedSecret.secret)")" || return 1
    dash_step 'dashboard: and becomes active' "${ACCESS}/bindings/${link}" '_method=PATCH&state=active' || return 1
    access_props || return 1
    local realm_rule
    realm_rule="$(json policy.rules.0.id)"
    dash_step 'dashboard: the realm-only rule is removed' "${ACCESS}/policy/rules/${realm_rule}" '_method=DELETE' || return 1
    dash_step 'dashboard: one rule admits the realm or a share link' "${ACCESS}/policy/rules" \
        "label=$(urlencode 'admit acme or a link')&effect=allow&versions=v1&requirement=$(urlencode "$(either_requirement "$oidc" "$link")")" || return 1

    dash_step 'dashboard: a share link is issued' "${ACCESS}/share-links" \
        "binding_id=${link}&kind=shared_link&label=$(urlencode 'for a stranger')&expires_at=${expires}" || return 1
    access_props || return 1
    local secret credential
    secret="$(json issuedSecret.secret)"
    credential="$(python3 -c 'import json,sys; p=json.load(open(sys.argv[1])); print(next(l["id"] for l in p["shareLinks"] if l["label"]=="for a stranger"))' "$WORK/props")"
    link_reads 'dashboard: a stranger with the link reads' "$host" "$secret" 200

    dash_step 'dashboard: the link is revoked' "${ACCESS}/share-links/${credential}" '_method=DELETE' || return 1
    cookie_reads "dashboard: the stranger's cookie stops working at once" "$host" 404
    link_reads 'dashboard: and the link itself is dead' "$host" "$secret" 404
}

# ================================================================ run

printf '\nSPEC 17 Phase 42 — the access walk, three ways, against Keycloak\n'
printf 'edge=%s keycloak=%s organisation=%s\n' "$EDGE" "$KC_HOST_PORT" "$ORG"

[ -f "$CA" ] || { printf 'verify-access-walk: FAIL no certificate at %s\n' "$CA" >&2; exit 1; }

walk_dashboard || true
walk_api || true
walk_cli || true

printf '\n  %d passed, %d failed\n\n' "$PASSES" "$FAILURES"

[ "$FAILURES" -eq 0 ] || exit 1
