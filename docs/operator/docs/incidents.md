# Incident runbooks

What to do during the two incidents that behave unlike anything else: a flood
of requests your cache cannot absorb, and certificates that have stopped being
issued. The rest of this guide explains how DocUp works. These runbooks say what
to do, step by step, when you are woken in the night.

Both assume Prometheus is scraping DocUp's metrics, as
[Monitoring](monitoring.md) describes. Without the metrics you are guessing, and
the first step in each runbook is a measurement.

---

## 🛑 A flood DocUp cannot cache its way out of

### The pattern, and why it is the one that matters

DocUp serves published pages from the edge, from files that never change, with
long public cache lifetimes. So your CDN or reverse proxy absorbs a flood of
requests for **published pages**, and it never reaches PHP. That needs no
runbook.

The attack that hurts is aimed at **what cannot be cached**. Three kinds of
request do real work every time:

| Request | Why it is uncached | What each one costs |
|---|---|---|
| **404** | An absence is cached for 60 seconds, and each *different* missing path is a different cache entry | One pass over the routing table |
| **302** | A redirect is worked out from the project's redirect rules for the requested path | One pass over the routing table, then the redirect rules |
| **search** | Each query is different, and its results depend on who asks | One search engine request, then ranking |

🛑 So the sign is **not** a traffic graph going up. It is traffic going up
together with `docup_not_found_total` and search volume, while your cache hit
rate does **not** fall, because those requests were never cacheable. A crawler
hammering one real page looks worse on a bandwidth graph, and costs you nothing.

### 1. Confirm it is this, in two queries

```promql
rate(docup_not_found_total[5m])
```

```promql
histogram_quantile(0.95, rate(docup_resolution_duration_seconds_bucket[5m]))
```

A rising 404 rate, with the time to resolve a request climbing behind it, is the
pattern. A rising 404 rate with **flat** resolution time is a broken link
somewhere public: annoying, but not an incident.

Then see who DocUp is already holding off:

```promql
rate(docup_penalty_box_trips_total[5m])
```

DocUp's own penalty box is a second line of defence, not your perimeter. It
allows **60 requests a minute** from each source, then holds the source off for
60 seconds, doubling each time up to an hour. It remembers a source for 24
hours. A source is one IPv4 address, or one IPv6 /64: an ordinary IPv6
connection gets a whole /64, so counting single addresses would let one
machine change address for every request. DocUp's other per-address limits,
such as sign-in and password reset, count the same way.

- **Trips rising**: the penalty box is doing its job.
- **Trips rising and the time to resolve still climbing**: the flood comes from
  more sources than a per-source limit can reach, and you need the edge.

### 2. Know which address you are rate-limiting

🛑 **Get this wrong, and you block your own load balancer, or nobody at all.**
DocUp works out each client's address from `DOCUP_TRUSTED_PROXIES`, which takes
one of two forms:

| `DOCUP_TRUSTED_PROXIES` | Trusts | `X-Forwarded-For` |
|---|---|---|
| empty (the default) | nothing | **Ignored**: the client's address is the connection's own |
| addresses and CIDR ranges, separated by commas | exactly those | Used, through those hops only |

🛑 `*`, `private` and a `/0` range are **refused when DocUp starts**. With the
shipped Caddy set-up, the application is itself the edge and its ports are
published. A wildcard would trust the client, and let anyone choose their own
address.

DocUp reads only `X-Forwarded-For`, `X-Forwarded-Proto` and `X-Forwarded-Port`.
`CF-Connecting-IP`, `True-Client-IP`, `X-Real-IP` and the rest are **not trusted
in any configuration**. If your CDN sends one of those, have it set
`X-Forwarded-For` instead.

🛑 If the setting is empty and you are behind a proxy, every request seems to
come from the proxy. Per-source limits then put the whole internet in one bucket,
and the penalty box holds off *everybody* the moment it trips. Fix this first,
by naming the proxy's own address or CIDR range.

