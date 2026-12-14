# Installing

The shipped stack is `docker compose`. It brings up the application, a MySQL
8.4 database, Valkey, a queue worker, a scheduler and the build runner.

```
cp .env.example .env
# set DB_PASSWORD and DB_ROOT_PASSWORD (`openssl rand -hex 24` each; compose
# refuses to start without them), APP_KEY, DOCUP_AUDIT_KEY, and the two origins
docker compose up -d
docker compose exec app php artisan migrate --force
```

`.env.example` ships `APP_ENV=production` and `APP_DEBUG=false`. Keep both
on any installation other machines can reach. With `APP_DEBUG=true`, the
application refuses to serve requests unless every origin is a `.localhost`
name, and `docup:doctor` fails on `Debug mode`. Debug error pages show the
stack, the SQL and every request header, so they would hand a visitor's
session cookie to whoever made the request fail.

## The first administrator, without a terminal

`docup:install` asks for the first administrator when it has a terminal. A
provisioning script has none, so it names the account with flags and hands
the password over in a file or a pipe:

```
printf '%s' "$ADMIN_PASSWORD" | docker compose exec -T app php artisan docup:install \
    --no-interaction --admin-name='Grace Hopper' --admin-email=grace@example.com \
    --admin-password-file=/dev/stdin
```

There is deliberately no `--admin-password`: an argument lands in the shell
history and the process list. The password meets the same policy as one typed
at the prompt, and the account gets the same two roles, installation owner and
security administrator. Without `--admin-email` the step is skipped, as
before.

## The one manual step

!!! warning "The audit log is not append-only until you say so"

    Run these once, as a database administrator, **after** the first
    migration:

    ```
    docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" docup' \
        < deploy/mysql/init/10-audit-append-only.sql
    docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" --init-command="SET @docup_app_user = \"$MYSQL_USER\"" docup' \
        < deploy/mysql/init/30-application-principal.sql
    ```

    🛑 The password is read from the **database container's own environment**,
    not from yours. The earlier form of this command took
    `$DB_ROOT_PASSWORD` from the host shell — and `DB_ROOT_PASSWORD` was not
    in `.env.example`, only a default inside `compose.yaml` — so on a clean
    host it expanded to nothing and the command failed with an authentication
    error that looked like a broken database.

    Safe to run twice: both scripts are idempotent.

    🛑 Then change the maintenance account's password, which the first script
    creates with a development default. As root:
    `ALTER USER 'docup_maintenance'@'%' IDENTIFIED BY '<new password>';`, and
    export the same value as `DB_MAINTENANCE_PASSWORD` in the shell that runs
    `docker compose up`. Compose gives it to the scheduler alone. Do not put it
    in `.env`: every PHP container mounts the project directory, `.env`
    included.

It cannot be done for you, and it cannot be done by the application. Both
available mechanisms need privileges the application must never hold:

- a table-level `REVOKE` needs a table-level `GRANT` to subtract from, and
  MySQL 8's partial revokes work at schema level, so "everything on `docup.*`
  except `UPDATE` on `audit_events`" cannot be expressed;
- `CREATE TRIGGER` requires `SUPER` while binary logging is enabled.

It also cannot run at first database initialisation, although the stack tries:
the image runs `/docker-entrypoint-initdb.d` against an empty schema, before
anything has migrated, so every statement naming `audit_events` or
`audit_anchors` fails there. The stack starts anyway — that is all the
entrypoint wrapper is for — and `docup:doctor` fails until you have run the
script yourself.

What the two buy together. The triggers stop `UPDATE` and `DELETE`, which is
how a log gets quietly rewritten. The second script stops `ALTER TABLE … DROP
PARTITION`, `TRUNCATE`, `DROP TABLE` and `DROP TRIGGER`, which is how a log is
removed without a trigger ever firing, and how the triggers themselves would
go. Every one of these statements fails, as the application's account, with
MySQL's own permission error (1142).

It waits for the schema. The image applies `deploy/mysql/init/` to an empty
schema on first initialisation, and `docup:install` then migrates as the
application's account, so the revocation does nothing until the audit log
exists. That is why it is part of this manual step rather than automatic.

What it costs. The application's account can no longer change the schema, so
it cannot migrate: `docup:upgrade --confirm` and `docup:restore --confirm`
refuse in their pre-flight, before anything starts, and say to run as the
database's owner ([upgrading](upgrading.md#run-it-as-the-databases-owner),
[backup](backup.md)). Partition work and the audit log's 400-day retention
run in the scheduler as `docup_maintenance`, the only account that may drop an
audit partition or delete an anchor.

