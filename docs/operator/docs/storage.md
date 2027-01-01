# Storage, quotas and retention

How DocUp limits what each organisation and project can store, how long it
keeps each kind of data, and how it reclaims space. This page covers quotas,
retention, reclaiming the space old builds use, and the database partitions
that hold the audit and access-decision logs.

## Quotas

DocUp enforces each quota when something is written, never by a count at
night. A refusal carries its own identifier, so a script can act on it.

| Setting | What it limits | Default | Refusal |
|---|---|---|---|
| `DOCUP_QUOTA_ORG_ARTIFACT_BYTES` | Bytes of built documentation for each organisation, checked when a build arrives | No limit | `contract.quota_exceeded` |
| `DOCUP_QUOTA_VERSIONS_PER_PROJECT` | Versions in each project, checked when one is created | No limit | `version.quota_exceeded` |
| `DOCUP_QUOTA_REDIRECTS_PER_PROJECT` | Redirect rules in each project, at most 500 | 200 | `redirect.too_many_rules` |
| `DOCUP_QUOTA_DOMAINS_PER_PROJECT` | Hostnames each project is served on | No limit | `domain.quota_exceeded` |
| `DOCUP_QUOTA_PROJECTS_PER_ORGANISATION` | Live projects in each organisation | No limit | `project.quota_exceeded` |

A few details:

- **A full project gains no version from a new branch or tag either.** DocUp
  skips it, and records a `version.quota_exceeded` audit entry naming it, so a
  push that builds nothing has a reason on record.
- **Pull-request previews count towards the version limit, but are never
  refused**, because each one closes within seven days.
- **A project served on one hostname at a second path is not a second domain.**
- **A deleted project frees its place.**
- **The redirect API's `limits.max_rules_per_project`** reports the redirect
  limit this installation enforces.

## Retention

Each kind of data has its own retention period, and the scheduler removes data
past its period every night. To see every period in force, the setting that
changes it, and the job that removes it:

```bash
docker compose exec app php artisan docup:retention:report
```

