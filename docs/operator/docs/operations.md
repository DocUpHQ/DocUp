# Running it

## The services that must actually be running

| Service | What stops if it is not running |
|---|---|
| `worker` | builds never start; the queue grows silently |
| `scheduler` | the daily signed audit anchor and the retention purge never run |
| `runner` | builds are admitted and never execute. It is only there [with building on](installing.md#building-from-repositories) |

The scheduler is easy to forget and expensive to forget: the audit chain's
daily anchor is what makes the log verifiable after the fact, and nothing
reports its absence except `docup:doctor`.

🛑 It also carries one job nothing else can do. `docup:readers:maintain` retires
grant signing keys whose stand-down window has passed, and three of the four key
states are reached by a clock — so without the scheduler a stood-down key stays
in the published JWKS indefinitely. Nothing breaks, and the rotation you thought
you completed is not complete. See **Who may read it** for the four states.

## The build sandbox

This is about an installation with building on. 🛑 As shipped it is off, and no
repository code runs. [Building from
repositories](installing.md#building-from-repositories) says what turning it on
allows: the service that starts builds can control the whole host.

Every build runs in a container with no route to the database, no route to
another build, and egress only through an allowlisting proxy. The runner
refuses to start if the sandbox can reach the database — that check is a real
connection attempt from inside a sandbox, not a configuration read, because a
network policy that fails to apply looks exactly like one that works.

A build gets:

- a checkout performed by DocUp, with no repository code running during it,
  and the credential passed by file descriptor so it is never in an argument
  list or an environment variable;
- a fixed command template, so a repository's configuration contributes
  values and never argv;
- hard caps on time, memory, disk and log size.

🛑 **No project-scoped input reaches a build container** in the default mode:
no project environment variable, no secret, no branding value, no canonical
URL and no mount path. That is what lets three projects share one build of one
component, and it is enforced by an architecture test rather than by review.

## Backups

Back up three things, and they are independent:

1. **the database** — projects, versions, manifests, audit events, **and the
   Ed25519 grant keypair**. The manifest is the pointer; losing it loses which
   build was being served.
2. **the artifact store** — the built documentation itself. Write-once, so an
   incremental backup is cheap and a restored artifact is byte-identical.
3. **`.env`** — specifically `APP_KEY`, `APP_PREVIOUS_KEYS` and
   `DOCUP_AUDIT_KEY`. Envelope-encrypted secrets are unreadable without the
   first two; the audit chain cannot be verified without the third.

Restoring the database without the artifact store gives you a site that
resolves every URL and serves nothing. Restoring the artifact store without
the database gives you bytes nobody can find.

🛑 The grant keypair is **in** the database and sealed with `APP_KEY`, so it is
covered by (1) and (3) together and by neither alone. Losing it is not a
disaster — every reader re-signs in — but losing `APP_KEY` while keeping the
database means the installation holds a signing key it cannot open, which
`docup:doctor` reports as a failure rather than as an outage.

## Unsafe modes

Five environment flags remove a protection the rest of DocUp assumes is there.
They are all here, and nowhere else:

<!-- BEGIN GENERATED: unsafe-modes -->

| Flag | Disables / degrades | Audit event |
|---|---|---|
| `DOCUP_UNSAFE_SINGLE_ORIGIN` | Forces every project public; disables private sharing; disables tenant CSS and tenant JS; disables shared-origin mounts | `unsafe_mode.single_origin.{enabled,disabled}` |
| `DOCUP_ACKNOWLEDGE_UNSANDBOXED` | Permits runc with open egress, which production boot otherwise refuses; leaves repository code sharing this host kernel with an unrestricted network | `unsafe_mode.acknowledge_unsandboxed.{enabled,disabled}` |
| `DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES` | Permits project-scope configuration of driver types outside the allowlist | `unsafe_mode.allow_unlisted_auth_types.{enabled,disabled}` |
| `DOCUP_ALLOW_RAW_HTML_BRANDING` | Permits installation-scope raw head HTML, which is code execution | `unsafe_mode.allow_raw_html_branding.{enabled,disabled}` |
| `DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES` | Permits build images outside the digest-pinned allowlist | `unsafe_mode.allow_unverified_build_images.{enabled,disabled}` |

<!-- END GENERATED: unsafe-modes -->

Each one, when it is set, does three things whether you want them or not: it
shows a permanent banner on the dashboard saying what is now true of the
installation, it produces its own `docup:doctor` finding telling you how to
close it, and it writes an audit event when the posture changes.

```powershell
php artisan docup:unsafe:report
```

That prints the table above with this installation's state beside each row,
and it is what writes the audit event. The scheduler runs it hourly, which is
also the limit of what the audit log can honestly claim: a flag is edited in a
`.env` on a host rather than flipped through DocUp, so there is no request and
no actor to record. The event says when the posture was **observed**, not when
somebody changed it, and a flag opened and closed again inside the hour is not
recorded at all.

🛑 A value that is neither a yes nor a no is read as **closed** and fails
`doctor`. `DOCUP_ALLOW_RAW_HTML_BRANDING=no` means off, as you would expect —
but it is worth knowing that it did not always: the value reaches PHP as the
string `"no"`, and the obvious way to read it treats that as true. Write
`true`, `1`, `yes` or `on` to open a hatch, and unset it to close one.

Per-project and per-component weakening options are a different thing and are
listed under [Branding and themes](branding.md#weakening-options-in-one-place).
They are not environment flags: they are settings a project administrator can
change where the project, component or theme is edited. No screen lists them
together; that page's table does.

## Feature flags

A small registry, scoped three ways: the installation (an environment
variable), an organisation, and a project. The narrowest scope that has an
override wins, so a capability can be switched on for one tenant and off for
one of its projects.

| Flag | What it does | Scopes | Default |
|---|---|---|---|
| `telemetry` | Sends the aggregate telemetry payload | installation | off |
| `advisory_check` | Checks for DocUp security advisories | installation | off |
| `analytics` | Collects page-view rollups | installation, project | off |

Analytics is listed and **delegated**: the decision belongs to the analytics
gate and its consent hook, which were built for it, and the registry refuses to
answer for it rather than becoming a second source of truth about a privacy
setting.

Every change of an override is audited (`feature_flag.<flag>.enabled`,
`.disabled`, `.cleared`), in the same transaction as the change. Setting a flag
to the value it already has writes nothing: a flip is a change, not a save.

🛑 One invariant, and `docup:doctor` fails if it is broken: **no security
control sits behind a flag that defaults open.** Each flag declares whether it
governs a control and which of its two values leaves that control absent, and
the registry refuses to resolve a flag whose default is that value. The check
needs the declaration because "open" is not always `true` — for telemetry the
protection is that DocUp phones nobody, so the open value is `true` and the
default is `false`; for a flag that switches a protection on, open would be
`false`.

## Proving the audit log was not altered

Two commands, and the difference between them is the whole point.

`docup:audit:verify` walks each chain, recomputes every event's HMAC and checks
the daily anchors' signatures. It answers: *is this log internally consistent?*

That is a narrower question than it looks. Somebody holding the database **and**
`DOCUP_AUDIT_KEY` can rewrite an event, re-chain every hash after it, re-sign
the day's anchor with the real key, and the answer comes back clean. The
append-only triggers refuse the **application**; they do not refuse a database
administrator who can drop a trigger.

So set a second store:

```dotenv
DOCUP_AUDIT_ANCHOR_DIGEST=/var/lib/docup/audit-anchors.jsonl
```

`docup:audit:anchor` then writes each day's signed head to that file as well as
to `audit_anchors`. One short JSON line per anchor, each naming the hash of the
line before it, so a deleted line is detected from the file alone.
`docup:audit:verify` compares the two stores in both directions and reports:

| What it finds | What it means |
|---|---|
| `anchor disagrees with the digest` | the same day anchored two different heads. One of the two stores was rewritten. |
| `anchor missing from the database` | the digest holds an anchor `audit_anchors` no longer does. An anchor was deleted. |
| `anchor not in the digest` | either the digest was not configured that day, or a row was inserted straight into the table. |
| `digest chain broken` | the digest file itself has been edited. |

🛑 Put the file where the **database server cannot write it**, and copy it
off-box. On a single-host install the database and the digest share a disk, and
anybody who reaches one reaches the other: that install has a tidier audit trail
than it had, and not an independent one. `docup:doctor` reports which of the two
you have, and reports a warning when no digest is configured at all rather than
letting a green `audit:verify` imply more than it proved.

The digest is never consulted to decide whether the chain is **valid** — only
whether the two stores **agree**. Losing it costs you that comparison and
nothing else.

Rotating `DOCUP_AUDIT_KEY` is a separate operation with its own design problem
(events signed with the old key must stay verifiable) and it is **not
implemented**. `docup:keys:rotate` covers `APP_KEY` and the envelope-encrypted
secrets; the audit key is not in it. Treat `DOCUP_AUDIT_KEY` as permanent for
the life of the installation, and back it up accordingly.

## What gets logged, and where it goes

Five stores, for five different reasons, with different lifetimes. 🛑 They are
separate on purpose: the one you must be able to trust is the one the
application cannot write over, and that is only true if it is not in the same
place as the one that fills up.

| Store | What it holds | Where | Who can read it | Retention |
|---|---|---|---|---|
| **Application log** | one line of JSON per record, carrying the request identifier | standard error, and a daily file on the host (`storage/logs/laravel-<date>.log`), via `stack` → `daily,stderr` | whoever reads container logs or the host | the host copy: 90 days (`DOCUP_LOG_RETENTION_DAYS`), enforced by the daily rotation. The standard-error copy: whatever your container log driver keeps |
| **Audit log** | every administrative and security-relevant action, hash-linked | `audit_events`, append-only at the database | installation administrators | 400 days (`DOCUP_AUDIT_RETENTION_DAYS`), never below 365 |
| **Decision log** | every reader denial, challenge and break-glass read individually, a break-glass read naming the window that admitted it; other allows aggregated | `access_decisions` | installation administrators | 90 days (`DOCUP_ACCESS_DECISION_RETENTION_DAYS`) |
| **Security event log** | a named attack with its raw source address: today, a redeemed OIDC sign-in presented again | `security_events` | whoever can query the database; no screen shows it | 7 days (`DOCUP_SECURITY_EVENT_RETENTION_DAYS`), at most 30 |
| **Build log** | one project's build output, redacted at write time | `build_steps` | anybody who may read that project | 90 days (`DOCUP_BUILD_LOG_RETENTION_DAYS`) |

`docup:retention:report` prints the period **in force** for all twenty-one
retention classes, its bounds, the variable that governs it and the job that
sweeps it. Read that rather than this table when you need the live figure — the
table above is the shape, the command is the state.

### The format, and the one invariant

Every channel is **one line of JSON** with the same keys, whatever
`DOCUP_LOG_FORMAT` is set to — an unrecognised value still produces JSON
rather than falling back to something a collector cannot parse. The request
identifier is on every record and on every response (`X-Request-Id`), and the
identifier a build inherits is the one the request that triggered it logged
under, so a timeline crosses from the web request into the build.

🛑 **The redactor runs last.** A registered secret is redacted in every
encoding it could appear in — raw, URL-encoded, base64 — and the redactor is
the final processor on every channel, so nothing added afterwards can
re-introduce what an earlier processor removed. An architecture test asserts
both halves: that every configured channel carries the redactor, and that it is
last. A channel added without it fails CI.

An inbound `X-Request-Id` is never adopted as ours and never echoed back, and
a newline in one cannot forge a second record. That is a corpus case, not an
intention.

### What DocUp does not do

**It does not ship logs anywhere.** Everything goes to standard error, which is
where every container log driver already looks, and configuring a collector is your
decision rather than ours — a bundled shipper would be a daemon with its own
credentials, its own egress and its own failure modes, on a profile whose whole
claim is that it has none of those.

What that leaves you to do: configure a collector, or accept that the
application log lives and dies with the host. Three of the five stores above
are in the database and are therefore in your backup already; the application
log is not, and `docup:backup` does not collect it.

🛑 The one thing that cannot wait for an external system is handled inside the
product: proof that the audit chain was not rewritten. The daily head is
anchored to an independently configured store, and `audit:verify` and
`docup:doctor` both check the two agree. A log you can only trust if you also
trust the database it is in is not evidence, and that is the gap the anchor
closes without a pipeline.

## Quotas

Each quota is enforced when something is written, never by a nightly count. A
refusal carries its own identifier, so a provisioning script can branch on it.

| Variable | Bounds | Default | Refusal |
|---|---|---|---|
| `DOCUP_QUOTA_ORG_ARTIFACT_BYTES` | artifact bytes per organisation, at ingest | unlimited | `contract.quota_exceeded` |
| `DOCUP_QUOTA_VERSIONS_PER_PROJECT` | versions per project, when one is created | unlimited | `version.quota_exceeded` |
| `DOCUP_QUOTA_REDIRECTS_PER_PROJECT` | redirect rules per project; at most 500 | 200 | `redirect.too_many_rules` |
| `DOCUP_QUOTA_DOMAINS_PER_PROJECT` | hostnames a project is mounted on | unlimited | `domain.quota_exceeded` |
| `DOCUP_QUOTA_PROJECTS_PER_ORGANISATION` | live projects per organisation | unlimited | `project.quota_exceeded` |

A full project gains no version from a new branch or tag either: discovery
skips the ref and records a `version.quota_exceeded` audit event naming it, so
a push that builds nothing has a reason on record. Pull-request previews count
towards the figure but are not refused, because each one is closed within
seven days.

A hostname a project is already mounted on, at a second path prefix, is not a
second domain. A deleted project gives its slot back. The redirect API's
`limits.max_rules_per_project` reports the redirect figure this installation
enforces.

## Retention

Build logs, audit events and swept artifacts each have their own retention,
and the purge runs from the scheduler. Audit events are purged by dropping a
partition rather than deleting rows, which is why the append-only trigger does
not get in its way.

## Reclaiming artifact storage

Built documentation is the largest thing an installation stores, and almost all
of it is history: superseded builds of versions that are still published.
`docup:purge` reclaims it in **four phases**, and they are four separate
decisions rather than one job with four steps.

```
docup:purge --dry-run      # the whole report, nothing touched
docup:purge                # the nightly run; §15.3 schedules it
```

```
  artifact collection (§8.8.9, two-phase with quarantine)
        failed discarded             3  exempt from the floor and the quarantine (§8.8.9) (41.2 MiB)
        quarantine expired           7  grace elapsed; destroyed (1.1 GiB)
        marked                      12  phase one: observed unreferenced
        swept                        9  phase two: moved to quarantine (780.4 MiB)
```

Read those four numbers as four different questions:

| Line | Question it answers |
|---|---|
| `failed discarded` | How much is being wasted on builds that never published? |
| `quarantine expired` | What left the installation permanently last night? |
| `marked` | What is being proposed for collection? |
| `swept` | What stopped being served last night, and is still recoverable? |

A phase that reprieved a candidate also prints `N released` on its line — a
build that was marked and has since become live again. One or two is the design
working.

🛑 **`marked` high, `swept` zero and `released` high, night after night, is a
signal and not a steady state.** It means something keeps republishing exactly
what the collector keeps proposing — usually a scheduled rebuild of an
unchanged version — and the storage is never actually reclaimed. A line also
says `(incomplete: ceiling reached)` when the phase stopped at its bound; the
next run continues, but several nights in a row means the backlog is growing
faster than one run clears it.

### Why two phases

A build must be observed unreferenced **twice, a dwell apart**, before anything
moves. Liveness is a property of pointers that move while you are looking: a
publish is a compare-and-swap on the version's published manifest and a
rollback flips it backwards, so a build that is unreferenced at the instant the
collector reads the table can be the published build a millisecond later. One
pass could only be made safe by locking every version in the installation for
the length of a walk of object storage. Two looks buy the same safety with
time, and `DOCUP_GC_MARK_DWELL_HOURS` is how much time.

A build survives collection if **any** of these is true:

- a version's `published_manifest_id` or `previous_manifest_id` names a
  manifest that names it — the second is the rollback target, and it is not
  what serves, so it is easy to mistake for dead;
- a component mount names it directly as a `pinned_build`, which is what a
  promoted release does so it can never drift;
- any manifest of a **pinned** version names it — wider than the two pointers,
  because a pin is what somebody sets when they are unsure;
- it is one of the newest `build_artifacts_retained` copies of its
  (version, component) pair.

### Quarantine, and what you can get back

A sweep moves objects to `quarantine/<sweep_id>/builds/<build_id>/...`, a
**sibling** of `builds/` and therefore outside the tree the edge serves. So a
swept build stops being reachable over HTTP at the moment of the sweep rather
than at the moment of deletion, and a mistaken sweep is recoverable **as one
unit** — one sweep id, one run, one `mv` back.

```sql
-- What is in quarantine, and until when. One row per swept build; the
-- sweep id is the unit of recovery, so rows sharing one are one run.
SELECT HEX(sweep_id) AS sweep, HEX(build_id) AS build, bytes, grace_until
  FROM gc_candidates
 WHERE state = 'quarantined'
 ORDER BY grace_until;
```

🛑 **Lowering `DOCUP_QUARANTINE_GRACE_DAYS` does not shorten a grace already
granted.** The deadline is stored on the row at sweep time, not recomputed from
today's setting — whoever lowers the figure has no idea what is currently in
quarantine, and recomputing would destroy objects somebody was still inside the
window for with nothing anywhere saying it had happened.

### Failed builds are different

A **failed** build's objects are deleted **at the terminal state**: no age
floor, no mark, no dwell, no quarantine. A failed build never reached the
publish compare-and-swap, so no manifest can name it and no pointer can move
onto it — the two things the general path buys have nothing here to protect.
The build log says so when it happens. `docup:purge` catches the build whose
worker died between failing and discarding.

### Settings

| Variable | Default | What it governs |
|---|---|---|
| `DOCUP_GC_AGE_FLOOR_HOURS` | `24` | Minimum age before a terminal build may be marked. Values below 24 are raised to 24. |
| `DOCUP_GC_MARK_DWELL_HOURS` | `24` | The gap between the two looks. Floored at 1; zero would collapse the two phases. |
| `DOCUP_QUARANTINE_GRACE_DAYS` | `14` | Days in quarantine before permanent deletion (minimum 7, maximum 90). |

Every sweep and every permanent deletion is an audit event
(`artifact.swept`, `artifact.quarantine_expired`, `artifact.failed_discarded`)
carrying the build, the byte count, the reason and the sweep id — so the record
of what was destroyed outlives the rows that described it.

## Partitions, and the outage that waits fourteen months

Two tables are range-partitioned: `audit_events` by month, `access_decisions` by
day. Both are kept a long way ahead of today — fourteen months and sixty days
respectively — and both end in a catch-all partition called `pmax`.

The catch-all is the thing to understand. Without it, an insert whose timestamp
falls past the last partition boundary **fails**. For `audit_events` that means
the dashboard stops accepting writes, because an audited action commits its
audit row in the same transaction as the change it describes. With the
catch-all, the same lapse is a degradation instead: rows pile into one
partition, nothing looks wrong, and retention can no longer drop them by month.

So something has to keep the horizon ahead of now, and something has to tell you
when it could not:

```
docup:partitions:maintain              # the scheduled job, run by hand
docup:partitions:maintain --dry-run    # what it would do, and the exact DDL
docup:partitions:maintain --json       # for a script
```

It runs nightly at 02:40 UTC, twenty minutes before the purge that drops old
partitions from the other end. On a healthy installation it is two queries and
no DDL.

### Why it sometimes refuses

Topping the horizon up is not `ADD PARTITION`. MySQL will not append a boundary
below the last one, and `MAXVALUE` is the highest there is, so every extension
is a `REORGANIZE PARTITION pmax` that splits the catch-all and puts a fresh one
at the end. That matters because `REORGANIZE` cannot run online — MySQL refuses
`LOCK=NONE` for it — so it blocks writes for as long as it takes to copy the
partition it is reorganising.

While `pmax` is **empty** there is nothing to copy, so the job just does it.
Once rows have landed in it, the same statement copies all of them with writes
blocked on one of the busiest tables in the product, and the job will not start
that unasked. It reports instead, exits non-zero and logs an error:

```
rows have landed in access_decisions.pmax, so topping the horizon up now
would copy them with writes blocked. Run it inside a maintenance window with
--rebuild, or clear the backlog first
```

Two ways to let it proceed: put the installation in maintenance mode, which the
job reads as permission, or pass `--rebuild` if you have arranged a window
yourself.

### What `doctor` tells you

`docup:doctor` reports both layouts on demand, and distinguishes the states that
look similar and are not:

| Report | What it means |
|---|---|
| `N partitions, covered to DATE, catch-all empty` | healthy |
| `no partition covers beyond DATE` | the horizon is short; the nightly job will fix it |
| `rows have landed in pmax` | some rows are outside every dated partition, and **retention cannot drop them** |
| `no pmax catch-all partition` | a **failure**: an insert past the last boundary will be rejected |
| `partitions missing below coverage` | hand-written DDL left a hole; this one needs a human |

🛑 A missing catch-all is the only one of these that is a failure rather than a
warning, and it is also the only one the job will not repair for you: adding one
means reorganising a partition that holds live rows. Nothing starts that on your
behalf.

## The maintenance window

Two pieces of table maintenance need a lock and therefore need your permission:
the partition repair above, and the rebuild that reclaims space in
`search_documents`.

`search_documents` cannot be partitioned, so its retention runs as batched
deletes, and batched deletes leave the space allocated rather than giving it
back — measured at about 28% of the table. Only `OPTIMIZE TABLE` reclaims it,
and `OPTIMIZE TABLE` rebuilds the table.

By default neither is scheduled. Nominate a window and they are:

```
DOCUP_MAINTENANCE_WINDOW=sun 04:00
DOCUP_MAINTENANCE_WINDOW_MINUTES=120
```

A three-letter day and a 24-hour **UTC** time. The reclaim then runs weekly at
that time. Anything DocUp cannot parse is treated as no window at all, rather
than being rounded to something you did not choose — so check `docup:doctor`
after setting it:

```
ok    Maintenance window    weekly window at Sun 04:00 UTC for 120 minutes
```

With no window declared, `doctor` says so, and the nightly sweep keeps reporting
the reclaimable space so you can see it growing:

```
docup:search-retention --json        # how much is reclaimable
docup:search-retention --optimize    # reclaim it now; this LOCKS
```

🛑 Maintenance mode counts as a window too. If you have taken the dashboard
down, writes are not being served anyway, and these jobs will use the
opportunity rather than waiting for Sunday.

## Metrics, and what to alert on

DocUp publishes a Prometheus exposition at `/metrics`, on the dashboard origin
and at the root — not under `/_/`, and never on a documentation host.

### Turning it on

🛑 It is off until you set a token, and an unconfigured endpoint answers **404**.
That matters because Prometheus then reports the target as *down*, which looks
exactly like the application being down. `docup:doctor` says so every time until
you set one.

```
openssl rand -base64 32
```

```
DOCUP_METRICS_TOKEN=<that value>
```

The token is an operator secret in the same class as `APP_KEY` and
`DOCUP_AUDIT_KEY`, and `docup:backup` accounts for it. It is **not** a per-tenant
credential: there is one, it is yours, and anyone holding it can read which of
your organisations have builds queued.

A scrape config:

```yaml
scrape_configs:
  - job_name: docup
    scheme: https
    authorization:
      type: Bearer
      credentials: <DOCUP_METRICS_TOKEN>
    static_configs:
      - targets: ['docs.example.com']
```

🛑 `/metrics` keeps answering while maintenance mode has the dashboard down. That
is deliberate: losing the graphs for the duration of a window loses them for
exactly the period you will later want to inspect.

### The nine SLIs

| Metric | Type | What it answers |
|---|---|---|
| `docup_resolution_duration_seconds` | histogram | How long the URL grammar takes. Budget: p95 under 15 ms |
| `docup_authorisation_duration_seconds` | histogram | How long one access decision takes. Budget: p95 under 10 ms |
| `docup_publish_lag_seconds` | gauge | Age of the oldest build that succeeded without becoming what readers get |
| `docup_queue_wait_seconds` | gauge | Age of the oldest queued build, by organisation |
| `docup_build_duration_seconds` | histogram | Build duration, by failure class (`none` when it succeeded) |
| `docup_certificate_issuance_attempts_total` | counter | Issuance attempts, by source and outcome |
| `docup_search_index_lagging_projects` | gauge | Projects whose search is *disabled* because the index predates the policy |
| `docup_not_found_total` | counter | 404s served from a documentation host |
| `docup_penalty_box_trips_total` | counter | Sources crossing into a penalty |

Two more describe the endpoint itself rather than the installation:
`docup_metrics_collection_errors` and `docup_metrics_collection_duration_seconds`.
A non-zero error count is why a series is missing from a scrape — a gauge query
that failed, or a counter Valkey would not return; a collection duration that is
climbing means a query behind one has stopped being cheap.

And one counts the failures DocUp is designed to survive:
`docup_swallowed_errors_total{site="…"}`. Recording an access decision, storing
the containment verdict and addressing a preview comment are each allowed to
fail without failing the request around them — but each failure is counted here,
by the `site` that caught it, and logged once a minute with the message
`a fail-open path swallowed an error` (`error` for a defect, `warning` for an
outage). Every site publishes a zero until its first failure, so the first one
is visible to `increase()`.

### Percentiles are yours to compute

There is no metric called `p95`. The histograms expose buckets and you ask for
whatever window you want:

```promql
histogram_quantile(0.95, sum(rate(docup_resolution_duration_seconds_bucket[5m])) by (le))
```

The budget figures are bucket boundaries exactly, so "what fraction is inside
budget" needs no interpolation:

```promql
sum(rate(docup_resolution_duration_seconds_bucket{le="0.015"}[5m]))
  / sum(rate(docup_resolution_duration_seconds_count[5m]))
```

The same shape gives the certificate issuance success rate, over any period:

```promql
sum(rate(docup_certificate_issuance_attempts_total{outcome="issued"}[1h]))
  / sum(rate(docup_certificate_issuance_attempts_total[1h]))
```

### Writing alerts that work

🛑 **`docup_queue_wait_seconds` has no series for an idle organisation.** That is
deliberate — a series per organisation whether or not it has work would cost you
cardinality for nothing. So write the alert as a comparison and not as an
expectation that the series exists:

```promql
docup_queue_wait_seconds > 600
```

🛑 **A counter that has never moved publishes no sample.** `rate()` handles a
series appearing for the first time, so this is only a trap if you alert on
`absent()`.

Worth alerting on, in rough order of how likely it is to matter:

- `docup_search_index_lagging_projects > 0` for more than an hour. Search is
  **off** for those projects, not stale, and it stays off until a reindex runs.
- `docup_publish_lag_seconds > 1800`. Something was built and readers are not
  getting it.
- `docup_queue_wait_seconds > 600`. Builds are queued and not starting.
- `rate(docup_penalty_box_trips_total[5m])` rising. New sources are being held
  off; read it beside `docup_not_found_total` and
  [the flood runbook](incidents.md#a-flood-docup-cannot-cache-its-way-out-of).
- `rate(docup_certificate_issuance_attempts_total{outcome="failed"}[1h]) > 0`.
  See [the certificate runbook](incidents.md#certificates-have-stopped-issuing)
  before the budget is spent.
- `increase(docup_swallowed_errors_total[15m]) > 0`. A path that must not fail
  the request did fail, and kept serving. `site="access_decision_log"` means
  denials are not being recorded; the log line beside it says why.

### What it costs

The two latency histograms are accumulated in memory during a request and
written **after** the response has been sent, so they are not charged to the
budget they measure. The gauges are read from MySQL when you scrape — four small
queries, about a millisecond together — which is why they cannot drift and why
they survive a Valkey flush.

🛑 Counters live in the cache store with no expiry, because a Prometheus counter
must not fall. If Valkey is configured with an `allkeys-*` eviction policy it can
discard them under memory pressure: `rate()` reads the drop as a restart, handles
it without complaint, and reports zero for a busy minute. Your graph has a hole
and nothing has errored. Use `noeviction` or a `volatile-*` policy; `doctor`
checks it.

## Logs, and the one identifier that joins them

Logs are JSON by default — one object per line, which is what every aggregator
expects:

```json
{"message":"provider refused","context":{"token":"[redacted]"},"level":400,
 "level_name":"ERROR","channel":"production","datetime":"2026-12-08T22:45:46+00:00",
 "extra":{"request_id":"56a7ecb3b68ab52b2179d23f5aee68f4"}}
```

Set `DOCUP_LOG_FORMAT=text` while you are reading `storage/logs/laravel-<date>.log` by
hand during a first install. It changes the format and nothing else — the
identifier is still there.

### Following one request through three processes

`request_id` is 32 hex characters, minted per request, and it appears in these
places for the same unit of work:

| Where | How you see it |
|---|---|
| The response | `X-Request-Id` header |
| Application logs | `extra.request_id` on every record |
| The build request row | `build_requests.request_id` |
| The build log | a `request <id>` line, second line of every build |
| A reader's refusal | `access_decisions.request_id`, on every denial and challenge |
| A break-glass read | `access_decisions.request_id`, and `break_glass_grant_id` naming the window that admitted it |

So a reader who quotes the header from a failing page gives you something you
can grep, and a build that went wrong can be traced back to the webhook
delivery or the person who pressed the button:

```sql
-- which build did one request cause?
SELECT id_text, `trigger`, state, outcome_identifier, HEX(build_id)
FROM   build_requests
WHERE  request_id = '56a7ecb3b68ab52b2179d23f5aee68f4';
```

The column is not indexed, deliberately: you search your aggregator by
identifier, where it is on every line, and this query is the rare case — one
table scan when something has already gone wrong, against a write on every
build request for ever.

A reader who was refused can quote the identifier too, and it finds the
decision that refused them — the rule, the policy generation it was evaluated
under and the identity provider binding they came through:

```sql
-- why was this reader refused? Name the day: the table is partitioned by it.
SELECT outcome, reason_code, HEX(rule_id), policy_generation, HEX(binding_id), user_agent_family
FROM   access_decisions
WHERE  decided_on = '2026-12-08'
AND    request_id = '56a7ecb3b68ab52b2179d23f5aee68f4';
```

Only denials and challenges carry an identifier. An allow is one row per
session, version, hour and surface, counted rather than repeated, so it stands
for many requests and names none of them. The row keeps the client's address
only as `ip_hash`, keyed with the day's analytics salt: one source's refusals
match each other for that day, and once the salt is destroyed overnight no
address matches them again.

🛑 **Most documentation responses deliberately carry no header.** A public page
is publicly cacheable, and a shared cache stores headers with the body — one
reader's identifier would be served to every later reader of that URL, and you
would chase a request that never happened. The responses that DO carry one are
the ones worth correlating: anything private, the dashboard, and the API.

### Your CDN's own identifier

If a request arrives with an `X-Request-Id` header, it is recorded beside ours as
`upstream_request_id` and **never** used as ours.

🛑 That is a security boundary, not a preference. Every documentation host is
public, so this header is attacker-controlled on your highest-volume origin. A
caller who could choose the identifier could collide with another tenant's on
purpose, or make their own traffic unfindable by sending one value for ever. A
value that is not 1 to 64 characters of `[A-Za-z0-9._-]` is **dropped**, not
cleaned: a cleaned value matches nothing in your CDN's search, which is the only
reason the field exists.

### What is never in a log

Credentials, in every encoding the installation knows about, plus the shapes it
recognises without being told — provider tokens, PEM blocks, `Authorization`
headers, credentials in a URL authority. Redaction runs **last**, after
everything else that touches a record.

🛑 Stack traces are kept, and frame **arguments** are not. PHP records the
argument values of every frame when `zend.exception_ignore_args` is off, so a
failure one frame away from the credential vault would otherwise print a
provider token into your log as part of the trace. The trace is rebuilt from
file, line, class and function, capped at 32 frames.

## Maintenance mode

Take the dashboard down and leave the documentation serving:

```
docup:maintenance on --reason="Upgrading to 1.4.0" --retry-after=900
```

The dashboard and the write API answer `503` with a `Retry-After`. Published
documentation, the ACME challenge path and the theme stylesheet are **not
affected** — they are served by route files outside the dashboard middleware
group, which is what §8.1.4's origin separation buys you.

```
docup:maintenance          # status
docup:maintenance --json   # the same, for a script
docup:maintenance off      # back up
```

🛑 **Do not use `php artisan down`.** Laravel's own maintenance mode is global:
it answers `503` for every route, documentation included. Reaching for the
familiar command turns an upgrade into a documentation outage, and it looks like
it worked, because the dashboard is indeed down.

### What stays up

| | During maintenance |
|---|---|
| Published documentation on every documentation host | serving |
| `/.well-known/acme-challenge/*` | serving, so certificates still renew |
| The theme stylesheet and asset host | serving |
| `/_/health`, `/_/health/ready`, `/_/health/self-test` | answering |
| The dashboard | `503` |
| `api/v3` | `503`, as JSON |

The health endpoints are exempt deliberately. A liveness probe that gets a `503`
makes your orchestrator **restart the container** — in the middle of the
migration you turned maintenance mode on to cover. And `/_/health/self-test` is
how you decide whether the upgrade worked, so it has to answer while you are
still in the window.

### The flag

Maintenance mode is a file: `storage/framework/docup-maintenance.json`. Not a
database row and not a cache entry, because maintenance mode exists to cover a
migration — so it must be readable while the schema is mid-change, and it must
not need a working cache driver either. A flag that shares a failure mode with
the event it signals is not a flag.

🛑 If that file is present but unreadable or corrupt, the dashboard stays
**down**. Existence is the signal and the contents are only the explanation; the
alternative is a half-migrated schema serving a dashboard because a JSON file
lost its closing brace. `docup:maintenance off` removes it.

A `503` is sent with `Cache-Control: no-store`. A cached `503` would outlive the
window and keep the dashboard "down" for whoever happened to ask during it,
clearing by itself later — which is the hardest kind of fault to diagnose.

## Performance, as measured

§9.2 sets seven budgets. Six are measured on every run of two CI jobs. The seventh, the search indexer's peak memory, is bounded and declared per driver in [Search](search.md).

| Budget | Limit | Measured by | Last recorded |
|---|---|---|--:|
| `resolution` | p95 < 15 ms | `docup:perf:measure` | p95 1.75 ms |
| `authorisation` | p95 < 10 ms | `docup:perf:measure` | p95 0.43 ms |
| `search` | p95 < 200 ms | `docup:perf:measure` | p95 117.6 ms |
| `search_common` | p95 < 5000 ms | `docup:perf:measure` | p95 1192 ms |
| `manifest` | p99 < 1 ms | `docup:perf:measure` | p99 0.080 ms |
| `permission` | p99 < 5 ms | `docup:perf:measure` | p99 0.067 ms |
| byte handoff | PHP memory flat | `deploy/verify-edge.sh` | 500 MB under a 128M limit, `Range` exact |

The command's figures were recorded on 2026-12-16, at the commit that made a search of one project start from that project (`7b3da53`). They come from a GitHub-hosted runner seeded to §9.2's scale: 500 projects, 10,000 versions, 2,000 domains and 500,000 search sections. The runner is not reference hardware, so treat each figure as one run's.

- **Search.** `search` is a term in up to about 5% of sections: a rare one measured 79.5 ms and a mid-frequency one 117.6 ms. `search_common` is a term in nearly every section, which took 1.2 s on the default MySQL driver. The search is of one project of 10,000 sections, and MySQL ranks every match in it before it can return the first twenty. A wider search ranks every match it can reach, so it takes longer. It has its own, higher budget so that a regression in either still fails the job. Meilisearch has not been measured at this scale.
- **Permission.** Each sampled domain is decided once, uncached, then timed on cache hits. Any database query during the hits voids the figure, because §8.10.11's "never the database on a hit" is half the budget.
- **Byte handoff.** The edge job publishes a 500 MB artifact of random bytes over HTTP on both drivers, then downloads it. The download must be whole and byte-identical, and a `Range` request must return exactly the requested slice. All of this happens while PHP's `memory_limit` is under half the artifact, so no byte of it can have passed through PHP's memory.

The scheduled `perf.yml` job runs every Wednesday and on pull requests that touch serving, access or search. It keeps each run's output as an artifact for 90 days, writes the table to the job summary, and on a scheduled failure opens an issue labelled `performance`.

To measure your own installation's hardware, use a disposable database: the seed writes 500,000 rows.

```bash
php artisan docup:perf:seed
php artisan docup:perf:measure
```

`docup:perf:measure` exits non-zero when any budget is over, or when one was not measured at all. A budget with no figure is a failure, not a pass.

## More than one host

One host running `docker compose` is the supported topology, and nothing
else has been tested. What follows is what a second host would need. Each
line is either already true of DocUp or something you would have to
provide. None of it has been run, so treat it as preconditions, not as a
recipe.

| Precondition | Why | Where DocUp stands |
|---|---|---|
| Shared artifact storage | Every replica serves the same artifacts and writes the same publish pointers. A per-host directory serves whatever that host happened to ingest. | `DOCUP_ARTIFACT_DRIVER=s3` is built. With `local`, the directory has to be a volume every host mounts read-write. |
| One database, one Valkey | Sessions, the queue, the cache and the scheduler's locks all live there, and a replica with its own copy keeps its own idea of who is signed in. | `compose.yaml` keeps sessions and the queue in the database (`SESSION_DRIVER`, `QUEUE_CONNECTION`) and the cache in Valkey (`CACHE_STORE`), so they are shared as long as every host points at the same two. |
| One scheduler run per task | A sweep that runs on two hosts at once double-sends notifications and writes the same audit anchors twice. | Every scheduled task in `routes/console.php` carries `onOneServer()`, which takes a lock in the shared cache store. Running the scheduler on every host is safe for that reason, and only while the cache store is shared. |
| Exactly one runtime-socket holder per build host | With building on, the `runner` service mounts the container runtime's socket, and the build sandbox's guarantees assume one process on that host starts build containers. | Run one `runner` per build host. Scale out by adding build hosts, not by adding runners on one host. |
| A bounded authorisation cache per worker | Under the nginx edge's Tier B, nginx caches each authorisation subrequest on the host that made it. Each replica keeps its own cache, so how soon a revoked reader stops being served differs between replicas. | `deploy/nginx.conf` ships this cache commented out. Once you enable it, `max_size=256m` bounds its size, and `fastcgi_cache_valid 200 204 5m` caps how long one replica keeps serving a revoked reader at five minutes. Replicas don't share it. |
| Shared certificate storage for the edge | A certificate the proxy obtained on one host isn't on the others. No maintained first-party SQL storage module exists for the edge's own certificate store. | Use an RWX volume or an object store for the proxy's storage, or serve certificates from the database (§8.10.14, `docup:tls:certificate`), which every replica already reads at handshake. |

The last row is the one most likely to fail quietly. On-demand issuance
still works on each host, which makes this look healthy. What actually
happens is that every host spends the CA's rate limit on its own copy of
each custom domain's certificate.

## When DocUp is down

This manual builds with plain `mkdocs build` and no DocUp involved. That is
deliberate: a documentation portal whose own manual is only readable when the
portal is up has chosen the wrong failure mode.

```
mkdocs build -f mkdocs.yml
```

from the repository root produces the same three guides as one site.
