# Data protection and retention

How to answer the three questions people ask about their data: what DocUp holds
about them, what happens when they ask you to delete it, and how long DocUp keeps
anything. DocUp answers all three from the data classification every database
column carries, so the answers cannot drift from what the software does.

!!! note "DocUp makes no claim of certification"

    Nothing on this page is a compliance certification. It describes what the
    software does. Whether that meets your obligations depends on your
    installation, your content and your jurisdiction, and is yours to decide.

## What DocUp holds

Every database column carries a **classification**, written by the migration
that created it. `docup:doctor` fails if a column has none.

| Classification | Meaning |
|---|---|
| `personal` | Identifies a person: a name, an email address, an IP address, a label |
| `pseudonymous` | An opaque identifier, such as a key or a hash, that names a row rather than a person |
| `operational` | How the installation runs: states, counts and times |
| `content` | Documentation you gave DocUp to publish |
| `secret` | Credentials, sealed keys and token hashes |
| `derived` | Calculated from another column |

Each column also has an **erasure class**, which says who can erase it:

- **`platform`**: DocUp erases it.
- **`content`**: you change it at the source, as [Documentation and git
  history](#documentation-and-git-history) describes.
- **`not_applicable`**: nothing is left to find it by, as [Analytics cannot be
  erased](#analytics-cannot-be-erased-by-design) explains.

## Answer a subject-access request

A **subject-access request** asks what you hold about a person. To answer one
for a dashboard account, give its email address or ID:

```bash
docker compose exec app php artisan docup:dsar:export ada@example.com
```

The command prints a summary, and what erasure would and would not reach. To get
the rows themselves, as JSON, write them to a file and copy it out of the
container:

```bash
docker compose exec app php artisan docup:dsar:export ada@example.com --output=/tmp/subject.json
docker compose cp app:/tmp/subject.json ./subject.json
docker compose exec app rm /tmp/subject.json
```

The file has one object for each table, including tables that hold nothing about
the person, because "we hold nothing here" is part of the answer.

DocUp creates the file readable by its owner only, and refuses to write over a
file already at that path unless you add `--force`. `docker compose cp` keeps
the file's mode, so the copy on the host is private too. The export is recorded
in the audit log as `dsar.exported`, naming the person by ID, never by address.

### Answer one for a reader

A **reader** who signed in through your identity provider has no dashboard
account, so they are a different data subject. Add `--reader`, and give the
reader's ID:

```bash
docker compose exec app php artisan docup:dsar:export 0190f0c2-7b1e-7c9a-8d2e-1f3a4b5c6d7e --reader
```

No page shows a reader's ID. To find it from the name their provider gave, open
a database shell:

```bash
docker compose exec db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" docup'
```

Then search by name:

```sql
SELECT LOWER(HEX(id)) AS id, display_label
FROM   reader_identities
WHERE  display_label LIKE '%Hopper%';
```

The export cannot be incomplete without anyone noticing. Its columns come from
the classification of every column, not from a list inside the command, and a
column classified as personal with no export entry fails DocUp's own build. An
export that left out a column added last month would still run and still
succeed, and nobody would find out.

## Erase someone

1. **See what erasure would reach.** This changes nothing:

    ```bash
    docker compose exec app php artisan docup:erase ada@example.com
    ```

    The command lists what erasure reaches and what it does not, then stops.
    Add `--reader` to erase a reader rather than a dashboard account.

2. **Read the list.** 🛑 Erasure cannot be undone, and has no recovery window.

3. **Erase:**

    ```bash
    docker compose exec app php artisan docup:erase ada@example.com --confirm
    ```

    The command queues the erasure and returns. The queued job names the person
    by ID, never by email address. When it finishes, the owner of a dashboard
    account gets one receipt, at the address DocUp held before the erasure. A
    failure is logged as `erasure.failed`.

To erase straight away and see the full report, add `--now` to `--confirm`.

DocUp refuses to erase the installation's last owner, because nobody would be
left to run it. Make someone else an owner first, with `docup:roles:assign`.

Someone who was invited and never made an account has only their invitations.
Give their email address to `docup:erase` or `docup:dsar:export` as you would
for an account. `docup:erase --confirm` deletes those invitations straight
away, with or without `--now`. DocUp also deletes every invitation 30 days after
it was accepted, revoked or ran out (`DOCUP_INVITATION_RETENTION_DAYS`).

### What erasure does

- **The account's name, email address and time zone are overwritten.** The
  account's row stays, holding no name, for the reason the next section gives.
- **Its display label is replaced** with a placeholder, in `actor_labels`.
- **Its sessions, notification settings, pending invitations and queued digest
  email are deleted.** Erasure signs the person out everywhere, which is the
  right side effect.
- **Everything that let the account in is taken away.** Its API tokens are
  revoked, and its roles and team memberships are removed. Its password and
  two-step secret are replaced with nothing anyone knows. Each of these is in
  the audit log.
- **Security records stay, with their reasons overwritten.** An emergency access
  grant stays, because an incident review eighteen months later needs to know
  someone used emergency access.
- **A record of the erasure is written** to `erasure_requests`: when it
  happened, how many rows it touched, and what it left for you to do. It holds
  no name, because a record that named the person would keep what it records
  removing.

### Why the account row survives

Every audit log entry names the person who acted by an ID. The audit log is
chained and cannot be rewritten, which is its purpose, so deleting the account's
row would leave entries pointing at nothing, and the log would stop being
evidence.

So the ID stays and the name goes. The chain covers **opaque IDs only**: who
acted, what they acted on, and a reason code. Names live in a separate table
that erasure overwrites. That is why both statements hold after `docup:erase`:
the person's data is gone, and `docup:audit:verify` still passes.

## What erasure does not reach

### Documentation and git history

A name in a published `CHANGELOG`, an email address in a commit's author line,
or a face in a screenshot is **content you gave DocUp to publish**. DocUp never
edits published documentation, so removing it means changing the source and
building again. That is your responsibility. To remove it:

1. **Find it.** [Search](search.md) finds it in page text. A name in an image or
   a PDF is not indexed, so search the source repository for those.
2. **Change the source.** Editing a published build would be undone by the next
   build.
3. **For a name or address in commit history**, rewriting the history is the
   only way to remove it. That is a decision about your repository, with
   consequences DocUp cannot see. If you do not rewrite it, record that the data
   remains.
4. **Build the affected versions again**, and check that the content is gone
   from the result.
5. **Remove the older builds that still hold it.** DocUp keeps 3 builds of each
   version by default, so the previous build is still on disk until it ages
   out. [Storage, quotas and retention](storage.md) explains how.
6. **Record what you did**, beside the erasure record, so that an erasure whose
   content half was never done does not read as complete.

### Analytics cannot be erased, by design

Page views, searches and page feedback carry a **visitor hash**, made with a
random value that DocUp destroys every 24 hours. After that, nothing is left to
find a person's rows by: not for you, and not for anyone with the database.

That is the purpose of the design. Analytics that could be traced to a person
would need consent, retention and erasure of their own. Analytics that cannot be
traced are only counts. It is also why the value **must** be destroyed, rather
than kept in case it is needed later: once it is kept, none of this holds.

### Backups

Backups are not rewritten. They are "beyond use", as the UK Information
Commissioner's Office puts it: nobody searches them or restores single records
from them, and newer backups replace them. **So the time you keep backups for
is how long erased data can survive in them.**

### Items deleted in the dashboard

Anything deleted in the dashboard stays recoverable for 30 days, then a
scheduled job **removes it for good, and you cannot turn that job off**. So a
dashboard delete takes up to 30 days to become permanent, while `docup:erase`
erases at once.

## Retention

Every retention period in DocUp is set in one place, and each has a minimum and
a maximum. To see the periods in force:

```bash
docker compose exec app php artisan docup:retention:report
```

Add `--json` for output a program can read. For each of the twenty-six
**retention classes**, the report shows the period in force, its limits, the
setting that changes it, and the job that deletes what is older. Three things
about the report are worth knowing:

- **A period outside its limits is clamped, and reported.** Set analytics
  retention to ten years, and you get 25 months and a `docup:doctor` finding.
- **A value that is not a number falls back to the default**, never to the
  minimum. `DOCUP_ANALYTICS_RETENTION_DAYS=ninety` gives you 90 days and a
  finding, not one day.
- **A class no job deletes from is listed as deleted by nothing**, and the
  command exits with an error, because a period that nothing enforces would be a
  false promise. Today there is none.

Each class has exactly one owner, and eight owners share the twenty-six classes.
`docup:purge` owns most of them. Five other commands delete beside the data they
produce, the maintenance account removes old audit log entries, and the log
channel rotates itself. The scheduler runs all of them.

The defaults are below. The report shows what your settings put in force.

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
| `preview_idle` | 30 days | 7 – 365 days | `docup:previews:purge` | `version_previews` |
| `quarantined_objects` | 14 days | 7 – 90 days | `docup:purge` | `gc_candidates` |
| `manifest_revisions` | last 20 revisions | at least 2 revisions | `docup:purge` | `project_version_manifests` |
| `domain_verification_events` | 400 days | at least 90 days | `docup:domains:verify --purge` | `domain_verification_events` |
| `domain_tombstones` | 90 days | 30 – 365 days | `docup:purge` | `domain_tombstones` |
| `soft_deleted_rows` | 30 days | 1 – 90 days | `docup:purge` | — |
| `application_logs` | 90 days | 7 – 400 days | `logging.channels.daily` | — |
| `notification_deliveries` | 90 days | 7 – 400 days | `docup:purge` | `notification_digest_items`, `notification_suppressions` |
| `webhook_deliveries` | 30 days | 7 – 90 days | `docup:webhooks:prune` | `webhook_deliveries`, `incoming_webhook_deliveries` |
| `agent_usage_hourly` | 90 days | 1 – 400 days | `docup:purge` | `agent_usage_hourly` |
| `oauth_grants` | 30 days | fixed | `docup:purge` | `oauth_grants`, `oauth_tokens` |
| `oauth_codes` | 10 minutes | at most 10 minutes | `docup:readers:maintain` | `oauth_authorization_codes` |
| `oauth_pending` | 60 minutes | fixed | `docup:readers:maintain` | `oauth_pending_authorizations` |
| `id_jag_replays` | 7 minutes | at most 7 minutes | `docup:readers:maintain` | `id_jag_replays` |
| `oauth_client_metadata` | 24 hours | at most 24 hours | `docup:readers:maintain` | `oauth_clients` |
| `invitations` | 30 days | 1 – 400 days | `docup:purge` | `invitations` |

<!-- END GENERATED: retention-owners -->

**Manifest revisions** are the record of what each publication was made of.
DocUp keeps the last 20 for each version, and three more whatever their age: the
one being served, the one it replaced, and the one a rollback would return to.

The `daily` log channel owns its own retention: it keeps one file a day, and
deletes the oldest once they pass the application log period. The copy written
to standard error is kept by your container log driver, which DocUp does not
configure.

### What AI agents leave behind

DocUp counts what AI agents do by the hour: how many requests, for whom, through
which application, in which project. 🛑 It never records what they asked in those
counts. They are kept for 90 days, and `DOCUP_AGENT_USAGE_RETENTION_DAYS`
changes that.

A connection a person made is deleted 30 days after it ends, with its tokens. The
audit log keeps the record that it existed and how it ended.

Both belong to the person. `docup:dsar:export` includes them, and `docup:erase`
ends the person's connections at once and deletes them and the counts.

### The audit log

The audit log is the one class the application itself cannot delete from. After
the [append-only step](installing.md#step-6-make-the-audit-log-append-only), its
database account can only add and read audit entries, and cannot remove the
protection either. `docup:doctor` fails until both of that step's scripts have
run.

So a separate maintenance account, `docup_maintenance`, deletes old entries. Only
the scheduler has its password. `docup:partitions:maintain` removes audit entries
older than the retention period: 400 days by default, and never less than 365.
`docup:retention:report` names it as the owner.

🛑 Each removal is recorded in the log first. Before it removes anything, the job
adds a signed checkpoint to each affected chain. The checkpoint names the last
entry it will remove. `docup:audit:verify` accepts a chain that starts part-way only where such
a checkpoint matches exactly, and reports any other missing start as deleted
history. A checkpoint written without the audit key fails its own check. [The
audit log](audit.md) explains the chain.

### The class you cannot turn off

`soft_deleted_rows` is the only class you cannot switch off. It sets the longest
a dashboard delete can take to become permanent. If the final removal could be
turned off, "deleted" would mean "hidden", and the erasure described on this page
would not be a promise.

## What DocUp sends to anyone

Nothing, by default. Three separate choices can change that: telemetry, the
security-advisory check, and error reporting to Sentry.

### Telemetry

**Telemetry** is an anonymous weekly report about the installation. It is off
unless you set both `DOCUP_TELEMETRY=true` and `DOCUP_TELEMETRY_ENDPOINT`. There
is no default endpoint, on purpose: with one, setting a single variable would
start sending data to a host you never chose.

🛑 **Telemetry will never decide whether a feature works.** No feature, limit,
warning or reminder depends on whether you send it. One class reads the setting,
and a test fails DocUp's build if a second one appears, so this is a property of
the code, not only a sentence on this page.

To see exactly what would be sent from your installation:

```bash
docker compose exec app php artisan docup:telemetry
```

It is one report: a release identifier, the PHP and MySQL versions, project and
version counts in ranges, and the kinds of driver in use. It holds no
hostnames, domains, email addresses, project names or organisation names, and
**no installation identifier**, so two reports cannot be joined into a history of
one site.

Counts are given as ranges, such as `"6-20"`, because an exact count is a
fingerprint. Eleven projects, four versions and a particular set of drivers can
pick out one installation from all the others, which anonymous telemetry must
never do.

A test proves this. It builds an installation with an organisation name, a
project, a person's email address and a custom domain, and fails if any of them
appears anywhere in the report.

### The security-advisory check

The **security-advisory check** tells you when the version you run has a known
vulnerability, so it is worth more than telemetry, and `docup:doctor` recommends
it. To turn it on, set `DOCUP_ADVISORY_CHECK=true` and `DOCUP_ADVISORY_ENDPOINT`.

Its cost: the check reveals **your installation's IP address and its version**
to whoever serves the advisories. The version is sent as the `release` query
parameter. It sends nothing else. It is a plain `GET` request, so there is no
content to get wrong.

It runs every day. `docup:doctor` reports what the last run found: a failure
that names each advisory for your release, or a warning when the check could
not complete, for example because the address answered with something other
than an advisory list, or because your installation names no release. To run it
now:

```bash
docker compose exec app php artisan docup:telemetry --advisories
```

Both settings are feature flags, so the audit log records turning either one on
or off, as `feature_flag.telemetry.enabled` and the like. The scheduler checks
the settings every hour and records a change within the hour. It sends
telemetry weekly and checks for advisories daily.
With both off, both scheduled jobs do nothing and succeed.

### Error reports to Sentry

**Error reporting** sends each unhandled error to a Sentry project you name. It
is off unless you set `DOCUP_SENTRY_DSN`, and the dashboard's browser errors
need their own setting, `DOCUP_SENTRY_BROWSER_DSN`.

A report holds the error, its stack trace and the route it happened on. DocUp
removes credentials, email addresses, query strings, cookies, form values, IP
addresses and who was signed in before it leaves, and pages readers see never
load Sentry. [Report errors to Sentry](error-reporting.md) lists exactly what
is sent and what never is.

## Next steps

- [The audit log](audit.md): what it records, and how to prove nobody altered
  it.
- [Storage, quotas and retention](storage.md): free space and remove old builds.
- [Analytics and page feedback](analytics.md): what readers' visits record.
- [Back up and restore](backup.md): backups, and how long they keep erased data.
