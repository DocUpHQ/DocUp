# The audit log

DocUp records every administrative and security action in an audit log that the
application cannot change. This page covers what the log records, how to read
and export it, why one installation step is manual, and how to prove that nobody
altered the log.

## What the audit log records

The audit log records who did what, and when: every change to a project,
version, domain, role, token or access setting, every sign-in method created,
every export, and every emergency read. Each entry is linked to the one before it
by a hash, and DocUp signs the latest entry once a day, so a changed or deleted
entry can be detected.

DocUp keeps entries for 400 days by default, set with
`DOCUP_AUDIT_RETENTION_DAYS`, and never fewer than 365.

## Read the audit log

In the dashboard's sidebar, select **Audit log** to see everything that changed
in the organisation, newest first. Under **Show only**, you can choose a date
range, or an **Action**: an action's name, or the start of one, such as `token`
for every token event. Nobody can change an entry. Entries are removed once
they are older than the retention period above.

Anyone with the `audit.read` capability can read it. [Roles and
capabilities](roles.md) lists the roles that have it.

## Export the audit log

The installation's security administrator can export the whole log, for an
auditor or an archive:

1. In the dashboard's sidebar, under **Installation**, select **Audit export**.
2. To export part of the log, enter **From** and **Up to, not including**
   dates, in UTC. Leave both empty for the whole log.
3. Select **Request export**.

The export is written in the background, and appears under **Exports** as
**Ready** when it is done. Select **Download**. DocUp deletes the file after a
few days, set by `DOCUP_AUDIT_EXPORT_RETENTION_DAYS`, and records both the request
and the download in the log itself. If the installation can send email, you are
also told by email.

From the command line, `docup:audit:export` writes the log as NDJSON, one entry
per line:

```bash
docker compose exec -T app php artisan docup:audit:export --from=2026-12-01 > audit.ndjson
```

With `--organisation`, the export holds that organisation's entries and its
own daily signatures only, so you can give it to that organisation. A
`--from` or `--to` limits the signatures to the same days.

## Why the append-only step is manual

