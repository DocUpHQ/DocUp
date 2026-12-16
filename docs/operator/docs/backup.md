<!--
SPDX-FileCopyrightText: 2026 The DocUp contributors
SPDX-License-Identifier: Apache-2.0
-->

# Backup and restore

Two commands, and one sentence worth reading before either of them.

> A backup nobody has restored is not a backup.

DocUp proves that sentence about itself on every push: CI takes a backup of a
seeded installation, restores it into an empty schema, and compares every table
and every artifact byte. If that job is green, the commands on this page worked
this morning.

## What a backup contains

```
docup:backup --destination=/mnt/backups/2026-12-08
```

The set is **not obvious**, which is the reason this command exists rather than
a line in your snapshot tool's configuration:

| Member | Where it is |
|---|---|
| the artifact tree | copied into the archive |
| theme assets | copied into the archive |
| every database row | `database.sql` in the archive |
| the Ed25519 grant keypair | in the dump, encrypted |
| certificates and ACME account keys | in the dump, encrypted |
| per-record data keys | in the dump, encrypted |
| `APP_KEY`, `APP_PREVIOUS_KEYS`, `DOCUP_AUDIT_KEY` | **you hold these** |
| the search index, the fragment cache, compiled theme CSS | not backed up — rebuilt |

`docup:backup` prints that table on every run, and prints what losing each key
costs underneath it.

### 🛑 The archive does not contain your keys

