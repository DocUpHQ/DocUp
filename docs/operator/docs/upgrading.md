# Upgrading

DocUp upgrades forward only. There is no `migrate:rollback` path: if an upgrade
goes wrong you either fix forward or restore from backup
([Backup and restore](backup.md)). Everything on this page exists to make that
rare.

## The short version

Take a backup, check out the release you are upgrading to, start its images, then:

```
php artisan docup:backup --destination=/srv/docup/backups/$(date +%F)
php artisan docup:upgrade            # reports what it would do, changes nothing
php artisan docup:upgrade --confirm  # does it
```

[What is not here](#what-is-not-here) gives the whole order.

The first `docup:upgrade` is a **dry run**. That is the default on purpose: the
pre-flight checks are the useful part, and a command you type to find out what
would happen should not instead make it happen.

## What the pre-flight checks

`docup:upgrade` builds the whole plan before it changes anything. It reads the
statements your pending migrations would run — through the framework's own
pretend mechanism, so nothing is sent to the database — and classifies each one.

It **refuses**, and runs nothing, when:

| Refusal | Why it is fatal |
|---|---|
| This tree carries no release stamp | There is no version to upgrade to. A release tag carries its number in the `RELEASE` file at the root of the tree, and the release process refuses a tag the file does not match. Anywhere else the file says `unreleased`: a development tree is reinstalled, not upgraded. Check out a release tag. |
| The jump is wider than two minor versions | See [Supported jumps](#supported-jumps). |
| The jump is a major one, or backwards | Majors have their own upgrade notes. Backwards is a restore, not an upgrade. |
| An earlier upgrade never recorded an outcome | Something killed it part way, so the schema is in a state nothing has verified. Resolve that first. |
| A migration removes a column the release is not allowed to remove | See [The expand/contract rule](#the-expandcontract-rule). |
| The database account cannot change the schema | Deliberate once `30-application-principal.sql` is applied. See [Run it as the database's owner](#run-it-as-the-databases-owner). |

It **warns**, and lets you decide, when:

- a statement would take a lock on one of the hot tables, with a row estimate so
  you can judge how long that is likely to be;
- no previous release is recorded, which is normal the first time you run it;
- a migration could not be analysed at all (there is currently one, and it is
  declared in the source with its reason).

Add `--strict` to turn every warning into a refusal. That is what CI runs. You
should not normally need it.

## Supported jumps

**Any `1.x` to `1.y`, at most two minor versions apart.**

So from `1.4` you may go to `1.5` or `1.6`. You may not go straight to `1.7`:
upgrade to `1.6` first, then continue. Patch releases are always fine
(`1.4.0` → `1.4.9` is one hop).

The limit is not arbitrary. It is the same two-minor window as the deprecation
policy for the public contracts, and it has to be, because of the rule below: a
longer jump could skip over the release that stopped using a column and land on
the one that removes it.

Major upgrades (`1.x` → `2.y`) have their own upgrade path and their own
release notes. `docup:upgrade` refuses them and says so.

## The expand/contract rule

A release may not remove a column in the same release whose code stopped using
it. Removal happens at least **two minor versions later**.

The reason is rollback. Migrations are forward-only, so when you undo an upgrade
you check out the previous release and run its images — and **that code
runs against the new schema**. If the release that stopped reading a column
also dropped it, the previous release crashes on boot, and your only way back is a restore from backup,
which costs every write since the backup was taken.

With the rule in force, the previous release keeps working, so a rollback is
a checkout and a `docker compose up -d`, and not an incident.

This is enforced, not merely documented. Every removal is declared in
`App\Operations\ContractLedger` with the release that stopped using it and the
release that removes it, and CI fails on a removal that is not declared or whose
window is too short. At 1.0 the ledger is empty, because nothing has been
removed yet.

The same holds for the documents DocUp stores for itself: published
file lists, navigation, backups and sealed credentials. Each names its format,
and `App\Operations\StoredFormats` lists the release that first reads each one
and the release that first writes it, at least two minor versions apart. So the
release you go back to can read what the newer one wrote.

If DocUp does meet a format it does not know, it refuses the page with an error
and writes the reason to the log. It does not guess, because the part it cannot
read may be the part that says who may see the page. Run the newer release
again, or restore the backup you took before the upgrade.

### What this means for you

Nothing, if you upgrade one release at a time. It is a constraint on how DocUp
is built, and the benefit you get from it is that rolling back an upgrade works.

## Hot tables

Six tables are written on the serving or build path, so a lock on one of them is
felt by readers rather than merely being slow:

| Table | Why a lock is felt |
|---|---|
| `access_decisions` | Written on every authorisation decision. |
| `audit_events` | Written in the same transaction as every state change. |
| `search_documents` | Unpartitionable, and rebuilt to reclaim space. |
| `page_views` | Written by the reader beacon, so it follows traffic. |
| `builds` | Written throughout every build. |
| `build_steps` | One row per build step — the highest row count per build. |

When a pending statement would take a lock on one of these,
`docup:upgrade` names the table, the statement and roughly how many rows are in
it. If that number is large, plan the window accordingly.

## Metadata lock timeouts

`docup:upgrade` sets `lock_wait_timeout` to 30 seconds for its own session. You
can change it with `--lock-wait=`.

This matters more than it sounds. MySQL's default is a year. A migration that
cannot acquire its metadata lock — because some long-running query is holding
it — will wait, and **every later query against that table queues behind the
waiting migration**. One slow read turns one slow migration into a complete
outage of that table. Failing after 30 seconds turns the same event into a
failed upgrade you can retry.

If an upgrade fails with a lock timeout, find the long-running query
(`SHOW PROCESSLIST`), deal with it, and run the upgrade again.

## Maintenance mode

`docup:upgrade --confirm` opens a maintenance window itself, before it runs any
DDL, and closes it when the upgrade succeeds. 🛑 **Documentation keeps serving
throughout** — only the dashboard and the write API go down. See
[Maintenance mode](operations.md#maintenance-mode).

Two behaviours worth knowing:

- **If the upgrade fails, the window stays open.** That is deliberate. The
  schema is in a state nothing has verified, and letting the dashboard write to
  it is worse than leaving it unavailable. Readers are unaffected either way.
  Lift it yourself with `php artisan docup:maintenance off` once you are
  satisfied.
- **If you opened the window yourself before upgrading, DocUp leaves it open.**
  It only closes a window it opened.

## The upgrade log

Every run is recorded in `schema_releases`: the release, the release it came
from, how many migrations ran, and whether it succeeded.

A row still reading `running` means an upgrade started and never finished — a
killed container, a lost connection, an out-of-memory kill. `docup:upgrade`
refuses to start another upgrade while one is outstanding, because it cannot
know what shape the schema is in. Check `docup:doctor`, decide whether the
migrations landed, and either fix forward or restore.

## If an upgrade fails

1. Read the error. `docup:upgrade` prints it and records it in `schema_releases.detail`.
2. Run `php artisan docup:doctor`. It checks the things that are most likely to
   be wrong after a partial migration.
3. Decide: fix forward, or restore from backup. There is no third option, and
   this is why the backup in the first step of this page is not optional.
4. When the installation is known good: `php artisan docup:maintenance off`.

## Run it as the database's owner

🛑 Once `deploy/mysql/init/30-application-principal.sql` is applied (the
[one manual step](installing.md#the-one-manual-step)), the application's own
database account holds no privilege that changes a table's definition. That is
what stops it removing the audit log's guards (SPEC 8.22.1), and it also means
it cannot run migrations. `docup:upgrade` knows this: with migrations pending,
the dry run lists it as a refusal and `--confirm` refuses **before** opening
the maintenance window, rather than failing at the first `ALTER` and leaving
the window open over a half-migrated schema.

So the confirming run uses the database's owner for that one command. On the
supported compose profile that is `root`, and its password is read from the
database container's own environment rather than typed:

```
DB_USERNAME=root DB_PASSWORD="$(docker compose exec -T db printenv MYSQL_ROOT_PASSWORD)" \
    docker compose exec -e DB_USERNAME -e DB_PASSWORD app php artisan docup:upgrade --confirm
```

`-e NAME` with no value hands the variable over from your shell's environment,
so the password is never on a command line. Nothing else changes: the
migrations create tables the application's schema-wide grant already covers,
the triggers survive an `ALTER`, and nothing needs re-applying afterwards.
`docup:doctor` confirms it.

A `docup:upgrade` without `--confirm`, and one with nothing pending, still run
as the application's account, because neither changes the schema.

## Crawler files built by an earlier release

The release that records which access rules each mount's generated files were
built under (RM-243) never serves a `sitemap.xml`, `llms.txt` or
`llms-full.txt` built before a change to who may read the project. Files built
before the upgrade carry no such record, so on a project whose access has
ever changed they answer 404 until they are rebuilt. `robots.txt` keeps
answering throughout, with its default rules. A publish rebuilds a project's
files; to rebuild every project's at once, after `docup:upgrade --confirm`:

```
php artisan docup:generated-files
```

## What is not here

`docup:upgrade` does not fetch code, does not pull images, does not edit your
compose file and does not restart containers. It migrates the database and
manages the window around doing so.

Every release publishes its images, and `compose.yaml` in the release's tree
names them by its version. So the checkout decides what runs, and the order is:

1. `docup:backup`
2. fetch and check out the release, from the directory you cloned into:

    ```bash
    git fetch --tags
    git checkout v1.4.0
    ```

3. start its images. Compose pulls the ones it does not have:

    ```bash
    docker compose up -d
    ```

    [With building on](installing.md#building-from-repositories), run
    `docker compose -f compose.images.yaml create` first, for the images a
    build runs in. Add `--build` to both only where you build the images yourself
    ([the images](installing.md#the-images)).

4. `docup:upgrade --confirm` **from the new images**, because the migrations
   ship with the code, and [as the database's owner](#run-it-as-the-databases-owner)

If `.env` names the build images by digest, replace those `DOCUP_IMAGE_*` lines
with the new release's `build-images.env` before step 3
([the images a build runs in](installing.md#the-images-a-build-runs-in)).

Running the migrations from the old images would run the old migration set,
which is not an upgrade. The images also carry the release's number, in the
`RELEASE` file, and `docup:upgrade` reads it from there: you do not set it.

## From an installation that ran its own checkout

Before DocUp published images, the containers ran the code in the directory you
cloned, as root. The volumes they filled belong to root, and the application
now runs as `www-data`. Give them over once, after the checkout and before
`up`:

```bash
docker compose down
docker compose run --rm --no-deps --user root --cap-add CHOWN --cap-add DAC_OVERRIDE app chown -R www-data:www-data /var/lib/docup /data
```

Then copy any log you want to keep out of `storage/logs`: from here on it is in
the `storage` volume, and not in your checkout. `docup:audit:export` files and
backups written to a path you mounted yourself are where they were.