[Install DocUp](installing.md#step-6-make-the-audit-log-append-only) has one
step you run by hand: the scripts that make the audit log append-only. Neither
the installer nor the application can run them, because both ways of doing it
need privileges the application must never hold:

- **A table-level `REVOKE`** needs a table-level `GRANT` to take away from, and
  MySQL 8 can only take away privileges for a whole schema. So "everything on
  `docup.*` except `UPDATE` on `audit_events`" cannot be expressed.
- **`CREATE TRIGGER`** requires the `SUPER` privilege while binary logging is
  on.

The step also cannot run when the database is first created, although the stack
tries: at that point the audit tables do not exist yet. So the stack starts
anyway, and `docup:doctor` fails until you run the scripts yourself.

Together, the two scripts protect the log in two ways:

- **The triggers stop `UPDATE` and `DELETE`**, which is how a log is quietly
  rewritten.
- **The second script stops `ALTER TABLE … DROP PARTITION`, `TRUNCATE`,
  `DROP TABLE` and `DROP TRIGGER`**, which is how a log is removed without a
  trigger ever firing, and how the triggers themselves would go.

Each of those statements fails for the application's database account, with
MySQL's own permission error, 1142.

The cost is that the application's account can no longer change the schema, so
it cannot migrate. `docup:upgrade --confirm` and `docup:restore --confirm` stop
before they start. They tell you to run them as the database's owner, as
[Upgrade DocUp](upgrading.md#run-it-as-the-databases-owner) and [Back up and
restore](backup.md) describe. The scheduled removal of old audit entries runs as
a separate maintenance account, `docup_maintenance`, the only account that can
drop an audit partition or delete a signature.

The step does not protect against someone who can read `.env` on the host, which
holds every password. Keep it readable by you alone, with `chmod 600 .env`.

## Prove that nobody altered the log

Two commands answer two different questions, and the difference matters.

`docup:audit:verify` walks each chain of entries, recomputes every entry's HMAC,
and checks the daily signatures. It answers: **is this log consistent with
itself?**

```bash
docker compose exec app php artisan docup:audit:verify
```

The scheduler signs each finished day once a night with `docup:audit:anchor`.
After an outage, the next run signs every day it missed, back to the last day
signed. `docup:doctor` warns when the newest signature is more than two days
old, because a day with no signature is a day that could be rewritten
unnoticed.

That is a narrower question than it looks. Someone who holds the database
**and** `DOCUP_AUDIT_KEY` could rewrite an entry, recompute every hash after it,
and sign the day again with the real key, and `docup:audit:verify` would still
pass. The append-only triggers stop the **application**, not a database
administrator who can drop a trigger.

So keep a second copy of each day's signature somewhere else:

```dotenv
DOCUP_AUDIT_ANCHOR_DIGEST=/var/lib/docup/audit/anchors.jsonl
```

Use that path, or another inside `/var/lib/docup/audit`. The containers' root
filesystem is read-only, and that folder is the `audit-digest` volume, which
both the scheduler (which writes the file) and `app` (where you run
`docup:audit:verify`) mount.

`docup:audit:anchor` then writes each day's signed head to that file, as well
as to the database. Each line is short JSON that names the hash of the line
before it, so a deleted line shows from the file alone. `docup:audit:verify`
then compares the two copies, in both directions:

| What it finds | What it means |
|---|---|
| `anchor disagrees with the digest` | The same day was signed with two different heads, so one of the two copies was rewritten. |
| `anchor missing from the database` | The file has a signature the database no longer does, so a signature was deleted. |
| `anchor not in the digest` | Either the file was not set up or not writable that day, or a row was added straight into the table. The next nightly `docup:audit:anchor` writes it into the file, marked as late, and it stops failing. |
| `digest chain broken` | Someone edited the file itself. |

If you set up the file after DocUp has been running, or it could not be written
for a while, the next `docup:audit:anchor` writes the missing days into it and
marks those lines as late. `docup:audit:verify` then passes and adds a note with
the number of late lines. A late line records the database as it was when the
line was written, not as it was on the day it names, so it cannot show a change
made before then. If the file cannot be written, `docup:audit:anchor` still
anchors every chain in the database, then fails, and the next run fills the gap.

🛑 **Put the file where the database server cannot write to it, and copy it off
the host.** On a single host, the database and the file share a disk, and
anyone who reaches one reaches the other. That installation has a tidier record
than before, not an independent one. `docup:doctor` reports which kind you have.
It warns when no file is set up at all, so that a passing `audit:verify` does
not seem to prove more than it does.

DocUp never uses the file to decide whether the log is valid, only whether the
two copies agree. Losing the file loses that comparison, and nothing else.

### Events written at the same moment

Releases up to 0.0.1 could write two events at the same place in a chain when two
people made changes at once, and `docup:audit:verify` reported them as a broken
link. Nothing had been altered. It now checks that both events are signed with
your key and link to the event before them, and prints a note:

```text
  note  2 events an older version wrote at the same moment as another. Each is signed and unaltered.
```

Changes in one organisation are now written one after another. If a change is
refused because it could not acquire the audit chain lock, another change has
been left unfinished for more than five seconds: try again, and if it keeps
happening, look for the open transaction with `SHOW PROCESSLIST` in MySQL.

### The audit key cannot be replaced

DocUp does **not** support replacing `DOCUP_AUDIT_KEY`, because entries signed
with the old key must still verify. `docup:keys:rotate`
covers `APP_KEY` and the secrets it seals, not the audit key. Treat
`DOCUP_AUDIT_KEY` as permanent for the life of the installation, and back it up
accordingly, as [Keys, escrow and rotation](keys.md) describes.

## Next steps

- [Keys, escrow and rotation](keys.md): back up the audit key.
- [Monitoring](monitoring.md#what-gets-logged-and-where-it-goes): how the audit
  log differs from DocUp's other logs.
- [Data protection and retention](data-protection.md): what erasing a person
  does to the audit log.