Everything sealed in the dump is unreadable without `APP_KEY`: provider secrets,
certificate and ACME account keys, webhook secrets, private build variables and
two-step sign-in secrets ([the full list](keys.md#what-gets-rotated)). An archive
carrying both the ciphertext and the key that unwraps it is a single object whose
theft is total compromise — and a backup is the copy that leaves the building.

So the archive records a **key check value** for each key instead: a one-way
fingerprint that proves a restore has the right key without the archive ever
holding it. Keep the keys themselves wherever you keep your other secrets — a
password manager, a sealed envelope, your KMS. Not in the backup directory.

⚠️ **If you lose `APP_KEY`, all of them are gone.** No procedure recovers them.
What you do instead is replace each one, family by family
([when `APP_KEY` is genuinely gone](keys.md#when-app_key-is-genuinely-gone)); the
restore tells you which rows are affected.

### Artifacts before the database, always

The command does this for you, and it matters enough to explain. Version rows
reference build identifiers. Restore the database first and, until the artifacts
land, every request resolves correctly, authorises correctly, and then 404s at
the edge — with nothing in any log saying anything is wrong.

### File dates

Both commands keep each artifact's date, which is when its build was published.
The web server tells browsers and CDNs "nothing has changed" from that date, so
a restore that lost it would make every reader download everything again. If you
copy the artifact tree yourself, use a tool that keeps dates: `rsync -a`,
`cp -a` or `tar`.

### Checksums

`--checksums` records a SHA-256 for every file. It costs a complete read of the
artifact tree, so it is off by default; the manifest always records a digest over
the file list and sizes, which catches a missing, extra or truncated file.

## Restoring

`docup:restore` runs its pre-flight checks and **stops**. Nothing is written
until you pass `--confirm`.

```
docup:restore --source=/mnt/backups/2026-12-08
docup:restore --source=/mnt/backups/2026-12-08 --confirm
```

The pre-flight is the point of the command. It answers, before anything is
touched:

- is this a complete backup? (the manifest is written **last**, so a directory
  without one holds an interrupted backup)
- is `APP_KEY` here the key that sealed those rows?
- is the dump the size and digest the manifest recorded?
- is every artifact file present, at the length it had?
- what is already in the target schema?
- can the account it runs as recreate that schema?

🛑 A wrong `APP_KEY` is the failure this exists for. It restores every row
perfectly. The dashboard loads. Nothing is wrong until a build fails to clone
weeks later, by which time the correct key may be gone.

### 🛑 Restore as the database's owner

A restore drops and recreates every table in the dump. Once
`30-application-principal.sql` is applied, the application's own account
cannot do that (SPEC 8.22.1), so the pre-flight fails on **Database account**
and nothing is touched. Run the confirming restore as the owner, exactly as an
upgrade is run ([Upgrading](upgrading.md#run-it-as-the-databases-owner)):

```
DB_USERNAME=root DB_PASSWORD="$(docker compose exec -T db printenv MYSQL_ROOT_PASSWORD)" \
    docker compose exec -e DB_USERNAME -e DB_PASSWORD app \
    php artisan docup:restore --source=/mnt/backups/2026-12-08 --confirm
```

Run as root, the restore also recreates the triggers, which the section below
otherwise describes as missing. Then apply both hardening scripts again, as the
[one manual step](installing.md#the-one-manual-step) does at install. A restore
carries neither the maintenance account nor its grants, because MySQL keeps
accounts outside the schema being dumped, and on a new server the application's
account starts with ALL again.

### The append-only triggers

`audit_events` and `audit_anchors` carry triggers that refuse UPDATE and DELETE.
They are in the dump, and the restore tries to recreate them - but `CREATE
TRIGGER` needs `SUPER` while binary logging is on, and the application's database
user must never hold `SUPER`. So a restore run as the application user normally
restores the data and **not** the triggers, and says so:

```
the append-only control was NOT restored
    SQLSTATE[HY000]: ... You do not have the SUPER privilege ...
```

That is a real finding and `docup:restore` exits non-zero for it. The audit log
is present and it is mutable until you fix it. `docup:doctor` reports the same
gap, so an installation that stops here is told about it rather than quietly
keeping a forgeable log.

Fix it the same way the installation created them in the first place - as a
database administrator, with the file that ships in the repository:

```
mysql -u root -p docup < deploy/mysql/init/10-audit-append-only.sql
```

That file is idempotent and unqualified, so it applies to whichever schema you
point it at and is safe to run again. Prefer it to hand-picking the trigger
section out of `database.sql`: it also recreates the `docup_maintenance`
principal and its grants, which a restore does not carry either (MySQL accounts
live in `mysql.*`, outside the schema being dumped).

If you would rather have the restore do it in one pass, give the restore session
the privilege instead - `SET GLOBAL log_bin_trust_function_creators = 1` as an
administrator, run `docup:restore --confirm`, then set it back to `0`. The CI
restore drill takes this route, because it is the only one that proves the
dump's own trigger section is still correct. It is the less safe of the two on a
live server: while it is on, any account that can create a routine can do so
without `SUPER`.

## Restoring to a different hostname

The backup is portable; the identity of the installation is not. Five things are
tied to where it used to live, and each needs a decision rather than a copy.

1. **Set the new hostnames first.** `DOCUP_APP_HOST`, `DOCUP_DOCS_APEX` and
   `DOCUP_ASSET_HOST` in the new environment, before the restore. The
   documentation origin is part of every absolute URL DocUp emits.
2. **Custom domains arrive unverified.** Every row keeps its hostname and loses
   its proof, by design: a copy of a bundle must never be a claim on a hostname.
   Re-run verification per domain (`docup:domains:verify`) once DNS points at the
   new host.
3. **Certificates re-issue.** The edge's own ACME store is not in the backup.
   Uploaded and internally issued certificates are in the dump and still valid
   for their old names; a new name needs a new certificate.
4. **Reader grants rotate.** The Ed25519 keypair restores, but grants are scoped
   to the documentation origin. Rotate after the move
   (`docup:readers:rotate`), which invalidates in-flight grants rather than
   leaving them valid for an origin that no longer exists.
5. **Rebuild the derivable set.** `docup:search-index` per version; the fragment
   cache and theme CSS fill themselves.

Then run `docup:doctor`. It is the check that the installation is coherent in its
new home.

## Scheduling

Nothing in DocUp schedules a backup, deliberately: the right cadence, retention
and destination are an operator's decisions, and a default that wrote a
gigabyte a night to the same disk as the database would be worse than nothing.
A cron entry on the host and your own retention policy:

```
15 2 * * *  cd /srv/docup && docker compose exec -T app php artisan docup:backup
```

`/srv/docup` stands for the directory you cloned DocUp into. There is no
`docup` executable on the host: every command on this page is an Artisan
command inside the `app` container. `-T` is there because cron gives the job no
terminal.

Give it no `--destination`. Without one, `docup:backup` writes to
`DOCUP_BACKUP_ROOT` plus a UTC timestamp, so the line needs no `date`. That
matters because cron turns every unescaped `%` in a crontab line into a
newline, so `date -u +%Y%m%d` in a cron entry runs a different command from
the one you tested in a shell.

🛑 `DOCUP_BACKUP_ROOT` (`/var/lib/docup/backups`) is the `backups` volume in
`compose.yaml`. It outlives the containers, and it is on the same disk as the
database it is a backup of. Mount a host directory over it, on another disk if
you have one, with a `compose.override.yaml` beside `compose.yaml`:

```yaml
services:
  app:
    volumes:
      - /srv/docup-backups:/var/lib/docup/backups
```

The application runs as uid 33, so that directory has to be its own:
`sudo chown 33:33 /srv/docup-backups`.

Paths such as `/mnt/backups` in the examples above work the same way: they are
paths inside the container, and need a mount. Without one the command fails,
because the container's own filesystem is read-only.

Keep enough generations to outlive the time it takes somebody to notice a
problem. That is longer than you think.