### 3. Push the defence to the edge, in this order

A per-source limit in PHP still costs a PHP worker for each request. Each step
below stops requests further out than the last:

1. **Rate-limit uncached requests at the CDN or proxy**, not all requests. Every
   CDN can match "requests that missed the cache" or "requests answered with a
   404". That one rule removes the pressure without touching a single reader of
   a published page.
2. **Cache 404 answers for longer at the edge, for now.** DocUp sends
   `Cache-Control: max-age=15, public`, with a 60-second CDN lifetime, for a
   missing page. Raising the edge lifetime to a few minutes during an incident
   keeps the flood off DocUp. The cost: a page published during that time
   stays a 404 at the CDN until its cached 404 runs out, because the CDN keys
   on the address alone. Lower the lifetime again afterwards.
3. **Refuse `/_/search` at the CDN or proxy for the duration**, if the flood is
   searches. DocUp has no setting for this. Search is the one place where a
   single request can be made expensive by what it contains. Readers lose a
   feature, but nobody loses a document.
4. **Block the sources**, if there are few of them. Read the addresses from
   your edge, CDN or proxy access logs. The penalty box remembers sources for
   24 hours, but only as salted hashes, so it cannot tell you an address.

**Slow uploads need nothing from you.** A client can hold a connection open by
sending a request body a byte at a time. DocUp reads a body before it gives the
request to PHP, so such a client costs a connection and no more. Archives, theme
files and webhooks over 1 MB are the exception, and have threads of their own:
slow ones can hold up another large upload, and nothing else. If readers get
`503` with "maximum request handling time exceeded", every PHP thread was busy for
ten seconds: the flood is of ordinary requests, and the steps above are for it.
`DOCUP_EDGE_MAX_THREADS` in `.env` is how many run at once, 64 unless you set it.
Each needs memory, and one of the database's 151 connections.

### 4. What not to do

- 🛑 **Do not put the documentation behind a challenge page or a bot check.** It
  also challenges every search engine crawler, which quietly drops your
  documentation from search results. It also breaks everything that reads
  `llms.txt`, and every API client. If you must, challenge **search and the
  dashboard** only.
- 🛑 **Do not turn on maintenance mode.** It takes the dashboard down and keeps
  documentation serving, the opposite of what this incident needs: the
  documentation is what is under load.
- **Do not raise the penalty box's allowance to stop the trips.** The trips are
  the signal, and silencing them loses the only per-source view you have.

### 5. Afterwards

Read the 404 paths. A flood of uncached 404 requests is often not an attack at
all. It may be a Read the Docs import that brought in redirects to addresses
nobody serves, or a renamed version that every bookmark now misses. One
redirect fixes either, and the flood stops.

---

## 🛑 Certificates have stopped issuing

### Three causes, each with a different fix

A hostname that cannot get a certificate is in one of three states, and telling
them apart is this whole runbook. A wrong guess spends the installation's
issuance budget, which turns a problem with one hostname into a problem with all
of them.

```bash
docker compose exec app php artisan docup:doctor
```

```bash
docker compose exec app php artisan docup:tls:probe
```

`docup:tls:probe` connects to every serving domain, and records what it found:
`tls_not_after`, `tls_issuer` and `tls_probe_error`. Run it first. A host that
is *already* serving a valid certificate is not the one with the problem,
however loudly the issuance log complains about it.

| State | What you see | What to do |
|---|---|---|
| **The breaker is open** | `issuance_blocked_until` is in the future for that host | Wait, or fix the cause first, as step 2 describes |
| **The budget is spent** | Issuance paused for that registrable domain, with an expected time | Stop retrying, as step 3 describes |
| **The authority refuses** | Attempts recorded with `outcome=failed` and a reason | Act on the reason: it is almost never DocUp |

### 1. Is it one host, or the whole installation?

```promql
rate(docup_certificate_issuance_attempts_total{outcome="failed"}[1h])
```

Then split it by source:

