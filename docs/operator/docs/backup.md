<!--
SPDX-FileCopyrightText: 2026 The DocUp contributors
SPDX-License-Identifier: Apache-2.0
-->

# Back up and restore

Back up a DocUp installation, schedule backups, and restore one, on the same
host or a new one. A backup nobody has restored is not a backup, so DocUp tests
its own. On every push, CI backs up a sample installation, restores it into an
empty database, and compares every table and every file. If that job passed, the
commands on this page worked that day.

## What a backup holds

| Part | Where it goes |
|---|---|
| The built documentation | Copied into the backup |
| Theme files, such as logos and fonts | Copied into the backup |
| Every database row | `database.sql`, in the backup |
| The grant signing keys | In the database dump, encrypted |
| Certificates and ACME account keys | In the database dump, encrypted |
| The key that seals each record | In the database dump, encrypted |
| `APP_KEY`, `APP_PREVIOUS_KEYS` and `DOCUP_AUDIT_KEY` | **Not in the backup: you keep these** |
| The search index | In the database dump with the default MySQL search; not backed up with Meilisearch. Rebuild it after a restore either way |
| Cached build pieces and compiled theme CSS | Not backed up: DocUp rebuilds them |

`docup:backup` prints this table every time it runs, with what losing each key
would cost.

### 🛑 Your keys are not in the backup

