# Data protection, erasure and retention

This page is the answer to three questions an operator gets asked and has to
answer in writing: *what do you hold about me*, *what happens when I ask you to
delete it*, and *how long do you keep anything*.

DocUp answers all three from the same place — the data classification every
column carries — so the answers cannot drift apart from what the software
actually does.

!!! note "DocUp makes no claim of certification"

    Nothing on this page is a compliance certification, and DocUp does not
    claim one. These are descriptions of what the software does. Whether that
    is sufficient for your obligations is a question about your installation,
    your content and your jurisdiction, and it is yours to answer.

## What is held, per column

Every column in the schema carries a data classification, written by the
migration that created it. `docup:doctor` fails if one does not.

| Classification | Meaning |
|---|---|
| `personal` | Identifies a person: a name, an address, an IP, a label |
| `pseudonymous` | An opaque identifier — a key, a hash — that names a row rather than a person |
| `operational` | How the installation runs: states, counts, timestamps |
| `content` | Documentation you gave DocUp to publish |
| `secret` | Credentials, wrapped keys, token hashes |
| `derived` | Computed from another column |

Each also carries an **erasure class**: `platform` (DocUp erases it),
`content` (yours to change at the source), or `not_applicable` (there is no key
left to find it by — see [analytics](#analytics-cannot-be-erased-by-design)).

## Answering a subject-access request

```
docup:dsar:export <email-or-uuid>
docup:dsar:export <email-or-uuid> --output=subject.json
docup:dsar:export <reader-identity-uuid> --reader
```

The bare form prints a summary and the erasure boundary. `--output` writes the
rows themselves as JSON — one object per table, including the tables that hold
nothing, because "we hold nothing here" is part of the answer.

A **reader** is a different data subject from a dashboard account. Somebody who
read your documentation through your identity provider has no DocUp account:
`--reader` takes the reader identity's id. No page shows it, so look it up by
the name the provider gave:

```sql
SELECT LOWER(HEX(id)) AS id, display_label
FROM   reader_identities
WHERE  display_label LIKE '%Hopper%';
```

!!! tip "The export cannot silently be incomplete"

    The columns come from the classification register, not from a list inside
    the command. A column classified as personal data with no export entry
    fails CI. That is the point of doing it this way: an export that quietly
    omitted a column added last month would still run, still succeed, and
    nobody would ever find out.

## Erasing somebody

```
docup:erase <email-or-uuid>              # reports, erases nothing
docup:erase <email-or-uuid> --confirm    # erases, in a worker
docup:erase <email-or-uuid> --confirm --now    # erases here, and reports
```

Without `--confirm` the command prints what erasure reaches and what it does
not, and stops. Read that output before you use `--confirm`: **there is no
recovery window and no undo.**

`--confirm` queues the erasure and returns. The queued job names the person by
identifier, never by address. When it has finished, the holder of a dashboard
account gets one receipt by mail, at the address held before the erasure. A
failure is logged as `erasure.failed`. Add `--now` to erase in the command
itself and read what was reached and what is left for you.

What happens:

- The account's **name, address and timezone are overwritten.** The `users` row
  itself survives, holding no name — see [why](#why-the-account-row-survives).
- Its **display label is tombstoned** in `actor_labels`.
- **Sessions, notification preferences, pending invitations and queued digest
  mail are deleted.** Erasure signs the person out everywhere, which is the
  correct side effect.
- **Security records survive with their reasons overwritten.** A break-glass
  grant stays, because an incident review eighteen months later needs to know
  somebody took emergency access.
- A **tombstone** is written to `erasure_requests`: when it happened, what it
  touched as counts, and what was left for you. It holds no name — a tombstone
  bearing a name would retain the very thing it records the removal of.

### Why the account row survives

Every audit event refers to its actor by key. The audit log is hash-chained and
cannot be rewritten — that is what it is for — so if erasure deleted the `users`
row, every reference to it would point at nothing and the log would stop being
evidence.

So the key stays and the name goes. The audit chain hashes **opaque identifiers
only**: an actor id, a subject reference, a reason code. Display labels live in
a separate mutable table that erasure overwrites. This is why "erasure removed
all personal data" and "the audit chain still verifies" are both true after
`docup:erase`, and it is why it was designed this way from the first migration
rather than retrofitted.

## What erasure does not reach

### Documentation content and git provenance

A name in a committed `CHANGELOG`, an email in a git author line, a face in a
screenshot: DocUp holds these as **content you gave it to publish**. It does
not edit documentation — nothing on the serving path rewrites a published byte,
by design — so removing them means changing the source and rebuilding.

That is your responsibility as controller, and the procedure is:

1. **Find it.** Search across the installation for occurrences in indexed text.
   A name in an image or a PDF will not be found that way and needs the source
   repository searched directly.
2. **Change the source.** Editing a published artifact would be undone by the
   next build.
3. **For git provenance** — an author name or address in commit metadata —
   rewriting history is the only removal, and it is a repository decision with
   consequences DocUp cannot see. If you do not rewrite history, record that
   the data remains.
4. **Rebuild** the affected versions, confirm the content is gone from the
   output, then purge retained build artifacts that still carry it. DocUp keeps
   3 artifact copies by default, so the previous build is still on disk until
   it rolls off.
5. **Record what you did** against the erasure's tombstone. An erasure whose
   content half was never completed should not read as complete.

### Analytics cannot be erased, by design

Page views, search queries and page feedback carry a **visitor hash** computed
with a salt that is destroyed every 24 hours. After that there is no key left
to find a person's rows by — not by you, not by anyone with the database.

This is the point of the design rather than a limitation of it. Analytics that
could be traced back to a person would be analytics that needed consent,
retention and erasure machinery of its own; analytics that cannot be is a
counter. It is also why the salt **must** be destroyed rather than kept "in
case we need to reverse it later" — the moment it is kept, every property above
stops being true.

### Backups

Backups are not rewritten. They are "beyond use" in the ICO's sense: not
searched, not selectively restored, and overwritten by rotation. **Your backup
rotation window is therefore the effective erasure latency** for data already
captured.

### Soft-deleted rows

Anything deleted through the dashboard sits in a 30-day recovery window, then
is **hard-purged by a scheduled job you cannot disable**. Thirty days is the
erasure latency floor for a dashboard delete, as against `docup:erase`, which
destroys now.

## Retention

One table. Every retention period in DocUp is in one configuration block,
applied by one reader, with a minimum and a maximum per class.

```
docup:retention:report
docup:retention:report --json
```

It prints, for all twenty-one classes: the period **in force**, the bounds, the
environment variable that governs it, and which job sweeps it. Three things are
worth knowing about the output:

- A period you set outside the bounds is **clamped and reported**, not silently
  honoured and not silently ignored. If you set the analytics retention to ten
  years you get 25 months and a `doctor` finding.
- A value that cannot be read as a number falls to the **documented default**,
  never to the minimum. `DOCUP_ANALYTICS_RETENTION_DAYS=ninety` gives you 90
  days and a finding — not one day.
- A class no job sweeps is listed as swept by **nothing**. Today that is
  manifest revisions alone: the last 20 per version are kept, plus any a live
  preview or an unpromoted candidate still needs, and nothing prunes them until
  §18.26 measures whether 20 is affordable. That is stated rather than hidden,
  because a published retention period that no job enforces is exactly the kind
  of quietly-false claim one retention table exists to prevent. The command
  exits non-zero if a second class joins it.

Each class has exactly one owner, and seven share the twenty-one classes:
`docup:purge` takes most; four other commands sweep beside the data they
produce; the maintenance principal retires the audit log; and the log channel
rotates itself. The scheduler runs all of them. Defaults are shown; the report prints what your configuration
puts in force.

<!-- BEGIN GENERATED: retention-owners -->

| Class | Default | Bounds | Swept by | Tables |
|---|---|---|---|---|
| `audit_events` | 400 days | at least 365 days | `maintenance-principal` | `audit_events` |
| `audit_anchors` | unbounded | fixed | `maintenance-principal` | `audit_anchors` |
| `audit_exports` | 2 days | 1 – 30 days | `docup:purge` | — |
| `access_decision_denials` | 90 days | 30 – 400 days | `docup:purge` | `access_decisions` |
| `access_decision_allows` | 90 days | 30 – 400 days | `docup:purge` | `access_decisions` |
| `security_events` | 7 days | 1 – 30 days | `docup:purge` | `security_events`, `sessions` |
| `page_views` | 90 days | 1 – 760 days | `docup:analytics-retention` | `page_views`, `page_feedback`, `broken_links` |
| `analytics_salt` | 24 hours | at most 24 hours | `docup:analytics-retention` | `analytics_salts` |
| `search_queries` | 90 days | 1 – 760 days | `docup:analytics-retention` | `search_queries` |
| `build_logs` | 90 days | 7 – 400 days | `docup:purge` | `build_steps` |
| `build_artifacts_retained` | 3 retained per version | at least 1 copies | `docup:purge` | — |
| `build_artifacts_failed` | immediately, at the terminal state | fixed | `docup:purge` | — |
| `preview_artifacts` | 7 days | 1 – 90 days | `docup:previews:purge` | `version_previews` |
| `quarantined_objects` | 14 days | 7 – 90 days | `docup:purge` | `gc_candidates` |
| `manifest_revisions` | last 20 revisions | at least 2 revisions | **nothing** (see below) | `project_version_manifests` |
| `domain_verification_events` | 400 days | at least 90 days | `docup:domains:verify --purge` | `domain_verification_events` |
| `domain_tombstones` | 90 days | 30 – 365 days | `docup:purge` | `domain_tombstones` |
| `soft_deleted_rows` | 30 days | 1 – 90 days | `docup:purge` | — |
| `application_logs` | 90 days | 7 – 400 days | `logging.channels.daily` | — |
| `notification_deliveries` | 90 days | 7 – 400 days | `docup:purge` | `notification_digest_items`, `notification_suppressions` |
| `webhook_deliveries` | 30 days | 7 – 90 days | `docup:webhooks:prune` | `webhook_deliveries`, `incoming_webhook_deliveries` |

<!-- END GENERATED: retention-owners -->

The `daily` log channel's owner is its own rotation: it keeps one file per day
and deletes the oldest past the application-log period. The copy on standard
error is kept by your container log driver, which DocUp does not configure.

The audit log is the one class the application cannot purge. Its database
account can INSERT and SELECT the audit tables, and nothing more: UPDATE and
DELETE meet triggers that raise MySQL's permission error, and once
`30-application-principal.sql` is applied ([installing](installing.md)) it
holds no privilege that changes a table's definition, so it cannot drop a
partition or the triggers either. `docup:doctor` fails until both scripts have
been applied. Retention there runs as a separate
maintenance principal, `docup_maintenance`, in the scheduler, the only service
given its password. `docup:partitions:maintain` retires audit partitions and
anchors older than the window (400 days by default, never below 365), and
`docup:retention:report` names it as the owner.

🛑 Each purge is recorded in the log first. Dropping a partition removes the
oldest part of every chain with rows in it, so before it drops anything the job
appends a chained, keyed checkpoint to each affected chain, naming the last
sequence it will remove and that event's hash. `docup:audit:verify` accepts a
chain that starts after sequence 1 only where such a checkpoint matches exactly,
and reports any other missing prefix as deleted history. A checkpoint written
without the audit key fails its own hash check.

### The mandatory one

`soft_deleted_rows` is the only class you cannot switch off. It is the erasure
latency floor: if the hard purge could be disabled, "deleted" would mean
"hidden", and the erasure promise above would not be a promise.

## What DocUp sends anywhere

Nothing, by default. Two switches can change that, and they are separate.

### Telemetry

Off unless you set `DOCUP_TELEMETRY=true` **and** an endpoint. There is no
default endpoint, deliberately: a default would mean typing one variable
started sending to a host you never chose.

🛑 **The promise: telemetry will never gate a feature.** No capability, no
limit, no warning and no nag depends on whether you send it. One class reads
the switch, and an architecture test fails the build if a second one appears
— which is what makes that a property of the code rather than a sentence on
this page.

See exactly what would leave, from your own installation:

```powershell
php artisan docup:telemetry
```

It is one payload: a release identifier, the PHP and MySQL versions, **bucketed**
project and version counts, and the driver types in use. No hostnames, no
domains, no email addresses, no project or organisation names, and **no
installation identifier** — so two reports cannot be joined into a history of
one site.

Counts are bucketed rather than exact because an exact count is a fingerprint:
eleven projects, four versions and a particular driver set identifies one
installation among a population, which is the thing aggregate telemetry is
supposed not to do. You get `"6-20"`.

A test asserts this rather than the page: it builds an installation with an
organisation name, a project slug, a user's email address and a configured
domain, and fails if any of those strings appears anywhere in the encoded
payload.

### The security-advisory check

A separate switch, and worth more than telemetry: it is how an installation
learns that the version it is running has a vulnerability. `docup:doctor`
recommends turning it on.

Its cost, plainly: the check reveals **this installation's IP address and its
version** to whoever serves the feed. It sends no payload at all — it is a
GET, so there is no body to get wrong.

```powershell
php artisan docup:telemetry --advisories
```

Both switches are feature flags, so turning either on or off is audited. The
scheduler runs the telemetry send weekly and the advisory check daily; with
both off, both are no-ops that exit cleanly rather than failed tasks.
