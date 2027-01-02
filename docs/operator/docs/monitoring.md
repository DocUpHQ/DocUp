# Monitoring

Watch a DocUp installation with Prometheus metrics, its logs, and the request
identifier that joins them. This page covers turning on metrics and what to
alert on, where each kind of log goes, how to follow one request through DocUp,
and DocUp's measured performance.

## Turn on metrics

DocUp publishes Prometheus metrics at `/metrics`, on the dashboard's host, at
the root: not under `/_/`, and never on a documentation host.

🛑 **`/metrics` is off until you set a token**, and until then it answers 404.
Prometheus then reports the target as down, which looks exactly like DocUp being
down, so `docup:doctor` reminds you until you set one.

1. Make a token:

    ```bash
    openssl rand -base64 32
    ```

2. Set it in `.env`, then run `docker compose up -d`:

    ```dotenv
    DOCUP_METRICS_TOKEN=YOUR_METRICS_TOKEN
    ```

3. Give Prometheus the same token:

    ```yaml
    scrape_configs:
      - job_name: docup
        scheme: https
        authorization:
          type: Bearer
          credentials: YOUR_METRICS_TOKEN
        static_configs:
          - targets: ['docs-admin.example.com']
    ```

The token is an operator's secret, like `APP_KEY` and `DOCUP_AUDIT_KEY`, and
`docup:backup` accounts for it. It is not a credential for one tenant: there is
one, it is yours, and anyone who holds it can see which of your organisations
have builds waiting.

🛑 `/metrics` keeps answering while maintenance mode has the dashboard down. That
is deliberate: losing the graphs during maintenance would lose them for exactly
the period you will want to look at later.

## The metrics

| Metric | Type | What it answers |
|---|---|---|
| `docup_resolution_duration_seconds` | Histogram | How long working out a page's address takes. Budget: under 15 ms for 95% of requests. |
| `docup_authorisation_duration_seconds` | Histogram | How long one access decision takes. Budget: under 10 ms for 95% of requests. |
| `docup_publish_lag_seconds` | Gauge | How old the oldest build is that succeeded without being published to readers, and that no later build of the same version has replaced. |
| `docup_queue_wait_seconds` | Gauge | How long the oldest waiting build has waited, by organisation. |
| `docup_build_duration_seconds` | Histogram | How long builds take, by kind of failure (`none` when they succeed). |
| `docup_certificate_issuance_attempts_total` | Counter | Attempts to obtain a certificate, by source and result. |
| `docup_search_index_lagging_projects` | Gauge | Projects whose search is switched **off** because their index is older than their access rules. |
| `docup_not_found_total` | Counter | 404 pages served on a documentation host. |
| `docup_penalty_box_trips_total` | Counter | Sources that were held off for making too many requests. |
| `docup_mcp_requests_total` | Counter | Requests from AI agents, by method, tool and outcome. |
| `docup_mcp_request_duration_seconds` | Histogram | How long an AI agent's request takes, by the tool it used. Budget for reading a page: under 50 ms for 95% of requests. |
| `docup_oauth_tokens_total` | Counter | Tokens AI applications asked for, by kind, and whether each was issued or refused. |
| `docup_limiter_hits_total` | Counter | Requests refused with a 429, by the limit they went over. |

Two more describe the metrics endpoint itself. A non-zero
`docup_metrics_collection_errors` explains why a series is missing from a
scrape. A rising `docup_metrics_collection_duration_seconds` means a query behind
one metric has stopped being cheap.

And one counts failures DocUp is designed to survive:
`docup_swallowed_errors_total{site="…"}`. Recording an access decision, storing
the containment check's result and adding a comment to a pull request are each
allowed to fail without failing the request around them. Each failure is counted
here, by the `site` that caught it, and logged once a minute as
`a fail-open path swallowed an error`. Every site publishes a zero until its
first failure, so `increase()` sees the first one.

`docup_search_busy_total` counts searches answered busy because every place
for one was taken. It too publishes a zero before the first.

### Work out percentiles

There is no metric called `p95`. The histograms publish buckets, and you choose
the time range:

```promql
histogram_quantile(0.95, sum(rate(docup_resolution_duration_seconds_bucket[5m])) by (le))
```

The budgets are bucket boundaries exactly, so "what share is within budget"
needs no estimate:

```promql
sum(rate(docup_resolution_duration_seconds_bucket{le="0.015"}[5m]))
  / sum(rate(docup_resolution_duration_seconds_count[5m]))
```

The same pattern gives the share of certificate attempts that succeed:

```promql
sum(rate(docup_certificate_issuance_attempts_total{outcome="issued"}[1h]))
  / sum(rate(docup_certificate_issuance_attempts_total[1h]))
```

