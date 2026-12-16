# Incident runbooks

Two incidents have runbooks because two incidents are **shaped unlike anything
else**: a flood that your cache cannot absorb, and certificates that have
stopped issuing. Everything else in this guide tells you how DocUp works; these
two pages tell you what to do at 3am.

Both assume you have the Prometheus endpoint scraped — see
[Running it](operations.md). Without it you are guessing, and the first action
in each runbook is a measurement.

---

## 🛑 A flood DocUp cannot cache its way out of

### The pattern, and why it is the one that matters

DocUp serves documentation from the edge, from immutable artifact files, with
long public cache lifetimes. A flood of requests for **published pages** is
therefore absorbed by your CDN or your reverse proxy and never reaches PHP;
that is the architecture working and it needs no runbook.

The attack that hurts is the one aimed at **what cannot be cached**. Three
request shapes do real work per request, every request:

| Shape | Why it is uncached | What it costs per request |
|---|---|---|
| **404** | an absence is cached for 60 seconds, and a *different* missing path is a different cache key | one resolver pass over the routing snapshot |
| **302** | a redirect is computed from the project's redirect table against the requested path | one resolver pass plus a redirect-table walk |
| **search** | a query is a query; `Vary` and the result set make it per-request by nature | one engine round trip and a relevance pass |

🛑 So the signature is **not** a traffic graph going up. It is traffic going up
while `docup_not_found_total` and search volume go up with it and your cache hit
rate does **not** fall — because the requests never qualified for the cache in
the first place. A crawler hammering one real page looks worse on a bandwidth
graph and costs you nothing.

### 1. Confirm it is this, in two queries

```promql
rate(docup_not_found_total[5m])
```

```promql
histogram_quantile(0.95, rate(docup_resolution_duration_seconds_bucket[5m]))
```

A rising 404 rate with resolution latency climbing behind it is the pattern.
A rising 404 rate with **flat** resolution latency is a broken link somewhere
public — annoying, not an incident.

Then look at who is being held off already:

```promql
rate(docup_penalty_box_trips_total[5m])
```

DocUp's own §8.12.21 penalty box is a defence in depth, not your perimeter: it
allows **60 requests a minute** per source before holding that source off for
60 seconds, then doubling to a ceiling of an hour, and it remembers a source
for 24 hours. A trips rate that is rising means it is doing its job. A trips
rate that is rising *and* latency still climbing means the flood is spread
across more sources than per-source limiting can reach, and you need the edge.

### 2. Know which address you are rate-limiting

🛑 **Get this wrong and you will block your own load balancer, or nobody at
all.** DocUp derives the client address from `DOCUP_TRUSTED_PROXIES`, which takes one
of two forms:

| `DOCUP_TRUSTED_PROXIES` | Trusts | `X-Forwarded-For` |
|---|---|---|
| empty (the default) | nothing | **ignored**; the client address is the direct peer |
| addresses and CIDRs, comma-separated | exactly those | used, through those hops only |

🛑 `*`, `private` and a `/0` are **refused at boot** (§8.9.5). In the shipped
Caddy topology the application is itself the edge and its ports are published,
so a wildcard would trust the client and let anyone choose their own address.

Only `X-Forwarded-For`, `X-Forwarded-Proto` and `X-Forwarded-Port` are ever
read. `CF-Connecting-IP`, `True-Client-IP`, `X-Real-IP` and the rest are **not
trusted in any configuration** — if your CDN sends one of those, have it
rewrite `X-Forwarded-For` instead.

🛑 If this is empty and you are behind a proxy, every request appears to come
from the proxy, so per-source limiting groups the whole internet into one
bucket and the penalty box holds off *everybody* the moment it trips. Fix this
before you tune anything else, by naming the proxy's own address or CIDR.

### 3. Push the defence to the edge, in this order

Per-source limits in PHP still cost you a PHP worker per request. The point of
the order below is to stop requests further out at each step.

1. **Rate-limit uncached requests at the CDN or proxy**, not all requests. Every
   CDN can express "requests that missed the cache" or "requests whose response
   was 404". That one rule removes the pressure without touching a single
   reader of a published page.
2. **Cache 404s harder at the edge, briefly.** DocUp sends
   `Cache-Control: max-age=15, public` with a 60-second CDN lifetime on an
   absence. Raising the edge lifetime to a few minutes during an incident is
   safe: a path that does not exist does not start existing, and a publish
   bumps the routing epoch so a real page appearing is not held back by it.
3. **Refuse `/_/search` at the CDN or proxy for the duration** if the flood is
   search-shaped. DocUp has no switch for it. The search endpoint is the one
   surface where a single request can be made expensive by its *content*.
   Readers lose a feature; nobody loses a document.
4. **Block the sources** if they are concentrated. The penalty box's own
   24-hour memory means you can read the offenders out of it rather than
   guessing from logs.

### 4. What not to do

- 🛑 **Do not put the documentation hosts behind a challenge page or a bot
  check.** It will also challenge every crawler, which silently de-indexes the
  documentation you are hosting, and it will break every `llms.txt` consumer
  and every API client. If you must, challenge **search and the dashboard**
  only.
