# Upgrade DocUp

Move an installation to a new release of DocUp. Upgrades only go forward: there
is no way to undo a migration. If an upgrade goes wrong, you fix it forward or
restore the backup you took first, so this page is about making that rare.

## Before you begin

- **Read the release notes** of every release between yours and the new one.
- **Check the jump is supported.** Any `1.x` to `1.y` works, at most two minor
  versions apart, as [Supported jumps](#supported-jumps) explains.
- **Plan for the dashboard to be down** while the database migrates.
  Documentation keeps serving throughout.

## Upgrade, step by step

1. **Take a backup**, with `docup:backup`:

    ```bash
    docker compose exec app php artisan docup:backup
    ```

    [Back up and restore](backup.md) explains where it goes.

2. **Check out the new release**, in the directory you installed from:

    ```bash
    git fetch --tags
    git checkout v1.4.0
    ```

3. **Start the new release's images.** `compose.yaml` names them by the
   release's version, so Compose pulls the ones it does not have:

    ```bash
    docker compose up -d
    ```

    If building is on, run `docker compose -f compose.images.yaml create` first,
    for the images builds run in. If `.env` names those images by digest, replace
    its `DOCUP_IMAGE_*` lines with the new release's `build-images.env` first,
    after checking its signature, as
    [Install DocUp](installing.md#pin-the-images-builds-run-in) describes. Add
    `--build` to both commands only if you build the images yourself.

4. **Check what the upgrade would do.** This changes nothing:

    ```bash
    docker compose exec app php artisan docup:upgrade
    ```

    Read the report: [What the upgrade checks](#what-the-upgrade-checks)
    explains it.

5. **Upgrade**, as the database's owner, with the new release's images:

    ```bash
    DB_USERNAME=root DB_PASSWORD="$(docker compose exec -T db printenv MYSQL_ROOT_PASSWORD)" \
        docker compose exec -e DB_USERNAME -e DB_PASSWORD app php artisan docup:upgrade --confirm
    ```

    `docup:upgrade --confirm` puts the dashboard into maintenance mode, runs the
    migrations, and ends maintenance mode when they succeed.

6. **Check the installation:**

    ```bash
    docker compose exec app php artisan docup:doctor
    ```

The order matters. The migrations come with the code, so running
`docup:upgrade` from the old images would run the old migrations, which is not an
upgrade. The images also carry the release's number, in the `RELEASE` file, and
`docup:upgrade` reads it from there.

## Run it as the database's owner

🛑 After the [append-only step](installing.md#step-6-make-the-audit-log-append-only)
of the installation, the application's own database account cannot change a
table's definition. That is what stops it removing the audit log's protection,
and it also means it cannot run migrations. `docup:upgrade` knows this. With
migrations waiting, the dry run reports it, and `--confirm` stops **before** it
starts maintenance mode. It does not fail at the first change and leave the
dashboard down over a half-changed database.

So step 5 runs as the database's owner, for that one command. With the shipped
Compose files, that is `root`. The command reads its password from the database
container's own environment, so you never type it. `-e NAME` with no
value passes the variable from your shell, so the password never appears on a
command line.

Nothing else changes. The new tables are covered by the application account's
existing grant, the triggers survive the changes, and nothing needs applying
again. `docup:doctor` confirms it.

A `docup:upgrade` without `--confirm`, or one with nothing to migrate, still runs
as the application's account, because neither changes the database.

## What the upgrade checks

`docup:upgrade` plans the whole upgrade before it changes anything. It reads the
SQL your pending migrations would run, through Laravel's own "pretend" mode, so
nothing reaches the database, and checks each statement.

It **refuses**, and runs nothing, when:

| Refusal | Why |
|---|---|
| This tree has no release number | There is no version to upgrade to. A release's `RELEASE` file holds its number, and a development checkout's says `unreleased`: install a development checkout again rather than upgrading it. Check out a release tag. |
| The jump is more than two minor versions | See [Supported jumps](#supported-jumps). |
| The jump is a major one, or backwards | Major versions have their own upgrade notes. Going backwards is a restore, not an upgrade. |
| An earlier upgrade never finished | Something stopped it part-way, so nobody has checked the database's state. Resolve that first, as [If an upgrade fails](#if-an-upgrade-fails) describes. |
| A migration removes a column too early | See [Why a column is not removed at once](#why-a-column-is-not-removed-at-once). |
| The database account cannot change the database | Expected after the append-only step. See [Run it as the database's owner](#run-it-as-the-databases-owner). |

It **warns**, and lets you decide, when:

- **a statement would lock one of the busy tables**, with an estimate of its
  rows, so you can judge how long that will take;
- **no earlier release is recorded**, which is normal the first time;
- **a migration could not be checked at all.** There is one such migration, and
  its source says why.

`--strict` turns every warning into a refusal. CI uses it, and you should not
normally need it.

## Supported jumps

**Any `1.x` to `1.y`, at most two minor versions apart.**

From `1.4`, you can go to `1.5` or `1.6`, but not straight to `1.7`: upgrade to
`1.6` first, then continue. Patch releases are always fine: `1.4.0` to `1.4.9`
is one step.

The limit matches the two-minor-version notice DocUp gives before it removes
anything from a public interface. A longer jump could skip the release that
stopped using a column, and land on the one that removes it.

Major upgrades, such as `1.x` to `2.y`, have their own path and release notes,
and `docup:upgrade` refuses them.

## Why a column is not removed at once

A release never removes a database column in the same release whose code stopped
using it. The column goes at least **two minor versions later**.

The reason is going back. If you undo an upgrade, you check out the previous
release and run its images, and **that code runs against the new database**. If
the release that stopped reading a column had also removed it, the previous
release would fail to start, and your only way back would be a restore, losing
every change since the backup. With the rule, the previous release keeps working,
so going back is a checkout and `docker compose up -d`.

CI enforces this. Every removal must be declared in
`App\Operations\ContractLedger`, with the release that stopped using the column
and the release that removes it, and CI fails on a removal that is not declared,
or comes too soon. At 1.0 the ledger is empty, because nothing has been removed.

The same rule holds for the files DocUp stores for itself, such as published file
lists, navigation, backups and sealed credentials. Each names its format, and
`App\Operations\StoredFormats` lists the release that first reads each format and
the release that first writes it, at least two minor versions apart. So the
release you go back to can read what the newer one wrote.

If DocUp meets a format it does not know, it refuses the page with an error, and
logs why. It does not guess, because the part it cannot read might be the part
that says who can see the page. Run the newer release again, or restore the
backup you took before upgrading.

You need do nothing about any of this if you upgrade one release at a time. Its
benefit to you is that going back works.

## Tables that readers feel

DocUp writes six tables while it serves pages or runs builds, so a lock on one of
them is felt by readers, not just slow:

| Table | Why a lock is felt |
|---|---|
| `access_decisions` | Written on every access decision. |
| `audit_events` | Written in the same transaction as every change. |
| `search_documents` | Cannot be split into partitions, and is rebuilt to reclaim space. |
| `page_views` | Written as readers view pages, so it follows traffic. |
| `builds` | Written throughout every build. |
| `build_steps` | One row for each build step: the most rows per build. |

When a waiting statement would lock one of these, `docup:upgrade` names the
table, the statement, and roughly how many rows it has. If that number is large,
plan your time to match.

### Lock timeouts

`docup:upgrade` waits at most 30 seconds for a table lock. Change it with
`--lock-wait=`.

MySQL's own default is a year. A migration that cannot get its lock, because a
long query holds it, waits, and **every later query on that table waits behind
it**. One slow read turns one slow migration into an outage of that table.
Failing after 30 seconds turns the same event into a failed upgrade that you can
run again.

If an upgrade fails on a lock timeout, find the long query with
`SHOW PROCESSLIST`, deal with it, and run the upgrade again.

## Maintenance mode during an upgrade

`docup:upgrade --confirm` puts the dashboard into maintenance mode before it
changes the database, and ends it when the upgrade succeeds. 🛑 **Documentation
keeps serving throughout**: only the dashboard and the API go down. [Running
DocUp](operations.md#maintenance-mode) explains maintenance mode.

- **If the upgrade fails, maintenance mode stays on**, on purpose. Nobody has
  checked the database's state, and letting the dashboard write to it would be
  worse than leaving it unavailable. Readers are not affected. End it yourself,
  with `docup:maintenance off`, once you are satisfied.
- **If you turned maintenance mode on yourself before upgrading, DocUp leaves it
  on.** It ends only maintenance mode it started.

## If an upgrade fails

DocUp records every upgrade in the `schema_releases` table: the release, the
release it came from, how many migrations ran, and whether it succeeded. A row
that still says `running` means an upgrade started and never finished. A
stopped container, a lost connection or a lack of memory can each cause that. `docup:upgrade`
refuses to start another until that is resolved, because it cannot know the
database's state.

1. **Read the error.** `docup:upgrade` prints it, and records it in
   `schema_releases.detail`.
2. **Run `docup:doctor`.** It checks what is most likely to be wrong after a
   partly finished migration.
3. **Decide: fix forward, or restore the backup.** There is no third way, which
   is why the backup in step 1 is not optional.
4. **End maintenance mode** with `docup:maintenance off`, once the installation
   is known to be good.

## Rebuild crawler files after an upgrade

DocUp records which access rules each domain's `sitemap.xml`, `llms.txt` and
`llms-full.txt` were written under, and never serves a file written before a
change to who can read the project. Files written by releases before that record
existed carry none, so on a project whose access has ever changed, they answer
with a 404 page until they are written again. `robots.txt` keeps answering, with
its default rules.

Publishing writes a project's files again. To write every project's at once,
after `docup:upgrade --confirm`:

```bash
docker compose exec app php artisan docup:generated-files
```

## Check your access rules after an upgrade

Releases after 0.0.1 correct two access faults. Each correction can refuse a
reader who was let in before:

- **A rule for everyone no longer opens a private version or project.** If a
  rule with the requirement `public`, or an IP allowlist alone, names a version
  or a path, it used to open that version even where the version or the project
  was set to a private level. It now opens only what is `public`. To publish
  the version, change its own visibility.
- **New branches of a project that was once private now start private.** The
  upgrade finds those projects from the audit log, their versions and their
  rules. Versions that are public already stay public.

**Check your OpenID Connect bindings too.** Each new binding now has a redirect
URI of its own, so that one provider's answer cannot be passed to another. A
binding you made earlier keeps the shared address if its provider names itself
in its answers, as Keycloak does. If it does not, sign-in through it stops until
you register the new address at the provider. To see whether yours does, look
for `"authorization_response_iss_parameter_supported": true` in
`<issuer>/.well-known/openid-configuration`. The address to register is under
the binding's name on the project's **Access** page. Register it beside the old
one before you upgrade: it is
`https://<your dashboard host>/_/auth/oidc/callback/<binding-id>`.

To see what a rule does now, open the project's **Policy simulator** page and
try the page's address as an anonymous reader.

## Check your pipelines after an upgrade

Releases after 0.0.1 stop an upload or a build requested with an API token from
publishing over a **pinned** version, which is what a rollback leaves behind. A
pipeline that kept publishing after a rollback now gets `202` and
`"refusal": "pinned"`. To let it publish again, unpin the version: select
**Unpin** in its actions menu on the project's **Versions** page, or send
`DELETE /api/v3/projects/<project>/versions/<version>/pin` with a token that
has the `project.version.rollback` capability.

Two other changes can alter what a version shows the next time it publishes:

- **A pull request's build is served only by its own preview.** A version that
  mounts a shared component had been able to pick up a build of an unmerged pull
  request. It now takes the newest build that is not a preview.
- **A build whose files were wiped or collected is never chosen.** The version
  takes the newest build that still has its files.

## Check your versions after an upgrade

Releases up to 0.0.1 mistook a push to one branch for the repository's whole
list of branches. Each push could hide the project's other versions, and a rule
with the action `delete_version` could delete them. Two repositories in one
project hid each other's versions in the same way.

The first check after the upgrade corrects this. Within 15 minutes, DocUp reads
the full list of branches and tags of every repository, those with a webhook
included, and then:

- it lists the versions it had hidden by mistake. A version somebody hid stays
  hidden;
- it brings back a version that a rule deleted, if its branch or tag still
  exists. Its files are gone, so the version is empty until it is built. Select
  **Build** on the project's **Versions** page;
- it moves `stable` and `latest`, which used to stay where they were when a new
  tag arrived.

A version that a person deleted while its branch existed stays deleted. It used
to stop every later check of that repository.

**Look through your automation rules too.** A rule with the action `build` was
recorded as run and built nothing. It now builds. A rule with the action
`make_public` could be written by somebody who may not change who reads a
project, so check that each one is meant to be there:

```bash
curl -s https://docup.example.com/api/v3/projects/handbook/automation-rules \
  -H "Authorization: Bearer $DOCUP_TOKEN"
```

## Check your builds after an upgrade

This applies only with building on. Releases after 0.0.1 change which builds
start, so expect a few that you did not ask for:

- **A version that could not be built can be built again.** If a build was cut off
  by a restart, every later one answered `superseded.build_already_in_flight`. A
  few minutes after the upgrade, DocUp marks the old build failed. Then select
  **Build now**.
- **Every repository of a site is built.** Only the one at the root was. The first
  check after the upgrade can start a build for each of the others.
- **Annotated and signed tags are built.** They failed with
  `source.ref_moved_during_fetch`. Select **Build now** on each version that has
  no pages because of it.
- **Pull requests from forks are no longer built.** They were, although DocUp said
  that they were not. 🛑 If your repositories are public, look through the
  project's **Builds** page for pull requests you do not recognise. Each one ran
  its commands in a build container, without your credentials or variables.
  [Pull requests from forks](repositories.md#pull-requests-from-forks) explains the
  rule.

`docker compose up -d` can now take up to 10 minutes, because the worker finishes
the build it is on first.

## Check your scripts after an upgrade

Two limits are new in releases after 0.0.1:

- **A token gives only the roles it could give directly.** A script that invites
  people with a token needs `organisation.role.assign` as well as
  `organisation.member.invite`, or `project.role.assign` for a role on a project.
  Without it the API answers `403`. Inviting somebody as a plain **Member** needs
  nothing new. 🛑 Until you upgrade, whoever holds a token with
  `organisation.member.invite` can make themselves an administrator. Look at
  **Members** for anybody you do not recognise.
- **A request body can be 1 MB.** Larger ones are answered `413`. Archives, theme
  files and webhooks keep the limits they had. An archive has an hour to arrive,
  so 1 GB needs a line of about 2.4 Mbit/s.

If you run your own copy of `deploy/Caddyfile`, compare it with the new one. 🛑 With
the old file, anybody can stop the installation with a few dozen slow connections.

## Check your reader groups after an upgrade

A reader group now makes a reader a member of one organisation only: the one the
mapping is for. Before, a reader in any mapped group was a member of every
organisation whose projects their sign-in method served. 🛑 If you used an
installation-wide binding (LDAP, client certificates, a trusted header, or an
installation-wide OIDC or SAML binding), its reader groups now give nobody
membership until you name the organisation. List them, remove each, and map it
again with `--organisation`:

```bash
docker compose exec app php artisan docup:auth:map-group <binding-id> --list
docker compose exec app php artisan docup:auth:map-group <binding-id> --remove=<mapping-id>
docker compose exec app php artisan docup:auth:map-group <binding-id> <provider-group> --reader-group=<group> --organisation=<organisation-id>
```

Readers who signed in through an organisation's or a project's own binding keep
their groups. A reader of an installation-wide binding gets them back at their
next sign-in, or at the directory's next check for LDAP, once the mapping names the
organisation.

## Check your branding after an upgrade

Releases after 0.0.1 change two things about themes:

- **Installations and organisations have theme pages.** Before, only a project
  could be branded, so your sign-in pages showed DocUp's own theme. To brand
  them, publish a theme under **Installation** › **Theme**, as
  [Branding and themes](branding.md#change-a-theme) describes.
- **Raw HTML in the page head is gone.** `DOCUP_ALLOW_RAW_HTML_BRANDING` no
  longer exists, because no page ever showed the HTML it let in. If your `.env`
  sets it, delete the line. A theme revision that carries `head_html` is now
  refused, and one stored earlier is read without it.

## If you switched to Meilisearch before this upgrade

In releases up to 0.0.1, `docup:search-index` did not fill a new Meilisearch
index unless you gave it `--force`, and every search found nothing. The hourly
run after the upgrade fills it. To do it at once:

```bash
docker compose exec app php artisan docup:search-index
```

## If backups, scheduled jobs or notifications had stopped

Three faults in releases up to 0.0.1 could stop these without a word on the
dashboard:

- **Backups.** `docup:backup` ended with `Allowed memory size of 134217728 bytes
  exhausted` once a table held more than about 100 MB. If you have had no backup
  for that reason, [make one](backup.md) as soon as you have upgraded.
- **Scheduled jobs.** The scheduler left a finished process behind every minute.
  Where its container has a limit on processes, every scheduled job failed once
  it was reached: within hours, with a low one. The upgrade starts a new
  scheduler that collects them, and the **Scheduled jobs** line of
  `docup:doctor` now says when jobs fail. Webhooks that were waiting are sent.
- **Notifications.** When the mail server was down, DocUp marked everybody it
  tried to reach as having no mailbox, and sent them nothing again. The upgrade
  removes those marks. An address that really is gone is marked again by the next
  notification to it.

## Replace Slack and Teams addresses added before this upgrade

Releases up to 0.0.1 wrote a new webhook endpoint's whole address into the
audit log. For a Slack or Teams endpoint that address is the password for the
channel, and the audit log keeps it for 400 days, so anyone who could read the
log, or an audit export, could post to the channel.

The audit page and the API now show only the host for those entries, and new
entries never hold the address. Entries already written cannot be changed. So,
for each Slack or Teams endpoint added before you upgraded:

1. In Slack or Teams, make a new incoming webhook for the channel and remove the
   old one.
2. In DocUp, delete the endpoint and add it again with the new address.

## Check the audit anchor file after an upgrade

If you set `DOCUP_AUDIT_ANCHOR_DIGEST` to the path the guide gave before,
`/var/lib/docup/audit-anchors.jsonl`, it could not be written, and the nightly
anchoring stopped after the first organisation. Change it to
`/var/lib/docup/audit/anchors.jsonl`, the `audit-digest` volume, as [the audit
guide](audit.md) describes. The next nightly `docup:audit:anchor` then writes
every day the file missed.

## From an installation that ran its own checkout

Before DocUp published images, its containers ran the code in the directory you
cloned, as root. The volumes they filled belong to root, and the application now
runs as `www-data`. Hand the volumes over once, after the checkout and before
`docker compose up -d`:

```bash
docker compose down
docker compose run --rm --no-deps --user root --cap-add CHOWN --cap-add DAC_OVERRIDE app chown -R www-data:www-data /var/lib/docup /data
```

Then copy any log you want to keep out of `storage/logs`: from now on, the log is
in the `storage` volume, not in your checkout. Audit exports and backups written
to a path you mounted yourself stay where they were.

## Next steps

- [Back up and restore](backup.md): take the backup an upgrade depends on.
- [Running DocUp](operations.md#maintenance-mode): maintenance mode in detail.
- [Install DocUp](installing.md#pin-the-images-builds-run-in): pin the images
  builds run in.