### What to alert on

These are worth an alert, roughly in order of how likely they are to matter:

- **`docup_search_index_lagging_projects > 0` for over an hour.** Search is
  **off** for those projects, not out of date, and stays off until a reindex.
- **`docup_publish_lag_seconds > 1800`.** Something was built, and readers are
  not getting it.
- **`docup_queue_wait_seconds > 600`.** Builds are waiting and not starting.
- **`rate(docup_penalty_box_trips_total[5m])` rising.** Sources are being held
  off. Read it beside `docup_not_found_total` and the [runbook for a
  flood](incidents.md#a-flood-docup-cannot-cache-its-way-out-of).
- **`rate(docup_certificate_issuance_attempts_total{outcome="failed"}[1h]) > 0`.**
  Read the [certificate runbook](incidents.md#certificates-have-stopped-issuing)
  before the budget is spent.
- **`increase(docup_limiter_hits_total{limiter="mcp_client"}[15m]) > 0`.** One
  AI application reached its limit for a whole organisation, so everybody there
  who uses it is being refused. `docup:limits` shows the limits and changes one
  organisation's.
- **`rate(docup_search_busy_total[15m]) > 0`, for an hour.** Readers are
  being told search is busy, because the default engine was already running
  as many searches as `DOCUP_SEARCH_CONCURRENCY` allows. A burst now and then
  is normal; a rate that stays up means the limit is too low for your readers.
  [Search](search.md#how-many-searches-run-at-once) says what raising the
  limit costs. The log line `Searches are being answered busy` says the same,
  at most once a minute.
- **`increase(docup_swallowed_errors_total[15m]) > 0`.** Something that must not
  fail a request did fail, and DocUp kept serving. `site="access_decision_log"`
  means refusals are not being recorded, and the log line beside it says why.

🛑 **`docup_queue_wait_seconds` has no series for an idle organisation**, to
save you storage. So alert on a comparison, such as
`docup_queue_wait_seconds > 600`, not on the series existing.

🛑 **A counter that has never moved publishes no sample.** `rate()` handles a
series that appears for the first time, so this matters only if you alert on
`absent()`.

### What metrics cost

The two duration histograms are added up during a request and written after the
response is sent, so they do not slow down what they measure. The gauges are
read from MySQL when Prometheus scrapes, in four small queries that take about a
millisecond together, so they cannot drift, and they survive Valkey being
cleared.

🛑 Counters are kept in Valkey with no expiry, because a Prometheus counter must
never go down. With an `allkeys-*` eviction policy, Valkey can discard them when
memory is short: `rate()` reads the drop as a restart and reports zero for a busy
minute, and nothing reports an error. Use `noeviction` or a `volatile-*` policy.
`docup:doctor` checks it.

## What gets logged, and where it goes

DocUp writes to five stores, for five reasons, and keeps each for a different
time. 🛑 They are separate on purpose. The store you must be able to trust is
the one the application cannot overwrite, and that holds only if it is not in
the same place as the one that fills up.

| Store | What it holds | Where | Who can read it | Kept for |
|---|---|---|---|---|
| **Application log** | One line of JSON per entry, with the request identifier | Standard error, and a daily file in the `storage` volume (`/app/storage/logs/laravel-<date>.log` in the containers; read it with `docker compose exec app tail -f storage/logs/laravel-$(date -u +%F).log`), through `stack` → `daily,stderr` | Whoever can read the containers' logs or the volume | The volume's copy: 90 days (`DOCUP_LOG_RETENTION_DAYS`), by daily rotation. The standard-error copy: whatever your container log driver keeps. |
| **Audit log** | Every administrative and security action, chained by hashes | `audit_events`, append-only in the database | Installation administrators | 400 days (`DOCUP_AUDIT_RETENTION_DAYS`), never below 365 |
| **Decision log** | Every refusal, challenge and emergency read, each on its own, with an emergency read naming the window that let it in; allowed requests counted | `access_decisions` | Installation administrators | 90 days (`DOCUP_ACCESS_DECISION_RETENTION_DAYS`) |
| **Security event log** | A named attack, with the source's full address: a redeemed OIDC or SAML sign-in presented again, and a SAML response with a wrapped signature, an entity declaration or a comment in a value | `security_events` | Whoever can query the database: no screen shows it | 7 days (`DOCUP_SECURITY_EVENT_RETENTION_DAYS`), at most 30 |
| **Build log** | One project's build output, with secrets removed as it is written | `build_steps` | Anyone who can read that project | 90 days (`DOCUP_BUILD_LOG_RETENTION_DAYS`) |

This table shows the shape. For the periods in force right now, run
`docup:retention:report`, which lists all 26 retention classes, as [Storage,
quotas and retention](storage.md#retention) describes.

### Log format

Every log is **one line of JSON** with the same keys, whatever
`DOCUP_LOG_FORMAT` says: an unrecognised value still gives JSON, rather than
something a log collector cannot read. Every entry carries the request's
identifier, as does every response (`X-Request-Id`). A build carries the
identifier of the request that started it, so you can follow a timeline from
the web request into the build.

🛑 **The redactor runs last.** DocUp removes a registered secret in every form
it could take: raw, URL-encoded or base64. The redactor is the final step on
every log channel, so nothing added afterwards can bring back what it removed.
A test checks that every channel has the redactor, and that it is last.

While you read the log file by hand during a first install,
`DOCUP_LOG_FORMAT=text` makes it easier to read. It changes the format and
nothing else: the identifier is still there.

```json
{"message":"provider refused","context":{"token":"[redacted]"},"level":400,
 "level_name":"ERROR","channel":"production","datetime":"2026-12-08T22:45:46+00:00",
 "extra":{"request_id":"56a7ecb3b68ab52b2179d23f5aee68f4"}}
```

### DocUp does not ship logs anywhere

DocUp does not ship logs anywhere. It writes to standard error, where every
container log driver already looks, and choosing a log collector is your
decision. A built-in shipper would be another service with its own credentials,
its own network access and its own ways to fail.

So either set up a collector, or accept that the application log
lives and dies with the host. If you use Sentry, DocUp can also send each
unhandled error there: see [Report errors to Sentry](error-reporting.md). Three of the five stores are in the database, so
your backups already hold them. The application log is not, and `docup:backup`
does not collect it.

🛑 The one thing that cannot wait for a collector is handled inside DocUp:
proving that nobody rewrote the audit log. `audit:verify` and `docup:doctor`
both check it, as [The audit log](audit.md) describes.

### What is never in a log

Credentials, in every encoding DocUp knows of, and the shapes it recognises
without being told: provider tokens, PEM blocks, `Authorization` headers and
credentials inside an address. Redaction runs **last**.

🛑 Stack traces are kept, and the **values** passed to each function are not.
PHP records them when `zend.exception_ignore_args` is off, so a failure near the
credential store would otherwise write a provider token into your log. DocUp
rebuilds each trace from the file, line, class and function, with at most 32
frames.

## Follow one request through DocUp

The request identifier is 32 hexadecimal characters, made for each request, and
it appears in these places for the same piece of work:

| Where | How you see it |
|---|---|
| The response | The `X-Request-Id` header |
| The application log | `extra.request_id`, on every entry |
| A build request | `build_requests.request_id` |
| A build log | A `request <id>` line, the second line of every build |
| A reader's refusal | `access_decisions.request_id`, on every refusal and challenge |
| An emergency read | `access_decisions.request_id`, with `break_glass_grant_id` naming the window that let it in |

So a reader who quotes the header from a failing page gives you something to
search for. A failed build can be traced back to the webhook or the person who
started it:

```sql
-- Which build did one request cause?
SELECT id_text, `trigger`, state, outcome_identifier, HEX(build_id)
FROM   build_requests
WHERE  request_id = '56a7ecb3b68ab52b2179d23f5aee68f4';
```

That column has no index, on purpose: you search your log collector by
identifier, where it is on every line, and this query is the rare case.

A reader who was refused can quote the identifier too, and it finds the decision
that refused them: the rule, the policy generation, and the sign-in method they
came through:

```sql
-- Why was this reader refused? Name the day: the table is partitioned by it.
SELECT outcome, reason_code, HEX(rule_id), policy_generation, HEX(binding_id), user_agent_family
FROM   access_decisions
WHERE  decided_on = '2026-12-08'
AND    request_id = '56a7ecb3b68ab52b2179d23f5aee68f4';
```

Only refusals and challenges carry an identifier. Allowed requests are counted,
one row per session, version, hour and surface, so a row stands for many
requests and names none. The row keeps the client's address only as `ip_hash`,
made with the day's analytics salt. One source's refusals match each other that
day. Once the salt is destroyed overnight, nothing matches them again.

🛑 **Most documentation responses carry no identifier, on purpose.** A public
page can be cached, and a shared cache keeps the headers with the page, so one
reader's identifier would be shown to every later reader of that address. The
responses that do carry one are the ones worth following: anything private, the
dashboard and the API.

### Your CDN's own identifier

If a request arrives with an `X-Request-Id` header, DocUp records it beside its
own, as `upstream_request_id`, and **never** uses it as its own.

🛑 That is a security boundary. Every documentation host is public, so anyone can
send that header. A caller who could choose the identifier could collide with
another tenant's on purpose, or make their own traffic impossible to find. So
DocUp **drops** a value that is not 1 to 64 letters, digits, `.`, `_` or `-`.
It does not clean the value, because a cleaned value would match nothing in your
CDN's logs.

## Performance, as measured

DocUp has twelve performance budgets. Two CI jobs measure eleven of them on every run. The twelfth, the search indexer's peak memory, is limited and declared for each search engine, as [Search](search.md) describes.

| Budget | Limit | Measured by | Last recorded |
|---|---|---|--:|
| `resolution` | p95 < 15 ms | `docup:perf:measure` | p95 2.06 ms |
| `authorisation` | p95 < 10 ms | `docup:perf:measure` | p95 0.49 ms |
| `search` | p95 < 200 ms | `docup:perf:measure` | p95 101 ms |
| `search_common` | p95 < 5000 ms | `docup:perf:measure` | p95 1335 ms |
| `manifest` | p99 < 1 ms | `docup:perf:measure` | p99 0.10 ms |
| `permission` | p99 < 5 ms | `docup:perf:measure` | p99 0.10 ms |
| `mcp_search` | p95 < 500 ms | `docup:perf:measure` | p95 363 ms |
| `mcp_search_common` | p95 < 5020 ms | `docup:perf:measure` | p95 4631 ms |
| `mcp_fetch` | p95 < 50 ms | `docup:perf:measure` | p95 25.1 ms |
| `mcp_token` | p95 < 3 ms | `docup:perf:measure` | p95 1.23 ms |
| Sending large files | PHP memory stays flat | `deploy/verify-edge.sh` | 500 MB under a 128M limit, `Range` exact |

The command's figures were recorded on 22 December 2026, at the commit `98fd686`. They come from a GitHub-hosted runner with four virtual processors, with [2 GB of memory for MySQL](search.md#give-mysql-enough-memory). It was seeded with 500 projects, 10,000 versions, 2,000 domains and 500,000 search sections. The runner is not reference hardware, so treat each figure as one run's.

- **Search.** `search` is a word in up to about 5% of sections: a rare one measured 55 ms, and a more common one 101 ms. Over eleven earlier runs, the common word took 68 to 101 ms ten times, and 202 ms once. `search_common` is a word in nearly every section, which took 1.3 s on the default MySQL engine, searching one project of 10,000 sections. It has its own, higher budget, so that a slowdown in either still fails the job. Meilisearch has not been measured at this scale.
- **Permission.** Each domain sampled is decided once without the cache, then timed on cache hits. Any database query during the hits voids the figure, because answering from the cache alone is half the budget.
- **AI agents.** The `mcp_` rows are measured with 50 agents connected at once, each asking something every ten seconds on average. `mcp_fetch` reads 32 KB of a long page, and `mcp_token` checks an agent's sign-in among 100,000 connections.
- **AI agents' searches.** Each search covers 25 projects, the most it can, with 44,000 sections between them. `mcp_search` is a word in up to about 5% of sections: a rare one measured 151 ms, and a more common one 363 ms. `mcp_search_common` is a word in nearly every section, asked once in every forty calls. An agent told that [search is busy](search.md#how-many-searches-run-at-once) asks again two seconds later, and its time includes the wait.
- **When agents ask more often.** With all 50 asking every three seconds, the four processors could not keep up, and searches waited for several seconds. A server with more or faster processors carries more.
- **Sending large files.** A CI job publishes a 500 MB file of random bytes on both web servers, then downloads it. The download must be whole and byte-identical, and a `Range` request must return exactly the bytes asked for. PHP's memory limit is under half the file's size throughout, so none of the file can have passed through PHP's memory.

The `perf.yml` job runs every Wednesday, and on pull requests that change serving, access or search. When a budget is exceeded, it measures again two minutes later, and fails if that is over too. It keeps each run's output for 90 days, and on a scheduled failure opens an issue labelled `performance`.

To measure your own hardware, use a database you can throw away, because the seed writes 500,000 rows:

```bash
docker compose exec app php artisan docup:perf:seed
docker compose exec app php artisan docup:perf:measure
```

`docup:perf:measure` exits with an error when any budget is over, or when one was not measured at all. A budget with no figure is a failure, not a pass.

## Next steps

- [Report errors to Sentry](error-reporting.md): an alert and a report for each
  unhandled error, with credentials and personal data removed.
- [The audit log](audit.md): prove that nobody altered it.
- [Incident runbooks](incidents.md): what to do when an alert fires.
- [Storage, quotas and retention](storage.md): how long each kind of data is
  kept.