- 🛑 **Do not turn on maintenance mode.** It takes the dashboard down and leaves
  documentation serving, which is the opposite of what this incident needs —
  the documentation is what is under load.
- **Do not raise the penalty box's free allowance to stop the trips.** The
  trips are the signal. Silencing them loses the only per-source view you have.

### 5. Afterwards

Read the 404 paths. An uncached-404 flood is often not malicious at all: a
Read the Docs import that brought in redirects for URLs nobody serves, or a
renamed version slug that every bookmark in the world now misses. Those are
fixed with a redirect, once, and the flood stops.

---

## 🛑 Certificates have stopped issuing

### The three reasons, and they need different actions

A hostname that will not get a certificate is in one of three states, and
telling them apart is the whole of this runbook. Guessing wrong costs you the
installation's hourly issuance budget, which is the thing that turns a
one-hostname problem into an everything problem.

```
docker compose exec app php artisan docup:doctor
```

```
docker compose exec app php artisan docup:tls:probe
```

The prober handshakes with every serving domain and records what it found on
the domain row: `tls_not_after`, `tls_issuer` and `tls_probe_error`. Run it
first — a host that is *already* serving a valid certificate is not the host
with the problem, however loudly the issuance log complains about it.

| State | What you will see | What to do |
|---|---|---|
| **the breaker is open** | `issuance_blocked_until` is in the future for that host | wait, or fix the cause first — see below |
| **the budget is spent** | issuance paused for that registrable domain, with an ETA | stop retrying — see step 3 |
| **the authority refuses** | attempts recorded with `outcome=failed` and a reason | act on the reason; it is almost never DocUp |

### 1. Is it this host, or the installation?

```promql
rate(docup_certificate_issuance_attempts_total{outcome="failed"}[1h])
```

Then split it by source:

```promql
sum by (source) (rate(docup_certificate_issuance_attempts_total[1h]))
```

One host failing is a DNS or a CAA problem at that host. Every host failing at
once is the budget, the ACME account, or the authority.

### 2. The per-host circuit breaker

Each hostname has its own breaker with exponential backoff, recorded on the
domain row. It exists for a specific reason worth understanding before you try
to defeat it: **a hostname that cannot be validated will never become
validatable by being retried**, and each retry spends from an installation-wide
budget. The breaker makes a permanently-broken hostname cost nothing.

🛑 So an open breaker is almost never the problem. It is the symptom of a cause
that is still present, and clearing it without fixing the cause spends your
budget and re-opens it wider. Find the cause in the attempts table first.

The usual causes, in the order they occur in practice:

1. **The DNS wildcard is missing.** `docup:doctor` checks this first for a
   reason — without `*.docs.example.com`, nothing under the apex resolves and
   no challenge can be answered. See
   [The DNS wildcard](installing.md#the-dns-wildcard).
2. **A CAA record forbids your authority.** A `CAA` record on the registrable
   domain that names only another CA refuses yours, at the protocol level,
   with a message that reads like a DocUp failure. Check the **registrable**
   domain, not the hostname.
3. **The hostname does not point here.** DocUp refuses to ask for a
   certificate for a hostname that does not resolve to this installation, and
   that refusal is correct: issuing for a name somebody else serves is how a
   certificate ends up protecting their traffic.
4. **The ACME account key is unreadable.** If `APP_KEY` changed without
   `APP_PREVIOUS_KEYS` carrying the old one, the account key cannot be
   decrypted and **every** issuance fails at once, with no DNS problem
   anywhere. This is the case that looks like an outage and is a key problem —
   see [Keys](keys.md).

### 3. The budget, and why you must stop retrying

Issuance is paced by a token bucket per registrable domain: **50 permits**,
refilling one every 202 minutes, warning when fewer than 10 remain. The figures
come from the public CA rate limits; the bucket exists so a bulk onboarding
does not exhaust them and lock out *renewals*, which is the failure that takes
a working installation offline a certificate at a time.

🛑 **A retry loop during an incident is how a certificate problem becomes an
outage.** Renewals and new issuance draw on the same budget. If you spend it on
a hostname that was never going to validate, the next renewal that comes due
fails, and then the one after it. Stop the loop, fix the cause, then let the
pacing do its work.

If the budget is already spent: there is nothing to do but wait, and the ETA
DocUp reports is the real one. Existing certificates keep serving — a spent
budget blocks *issuance*, not the handshake.

### 4. Serve now, fix after

If a hostname must serve TLS before the cause can be fixed, two paths need no
issuance at all:

- **Bring your own certificate.** Upload the PEM; DocUp serves it from the
  database at handshake time. No ACME, no budget, no DNS.
- **Passthrough**, if something in front of DocUp already terminates TLS for
  that hostname. 🛑 Refused for any project that is not public, and that refusal
  is not configurable: DocUp cannot enforce access on a connection it does not
  terminate.

Both are described in
[TLS and certificates](tls.md#3-you-bring-the-certificate), and neither is a
workaround.

### 5. Afterwards

Run `docup:tls:probe` again and read `tls_issuer` across your hosts rather
than trusting your memory of the incident. A host serving a certificate from a
**different issuer** than DocUp issued is a topology surprise — something in
front is terminating TLS — and it is worth understanding before the next
renewal, because DocUp's renewal will not be the thing readers are using.