Everything sealed in the database dump is unreadable without `APP_KEY`: identity
provider secrets, certificate keys, webhook secrets, private build variables and
two-step sign-in secrets. [Keys, escrow and rotation](keys.md#what-gets-rotated)
has the full list. A backup that held both those secrets and the key that opens
them would give everything away to anyone who stole it. And a backup is the copy
that leaves the building.

So the backup records a **key check value** for each key instead: a one-way
fingerprint that lets a restore prove it has the right key, without the backup
ever holding the key. Keep the keys with your other secrets, such as in a
password manager or a key management service, never in the backup directory.

🛑 **If you lose `APP_KEY`, every sealed secret is gone.** Nothing recovers them.
Instead, you replace each one, as [When `APP_KEY` is genuinely
gone](keys.md#when-app_key-is-genuinely-gone) describes, and the restore tells you which
records are affected.

## Take a backup

```bash
docker compose exec app php artisan docup:backup
```

Without `--destination`, the backup goes into the `backups` volume, at
`/var/lib/docup/backups` in the container, in a folder named after the time it
started, in UTC.

`docup:backup` always dumps the database **first**, from one consistent
moment, and copies the built documentation after it. Versions name the builds
they serve, so every build the dump names is already on disk when the copy
starts, even one published while the backup runs. A restore goes the other
way: the builds first, then the database that names them. A database restored
without its builds would answer every request and check access correctly, then
serve a 404 page for everything, with nothing in any log saying why.

Two more things it does:

- **It keeps each file's date**, which is when its build was published. The web
  server tells browsers and CDNs "nothing has changed" from that date, so losing
  the dates would make every reader download everything again. If you copy the
  files yourself, use a tool that keeps dates: `rsync -a`, `cp -a` or `tar`.
- **It records a fingerprint of the file list and sizes**, which catches a
  missing, extra or cut-short file. Add `--checksums` to record a SHA-256 for
  every file as well. That reads every file, so it is off by default.

## Schedule backups

DocUp deliberately schedules no backups. How often, how long to keep them and
where to put them are your decisions. A default that wrote a gigabyte a night to
the same disk as the database would be worse than none. Add a cron job on the
host, with your own retention:

```text
15 2 * * *  cd /srv/docup && docker compose exec -T app php artisan docup:backup
```

`/srv/docup` stands for the directory you cloned DocUp into. `-T` is there
because cron gives the job no terminal. The line has no `date` command, because
cron turns every unescaped `%` into a new line, so a `date -u +%Y%m%d` in a
crontab runs a different command from the one you tested.

🛑 **The `backups` volume is on the same disk as the database.** It outlives the
containers, but not the disk. Mount a host directory over it, on another disk if
you have one, in a `compose.override.yaml` beside `compose.yaml`:

```yaml
services:
  app:
    volumes:
      - /srv/docup-backups:/var/lib/docup/backups
```

The application runs as uid 33, so give it the directory with
`sudo chown 33:33 /srv/docup-backups`. Any other path you give `--destination`
or `--source` is a path inside the container, and needs a mount like this one.
Without one, the command fails, because the container's own file system is
read-only.

Keep enough backups to outlast the time it takes someone to notice a problem.
That is longer than you think.

## Restore a backup

`docup:restore` checks the backup first, and **stops**. Nothing changes until
you add `--confirm`. To check a backup:

```bash
docker compose exec app php artisan docup:restore --source=/var/lib/docup/backups/20261208T021500Z
```

The checks answer, before anything is touched:

- **Is the backup complete?** The manifest is written **last**, so a folder
  without one holds a backup that stopped part-way.
- **Is this installation's `APP_KEY` the key that sealed the backup's secrets?**
- **Is the database dump the size, and does it have the fingerprint, the
  manifest recorded?**
- **Is every file present, at its recorded size?**
- **What is already in the database?**
- **Can the account the restore runs as recreate the tables?**

🛑 A wrong `APP_KEY` is the failure these checks exist for. It restores every row
perfectly, and the dashboard loads. Nothing seems wrong until a build fails to
fetch a repository weeks later, by which time the right key might be gone.

### 🛑 Stop serving while the restore runs

The restore replaces the tables one at a time. A reader whose request arrives
part way through can be answered from a half-restored database. Stop the edge
first, and start it again once the restore has finished:

```bash
docker compose stop caddy
```

When the restore has finished, DocUp moves every project's access counters
past where they stood before, and empties its cache. Every reader grant issued
before the restore stops working at once, and readers sign in again.

🛑 **Anything revoked since the backup was taken is live again.** That includes
API tokens, share links, reader sessions, removed accounts and changed access
rules. Revoke them again after the restore.

### 🛑 Restore as the database's owner

A restore drops and recreates every table. Since the [append-only
step](installing.md#step-6-make-the-audit-log-append-only), the application's
own database account cannot do that, so the checks fail on **Database account**
and nothing is touched. Run the confirmed restore as the database's owner, as
an upgrade is run:

```bash
DB_USERNAME=root DB_PASSWORD="$(docker compose exec -T db printenv MYSQL_ROOT_PASSWORD)" \
    docker compose exec -e DB_USERNAME -e DB_PASSWORD app \
    php artisan docup:restore --source=/var/lib/docup/backups/20261208T021500Z --confirm
```

Run as the owner, the restore also recreates the audit log's append-only
triggers. Then run both scripts of the [append-only
step](installing.md#step-6-make-the-audit-log-append-only) again. A restore
does not bring back the maintenance account or the application account's
restrictions, because MySQL keeps accounts outside the database being restored.
On a new server, the application's account starts with every privilege.

### If the append-only triggers were not restored

A restore run as the application's own account restores the data and **not** the
triggers. Creating a trigger needs the `SUPER` privilege while binary logging is
on, and that account must never hold `SUPER`. The restore says so,
and exits with an error:

```text
the append-only control was NOT restored
    SQLSTATE[HY000]: ... You do not have the SUPER privilege ...
```

The audit log is then present, but can be changed, until you fix it.
`docup:doctor` reports the same problem. To fix it, run the first append-only
script as the database's administrator:

```bash
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" docup' < deploy/mysql/init/10-audit-append-only.sql
```

It is safe to run again, and it also recreates the maintenance account, which a
restore does not bring back. Prefer it to copying the trigger section out of
`database.sql` by hand.

## Restore to a different hostname

A backup can move to a new host, but the installation's identity is tied to
where it lived. Five things need a decision, not a copy:

1. **Set the new hostnames first.** Set `DOCUP_APP_HOST`, `DOCUP_DOCS_APEX` and
   `DOCUP_ASSET_HOST` before you restore, because the documentation apex is part
   of every full address DocUp writes.
2. **Verify custom domains again.** Every domain keeps its hostname and loses its
   proof, on purpose: a copy of an installation must never be a claim on a
   hostname. Once DNS points at the new host, verify each domain with
   `docup:domains:verify`.
3. **Certificates are issued again.** The edge's own certificate store is not in
   the backup. Uploaded certificates are, and are still valid for their old names,
   but a new name needs a new certificate.
4. **Rotate the grant keys.** Grants belong to the documentation apex, so run
   `docup:readers:rotate` twice, a minute apart. The first run publishes a new
   key and the second starts signing with it. Grants signed with the old key
   still verify until they expire, ten minutes at most.
5. **Rebuild the search index** with `docup:search-index`. The cached build
   pieces and theme CSS rebuild themselves.

Then run `docup:doctor`, to check that the installation is consistent in its new
home.

## Next steps

- [Keys, escrow and rotation](keys.md): keep the keys a backup does not hold.
- [Upgrade DocUp](upgrading.md): take a backup before every upgrade.
- [Migrate to and from DocUp](migrating.md): move one project rather than the
  whole installation.