```promql
sum by (source) (rate(docup_certificate_issuance_attempts_total[1h]))
```

One host failing is a DNS or CAA problem at that host. Every host failing at
once is the budget, the ACME account, or the certificate authority.

### 2. The per-host circuit breaker

Each hostname has its own **circuit breaker**, which waits longer after each
failure. Understand why before you try to get round it: **retrying never makes
a hostname that cannot be validated start to validate**. Each retry spends from
a budget the whole installation shares, so the breaker makes a permanently
broken hostname cost nothing.

🛑 So an open breaker is almost never the problem. It is the sign of a cause
that is still there. Clearing it without fixing the cause spends your budget,
and opens the breaker again for longer. Find the cause in the attempts first.

The usual causes, most common first:

1. **The DNS wildcard is missing.** `docup:doctor` checks it first for a reason:
   without `*.docs.example.com`, nothing under the documentation apex resolves,
   and no challenge can be answered. See [The DNS
   wildcard](installing.md#the-dns-wildcard).
2. **A CAA record forbids your certificate authority.** A `CAA` record that
   names only another authority refuses yours, with a message that reads like a
   DocUp failure. Check the **registrable** domain, not only the hostname.
3. **The hostname does not point here.** DocUp does not ask for a certificate
   for a hostname that does not resolve to this installation. That is correct:
   issuing for a name someone else serves is how a certificate ends up
   protecting their traffic.
4. **The ACME account key cannot be read.** If `APP_KEY` changed without the old
   key in `APP_PREVIOUS_KEYS`, the account key cannot be decrypted. Then
   **every** issuance fails at once, with no DNS problem anywhere. This looks
   like an outage, and is a key problem: see [Keys, escrow and
   rotation](keys.md).

### 3. The budget, and why you must stop retrying

DocUp paces issuance with a budget for each registrable domain: **50 permits**,
refilling one every 202 minutes, with a warning when fewer than 10 remain. The
figures come from the public certificate authorities' rate limits. The budget
stops a large batch of new domains from using up those limits and locking out
*renewals*, which would take a working installation offline one certificate at
a time.

🛑 **A retry loop during an incident is how a certificate problem becomes an
outage.** Renewals and new certificates draw on the same budget. Spend it on a
hostname that was never going to validate, and the next renewal that falls due
fails, then the one after it. Stop the loop, fix the cause, then let the pacing
do its work.

If the budget is already spent, there is nothing to do but wait, and the time
DocUp gives is accurate. Existing certificates keep serving: a spent budget
blocks *issuing* certificates, not using them.

### 4. Serve now, fix later

If a hostname must serve HTTPS before you can fix the cause, two ways need no
certificate to be issued:

- **Bring your own certificate.** Upload the certificate and its key. DocUp
  serves them straight away, with no ACME, no budget and no DNS check.
- **Passthrough**, if something in front of DocUp already handles HTTPS for that
  hostname. 🛑 DocUp refuses passthrough for any project that is not public, and
  you cannot change that: DocUp cannot control access on a connection it does
  not handle itself.

[Domains and certificates](tls.md#3-you-bring-the-certificate) describes the
first, and [one custom domain's HTTPS ends in front of
DocUp](tls.md#one-custom-domains-https-ends-in-front-of-docup) the second,
with the command that sets it.
Neither is a workaround.

### 5. Afterwards

Run `docup:tls:probe` again, and read `tls_issuer` for each host, rather than
trusting your memory of the incident. A host serving a certificate from a
**different issuer** from DocUp's means something in front of DocUp is handling
HTTPS. Find out what before the next renewal, because DocUp's renewed
certificate will not be the one readers see.

## Next steps

- [Monitoring](monitoring.md): the metrics and alerts these runbooks rely on.
- [Domains and certificates](tls.md): how certificates are issued, and the
  issuance budget.
- [Running DocUp](operations.md#maintenance-mode): maintenance mode, which a
  flood does not need.