What it does not buy. The maintenance and root passwords are still readable
from inside the app container if you keep them in `.env`, because every PHP
container mounts the project directory.

## `docup:doctor`

```
docker compose exec app php artisan docup:doctor
```

It checks the things that are wrong in a way nothing else notices: the two
origins, the audit hardening above, the queue and scheduler actually running,
the build sandbox's network isolation, and the edge driver's configuration. A
failure names the remedy rather than the symptom.

Run it after installing, after upgrading, and when something is strange.

### 🛑 Never put a `robots.txt` in `public/`

If you are tempted to "just add a robots.txt" to the document root, don't. The
web server serves an existing file from `public/` **before PHP runs**, so one
static file there answers every `robots.txt` request on every host of the
installation — and silently replaces the per-host file DocUp computes, which is
the only one that knows whether a given hostname is a canonical mount, a
serving alias or a pull-request preview.

DocUp answers `robots.txt` on every host it serves, and a test fails the build
if `robots.txt`, `sitemap.xml`, `llms.txt` or `llms-full.txt` reappears in
`public/`. To change what a project's crawl rules say, use the project's
settings or ship the file from your build; both are per project, which is the
level the decision belongs at.

### The DNS wildcard

🛑 Two of its checks need explaining, because what they can and cannot prove
is not obvious from the line they print.

`doctor` resolves a **random label** under your documentation apex —
`docup-doctor-<random>.docs.example.com` — and nothing else would do. A name
nobody created can be answered by a wildcard record and by nothing else, so an
answer is proof the wildcard exists and silence is proof it does not. Asking
for the apex instead would pass on every installation, wildcard or not.

| Report | What it means |
|---|---|
| `*.docs.example.com answers for a name nobody created` | healthy |
| `no wildcard record: a random label resolves to nothing` | **every project you create is unreachable at DNS.** A failure |
| `cannot confirm: fewer than two resolvers answered` | a resolver had a bad minute. A warning; re-run it |
| `cannot confirm: the configured resolvers disagree` | a half-propagated change. A warning; re-run it in a few minutes |
| `cannot check: no DNS-over-HTTPS resolvers are configured` | set `DOCUP_DNS_RESOLVERS`. Nothing has been proven either way |
| `docs.localhost is a .localhost name` | the development default; every label under it resolves to the loopback by convention |

The preview apex gets the same check as a **warning** rather than a failure:
previews silently not working is bad, and it is not your installation being
down.

It deliberately does **not** check that the wildcard points at this
installation. Anycast, round-robin and CDN fronting all make "the apex and a
random label answer differently" a normal condition, so that check would be red
on healthy installations. Per-hostname pointing is enforced where it belongs —
on the certificate-issuance path, which has a verdict to attach it to.

### The clock

🛑 What this check measures: the skew between the **two clocks DocUp decides
with**. The application writes a grant's expiry and a SAML assertion's validity
window; MySQL compares them. Those drifting apart logs people out early and
accepts assertions late, with every component reporting healthy.

A failure at 120 seconds is not a round number — it is where SAML assertions
start being refused, so an installation at that skew has single sign-on that is
already broken for some logins and working for others. A warning at 2 seconds
is where the reading stops being query jitter.

Two other findings come out of the same check:

- **a non-UTC `APP_TIMEZONE`** is a failure. Every stored timestamp and every
  comparison against one assumes UTC.
- **a non-UTC database session time zone** is a failure for a subtler reason:
  timestamps are stored as UTC `DATETIME` strings and MySQL stores those
  verbatim, so a raw `NOW()` comparison — a retention sweep, a partition
  boundary — is wrong by the offset, in the direction of deleting data early.

🛑 What it **cannot** prove: that your host's clock is right. Both clocks being
wrong *together* is what an unsynchronised host looks like, and no check inside
the host can see it — a second opinion has to come from outside. **Run NTP.**
The one symptom visible from in here is reported: an audit event dated in the
future means this clock has gone backwards since that event was written, which
is a leap correction, a restored snapshot, or a host that was never
synchronised and has just been.

## Upgrading

Migrations are forward-only and the application is safe to run while they
apply. Published documentation keeps serving throughout: an artifact is
immutable and a version manifest is a pointer, so an upgrade never rewrites
what a reader is reading.