[Data protection and retention](data-protection.md#retention) explains each
retention class, and its limits.

Audit entries are removed by dropping a whole partition rather than deleting
rows, which is why the audit log's append-only protection does not get in the
way.

## Reclaim space from old builds

Built documentation is the biggest thing an installation stores. Almost all of
it is history: builds that newer ones replaced, of versions still published. `docup:purge` reclaims that space in **four steps**, and each step
answers a different question.

To see what it would do, without changing anything:

```bash
docker compose exec app php artisan docup:purge --dry-run
```

The scheduler runs it every night. Its report looks like this:

```text
  artifact collection (two-phase, with quarantine)
        failed discarded             3  exempt from the floor and the quarantine (41.2 MiB)
        quarantine expired           7  grace elapsed; destroyed (1.1 GiB)
        marked                      12  phase one: observed unreferenced
        swept                        9  phase two: moved to quarantine (780.4 MiB)
        theme asset files            2  no theme_assets row names them; deleted
```

| Line | The question it answers |
|---|---|
| `failed discarded` | How much space is wasted on builds that never published? |
| `quarantine expired` | What left the installation for good last night? |
| `marked` | What is proposed for removal? |
| `swept` | What stopped being served last night, and can still be brought back? |
| `theme asset files` | Which uploaded logos, favicons and fonts left with a purged project or organisation? |

A theme asset file is deleted once no project, organisation or installation
theme names it, and only when it is more than a day old, so an upload in
progress is never collected. It does not pass through quarantine: it is gone
when the line counts it.

A step that spared a build it had proposed also prints `N released`: a build
that became live again. One or two is the design working.

🛑 **`marked` high, `swept` at zero and `released` high, night after night, is a
warning sign.** Something keeps publishing again exactly what DocUp keeps
proposing to remove, usually a scheduled rebuild of a version that has not
changed, and no space is ever reclaimed. A line that ends
`(incomplete: ceiling reached)` stopped at its limit of 500 builds for one
night. The next night continues with the ones after them, but several nights in a row means old builds pile up faster
than one night clears them.

### Why DocUp looks twice

A build must be seen unused **twice, a set time apart**, before anything moves.
Which build is live can change while DocUp is looking: a publish swaps the
version's pointer, and a rollback swaps it back. So a build that was unused when
DocUp read the table can be the published build a moment later.

One look could only be made safe by locking every version during a walk of the
whole store.
Two looks give the same safety with time instead, and
`DOCUP_GC_MARK_DWELL_HOURS` sets how much time.

A build is kept if **any** of these is true:

- **A version's current or previous publication uses it.** The previous one is
  what a rollback returns to. Readers do not get it, so it looks unused when it
  is not.
- **A component is pinned to it**, which is what a promoted release does, so
  that it can never change.
- **Any publication of a pinned version uses it.** A pin is what someone sets
  when they are unsure, so DocUp keeps more for it.
- **It is one of the newest copies** of its version and component that the
  `build_artifacts_retained` setting keeps.

### Quarantine, and how to get a build back

A sweep moves a build's files into `quarantine/<sweep_id>/builds/<build_id>/`,
beside `builds/` and outside what the web server serves. So a swept build stops
being served when it is swept, not when it is deleted, and a mistaken sweep can
be undone **as one unit**: one sweep, one move back.

After moving a build's files back, tell DocUp that it has them again. Until then,
no version can use the build:

```sql
UPDATE builds SET artifacts_removed_at = NULL WHERE id = UNHEX('<build>');
DELETE FROM gc_candidates WHERE build_id = UNHEX('<build>');
```

To see what is in quarantine, and until when:

```sql
-- One row per swept build; rows that share a sweep are one run.
SELECT HEX(sweep_id) AS sweep, HEX(build_id) AS build, bytes, grace_until
  FROM gc_candidates
 WHERE state = 'quarantined'
 ORDER BY grace_until;
```

🛑 **Lowering `DOCUP_QUARANTINE_GRACE_DAYS` does not shorten time already
given.** DocUp stores each build's deadline when it is swept, rather than
working it out from today's setting. Whoever lowers the setting does not know
what is in quarantine. Working the deadlines out again would destroy builds
someone still relied on, with nothing anywhere saying so.

### Failed builds are deleted at once

A **failed** build's files are deleted when it fails: no minimum age, no second
look and no quarantine. A failed build was never published, so nothing can point
at it, and the two looks have nothing to protect. The build log says so when it
happens. `docup:purge` also catches a build whose worker stopped between failing
and deleting.

### Files with no build are found too

If DocUp stops in the middle of storing a build (a crash or a restart), it can
leave a `builds/<id>/` folder that no build names. `docup:purge` looks for
these in the store itself and reports them. It moves one to quarantine once
nothing has been written to it for a day, and deletes it when the quarantine's
grace ends, as it does any other build. The report names the quarantine
folder, and you can move a folder back from it within the grace.

### Settings

| Setting | Default | What it sets |
|---|---|---|
| `DOCUP_GC_AGE_FLOOR_HOURS` | `24` | How old a finished build must be before it can be marked. Values below 24 are raised to 24. |
| `DOCUP_GC_MARK_DWELL_HOURS` | `24` | The time between the two looks. At least 1, because 0 would make the two looks one. |
| `DOCUP_QUARANTINE_GRACE_DAYS` | `14` | Days in quarantine before a build is deleted for good, from 7 to 90. |

The audit log records every sweep and every final deletion, as
`artifact.swept`, `artifact.quarantine_expired` and `artifact.failed_discarded`,
and `artifact.orphan_quarantined` and `artifact.orphan_expired` for files no
build named.
Each entry names the build, its size, the reason and the sweep. So the record of
what was destroyed outlives the rows that described it.

## Partitions

Two database tables are split into partitions by date: `audit_events` by month,
and `access_decisions` by day. DocUp keeps partitions ready well ahead of today,
fourteen months and sixty days respectively, and each table ends in a catch-all
partition called `pmax`.

Without the catch-all, a row dated past the last partition would be **refused**.
For `audit_events`, that would stop the dashboard accepting changes, because
every audited change writes its audit entry in the same transaction. With the
catch-all, the same lapse degrades instead: rows pile into one partition, nothing
looks wrong, and old entries can no longer be removed by month.

So something must keep the partitions ahead of today, and tell you when it could
not. A job does that every night at 02:40 UTC, twenty minutes before the job
that drops old partitions. On a healthy installation, it changes nothing. To run
it yourself:

```bash
docker compose exec app php artisan docup:partitions:maintain
docker compose exec app php artisan docup:partitions:maintain --dry-run
docker compose exec app php artisan docup:partitions:maintain --json
```

`--dry-run` shows what it would do, including the exact SQL.

### Why the job sometimes refuses

Adding partitions means splitting the catch-all, and putting a new one at the
end. MySQL cannot do that without a lock: it blocks writes to the table for as
long as copying the catch-all takes.

While `pmax` is **empty**, there is nothing to copy, so the job goes ahead. Once
rows have landed in it, the same change copies all of them, with writes blocked
on one of DocUp's busiest tables. So the job stops, exits with an error, and
says why:

```text
rows have landed in access_decisions.pmax, so topping the horizon up now
would copy them with writes blocked. Run it inside a maintenance window with
--rebuild, or clear the backlog first
```

To let it go ahead, either put the installation in maintenance mode, which the
job takes as permission, or run it with `--rebuild` at a quiet time you have
arranged. [Running DocUp](operations.md#the-maintenance-window)
explains maintenance windows.

### What `docup:doctor` reports

| Report | What it means |
|---|---|
| `N partitions, covered to DATE, catch-all empty` | Healthy. |
| `no partition covers beyond DATE` | The partitions do not reach far enough ahead. The nightly job will fix it. |
| `rows have landed in pmax` | Some rows are outside every dated partition, and **cannot be removed by retention**. |
| `no pmax catch-all partition` | A **failure**: a row past the last partition will be refused. |
| `partitions missing below coverage` | SQL written by hand has left a gap. A person needs to fix this one. |

🛑 A missing catch-all is the only failure in that list, rather than a warning.
It is also the only one the job will not fix for you, because adding one means
reorganising a partition that holds live rows. Nothing starts that on your
behalf.

## Scan built documentation for malware

DocUp does not scan documentation for malware. It refuses an archive with an
entry of an unknown type, runs nothing it serves, and serves every file with
`X-Content-Type-Options: nosniff`. If a repository you build from is
compromised, DocUp still serves whatever that repository produced.

If you need a malware scan, run one on the storage:

- **Local storage (the default).** Built documentation is in the `artifacts`
  volume, mounted at `/var/lib/docup/artifacts`. Point a scanner at the
  volume's directory on the host.
- **Object storage (`DOCUP_ARTIFACT_DRIVER=s3`).** Use your provider's
  bucket scanning. It sees each build as DocUp writes it.

A scanner that deletes or quarantines a file breaks that build's pages. Set it
to report, and remove a bad build by publishing a good one.

## Next steps

- [Data protection and retention](data-protection.md): the retention classes,
  and what DocUp holds about people.
- [Monitoring](monitoring.md): the logs and metrics that show storage problems.
- [Back up and restore](backup.md): what a backup holds.
