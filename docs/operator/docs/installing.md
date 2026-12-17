# Installing

The shipped stack is `docker compose`. It brings up the application, a MySQL
8.4 database, Valkey, a queue worker and a scheduler. It does not build
documentation, and nothing in it can control Docker, until you
[turn building on](#building-from-repositories).

The install is the same sequence as the README's, command for command
(`InstallSequenceTest` holds the two to each other):

```bash
cp .env.example .env
sed -i "s|^APP_KEY=$|APP_KEY=base64:$(openssl rand -base64 32)|; s/^DOCUP_AUDIT_KEY=$/DOCUP_AUDIT_KEY=$(openssl rand -hex 32)/; s/^DB_PASSWORD=$/DB_PASSWORD=$(openssl rand -hex 24)/; s/^DB_ROOT_PASSWORD=$/DB_ROOT_PASSWORD=$(openssl rand -hex 24)/; s/^DB_MAINTENANCE_PASSWORD=$/DB_MAINTENANCE_PASSWORD=$(openssl rand -hex 24)/" .env
# for a real installation, set DOCUP_APP_HOST, DOCUP_DOCS_APEX and DOCUP_PREVIEW_APEX in .env
docker compose up -d
docker compose exec app php artisan docup:install
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" docup' < deploy/mysql/init/10-audit-append-only.sql
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" --init-command="SET @docup_app_user = \"$MYSQL_USER\"" docup' < deploy/mysql/init/30-application-principal.sql
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD"' <<< "ALTER USER 'docup_maintenance'@'%' IDENTIFIED BY '$(sed -n 's/^DB_MAINTENANCE_PASSWORD=//p' .env)'"
docker compose exec app php artisan docup:doctor
```

- The `sed` line makes `APP_KEY`, `DOCUP_AUDIT_KEY` and the three database
  passwords, each only where `.env` has none. Back up both keys, separately
  ([keys](keys.md)).
- `up` runs the images of the release you checked out ([where they come
  from](#the-images)).
- `docup:install` runs the migrations and creates the first administrator. It
  cannot make a key, because no container can see `.env`: if one is missing it
  stops and prints the command that makes it.
- The three `mysql` lines are [the one manual step](#the-one-manual-step).
- After any later change to `.env`, run `docker compose up -d`. Compose reads
  the file when a container is created, and `restart` does not re-read it.

`.env.example` ships `APP_ENV=production` and `APP_DEBUG=false`. Keep both
on any installation other machines can reach. With `APP_DEBUG=true`, the
application refuses to serve requests unless every origin is a `.localhost`
name, and `docup:doctor` fails on `Debug mode`. Debug error pages show the
stack, the SQL and every request header, so they would hand a visitor's
session cookie to whoever made the request fail.

## The images

Every release publishes its images at `ghcr.io/docuphq`, under the release's
version and never as `latest`. `compose.yaml` names the version, so the
checkout decides which release runs. Nobody needs an account to pull them.
`VERIFYING.md`, on the release, gives each image's digest and the command that
checks its signature.

| Image | What it runs |
|---|---|
| `docup` | the application, the queue worker, the scheduler and the containment self-test |
| `docup-runner` | the build runner, which alone holds the container runtime's socket. Only [with building on](#building-from-repositories) |
| `docup-proxy` | the builds' egress proxy. Only with building on |
| `docup-warden`, `docup-fetch`, `docup-build-*` | started by the runner, for each build |

They are built for x86-64. On another processor, or to run a checkout that is
not a release, build them where you are:

```
docker compose build
docker compose -f compose.images.yaml build
```

The second line is only for an installation that builds.

## Building from repositories

A new installation publishes what you upload: you build in your own CI, and
send DocUp the finished site ([your first project](first-project.md) does it
once, by hand). DocUp can do the building as well, and that is **off** until
you turn it on, because of what it takes.

### What you would be allowing

🛑 **Building gives DocUp control of the machine it runs on.**

- A build runs code from the repositories you connect: their plugins, their
  scripts and whatever they install. DocUp runs each one in a container of its
  own, with no password, no route to the database and almost no network
  ([the build sandbox](operations.md#the-build-sandbox)).
- Something has to start those containers. That is the `runner` service, and to
  do it, it holds Docker's socket. Docker has no smaller permission to give:
  whoever controls that socket controls the host, and everything else on it.
- The runner is kept apart for that reason. It answers no request, sits on no
  network with the application or the database, and holds no password and no
  key. It accepts one fixed form of instruction. That makes it hard to reach. It
  does not make what it holds smaller.

So if you turn it on, **give DocUp a machine of its own**, with nothing else on
it that matters to you. If your security team will not allow a service to hold
Docker's socket, leave building off. You lose what only a build can do: a push
that publishes by itself, pull-request previews, and one site built from
several repositories. Serving, search, access control and domains are the same.

A runner on a different machine from the application is not supported. The two
pass work to each other through a directory they share.

### Turning it on

```bash
echo 'COMPOSE_FILE=compose.yaml:compose.builds.yaml' >> .env
docker compose -f compose.images.yaml create
docker compose up -d
```

- The first line adds `compose.builds.yaml` to the stack: the runner, the
  proxy that limits what a build can reach, and the setting that tells the
  application it may build. On Windows the separator is `;` and not `:`. If
  `.env` already has a `COMPOSE_FILE`, add the file to that line instead.
- The second fetches [the images a build runs in](#the-images-a-build-runs-in).
- `DOCUP_BUILD_ISOLATION` in `.env` says what separates a build from this host.
  It ships as `runc`. `gvisor` is stronger, and needs `runsc` installed.

Then run `docup:doctor`. Its `Build network isolation self-test` passes once
the runner has proved that a build cannot reach the database.

### Turning it off again

Take `compose.builds.yaml` out of `COMPOSE_FILE`, then remove what it started:

```bash
docker compose up -d --remove-orphans
```

What was already published stays published.

### The images a build runs in

The runner never pulls an image: what a build runs in is what is on this host.
`docker compose -f compose.images.yaml create` puts it there, and starts
nothing. Without it the runner's own self-test fails and no build starts.

A tag is a name, and what it names can change. To hold builds to the exact
images of a release, add the release's `build-images.env` to `.env`, which
gives each one's digest, then recreate the containers:

```
curl -fsSL https://github.com/DocUpHQ/DocUp/releases/download/v1.0.0/build-images.env >> .env
docker compose up -d
```

`docup:doctor` warns under `Build image pinning` until you do. The digest is
also part of what decides whether a project needs building again, so without it
a fixed toolchain image does not reach a project that has not changed.

### What the containers may do

No container mounts the project directory, so none of them can read `.env` or
change the code another one runs. Compose hands each service the settings it
needs and no others: the database's root password goes to `db` alone.

The application's containers run as `www-data` (uid 33) with a read-only
filesystem and no Linux capability. With building on there is one exception:
the runner is root, because the container runtime's socket is. It keeps three
capabilities, holds no database credential and no key, and its code is its own
image's.

The database and the cache run as their images' own accounts (uid 999), also
with no capability. A volume Compose made is already theirs. If you mount a
directory of your own for either one, make uid 999 its owner first.

What has to outlive a container is in a volume: `artifacts`, `storage`,
`backups`, `spool` and `caddy`.

## What `docup:install` checks before you start

After the migrations, the installer asks the same questions `docup:doctor`
does about what a reader's browser will need:

- **Dashboard DNS.** Does the dashboard hostname have an address?
- **Docs and Preview DNS wildcards.** Does a random name under each apex
  resolve? See [the DNS wildcard](#the-dns-wildcard) for why a random name.
- **Certificates.** On a public installation, whether the edge can obtain
  them: port 80 published, and an ACME account if you configured a directory
  (see the [TLS guide](tls.md)). On `.localhost` origins there is nothing to
  issue. Development serves over HTTP on the loopback, which browsers treat as
  a secure context.

A finding does not stop the install. DNS is often created after the software,
so the installer prints the missing record and finishes, and `docup:doctor`
asks again whenever you run it.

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

    🛑 The first script creates the maintenance account with a password every
    reader of this repository holds. The third line of the install sequence
    replaces it with `DB_MAINTENANCE_PASSWORD` from your `.env`, which Compose
    gives to the scheduler alone. `docup:doctor` fails until it has run.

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

What it does not buy. Whoever can read `.env` on the host holds every password
in it, so keep the file readable by you alone (`chmod 600 .env`). No container
can read it.

## `docup:doctor`

```
docker compose exec app php artisan docup:doctor
```

It checks the things that are wrong in a way nothing else notices: the two
origins, the audit hardening above, the queue and scheduler actually running,
whether this installation builds and, if it does, the build sandbox's network
isolation, and the edge driver's configuration. A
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

The dashboard gets one row of its own, **Dashboard DNS**. The dashboard is
one host, so the row asks for its address rather than for a random label. It
reads the answer the same way: no address at all is a failure, and an outage,
a disagreement or an answer with only private addresses is a warning that says
which.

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

- **an application time zone other than UTC** (`timezone` in `config/app.php`)
  is a failure, and no setting changes it. Every stored timestamp and every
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

## Configuration reference

`.env.example` explains every `DOCUP_` variable beside the line you edit. This
is the index. A variable shown commented out runs on the default in its
configuration file until you set it, and that file's comment says why the
default is what it is.

<!-- BEGIN GENERATED: configuration-reference -->

| Variable | Shipped in `.env.example` | Read by |
|---|---|---|
| `DOCUP_ACCESS_ALLOW_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_ACCESS_DECISION_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_ACKNOWLEDGE_UNSANDBOXED` | `false` | `config/docup.php` |
| `DOCUP_ACME_CONTACT` | *empty* | `config/tls.php` |
| `DOCUP_ACME_DIRECTORY` | *empty* | `config/tls.php` |
| `DOCUP_ACME_KIND` | `public` | `config/tls.php` |
| `DOCUP_ADMISSION` | `simple` | `config/builds.php` |
| `DOCUP_ADMISSION_ORG_SLOTS` | `2` (commented out) | `config/builds.php` |
| `DOCUP_ADMISSION_SLOTS` | `4` (commented out) | `config/builds.php` |
| `DOCUP_ADVISORY_CHECK` | `false` | `config/docup.php` |
| `DOCUP_ADVISORY_ENDPOINT` | *empty* | `config/docup.php` |
| `DOCUP_ALLOW_RAW_HTML_BRANDING` | `false` | `config/docup.php` |
| `DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES` | `false` | `config/docup.php` |
| `DOCUP_ANALYTICS_BOT_CACHE_SECONDS` | `86400` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_CONSENT_MODE` | `required` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_CONSENT_SIGNAL` | `docupAnalyticsConsent` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_ENABLED` | `false` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_K_ANONYMITY` | `5` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_ANTORA_UI_BUNDLE` | `https://gitlab.com/antora/antora-ui-default/-/jobs/artifacts/HEAD/raw/build/ui-bundle.zip?job=bundle-stable` (commented out) | `config/builds.php` |
| `DOCUP_APP_HOST` | `docup.localhost` | `config/docup.php` |
| `DOCUP_ARTIFACT_DRIVER` | `local` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_ARCHIVE_BYTES` | `1073741824` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_COMPRESSION_RATIO` | `100` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_FILES` | `50000` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_FILE_BYTES` | `1073741824` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_TOTAL_BYTES` | `5368709120` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_ROOT` | `/var/lib/docup/artifacts` | `config/artifacts.php`, `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_BUCKET` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_ENDPOINT` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_KEY` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_PATH_STYLE` | `false` (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_REGION` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_SECRET` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ASSERTED_SECRET_HEADER` | *empty* | `config/docup.php` |
| `DOCUP_ASSERTED_SUBJECT_HEADER` | *empty* | `config/docup.php` |
| `DOCUP_ASSET_HOST` | `assets.docup-docs.localhost` | `config/docup.php` |
| `DOCUP_AUDIT_ANCHOR_DIGEST` | *empty* | `config/docup.php` |
| `DOCUP_AUDIT_EXPORT_RETENTION_DAYS` | `2` (commented out) | `config/retention.php` |
| `DOCUP_AUDIT_EXPORT_ROOT` | `/app/storage/app/private/audit-exports` (commented out) | `config/filesystems.php` |
| `DOCUP_AUDIT_KEY` | *empty* | `config/docup.php` |
| `DOCUP_AUDIT_RETENTION_DAYS` | `400` (commented out) | `config/retention.php` |
| `DOCUP_BACKUP_ROOT` | `/var/lib/docup/backups` | `config/operations.php` |
| `DOCUP_BUILDS_ENABLED` | `false` (commented out) | `config/builds.php` |
| `DOCUP_BUILD_ARTIFACT_COPIES` | `3` (commented out) | `config/retention.php` |
| `DOCUP_BUILD_CPUS` | `1` | `config/builds.php` |
| `DOCUP_BUILD_DISK_MB` | `2048` | `config/builds.php` |
| `DOCUP_BUILD_ISOLATION` | `runc` | `config/builds.php` |
| `DOCUP_BUILD_LOG_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_BUILD_LOG_SPOOL` | `/app/storage/docup/build-logs` (commented out) | `config/builds.php` |
| `DOCUP_BUILD_MEMORY_MB` | `4096` | `config/builds.php` |
| `DOCUP_BUILD_PIDS` | `512` | `config/builds.php` |
| `DOCUP_BUILD_TMPFS_MB` | `512` (commented out) | `config/builds.php` |
| `DOCUP_BUILD_WALL_CLOCK` | `1800` | `config/builds.php` |
| `DOCUP_CGROUP_ROOT` | `/hostcg` (commented out) | `config/builds.php` |
| `DOCUP_CHROME_MAX_HTML_BYTES` | `4194304` (commented out) | `config/artifacts.php` |
| `DOCUP_CLIENT_CERTIFICATE_FORMAT` | `escaped_pem` | `config/docup.php` |
| `DOCUP_CLIENT_CERTIFICATE_HEADER` | *empty* | `config/docup.php` |
| `DOCUP_CLIENT_CERTIFICATE_VERDICT_HEADER` | *empty* | `config/docup.php` |
| `DOCUP_CLIENT_CERTIFICATE_VERDICT_SUCCESS` | `SUCCESS` | `config/docup.php` |
| `DOCUP_COMPONENT_VARIABLE_BYTES` | `65536` | `config/builds.php` |
| `DOCUP_COMPONENT_VARIABLE_COUNT` | `100` | `config/builds.php` |
| `DOCUP_CSP_DOCUMENTATION_STRICT` | `false` (commented out) | `config/docup.php` |
| `DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES` | `false` | `config/docup.php` |
| `DOCUP_DNS_RESOLVERS` | `cloudflare=https://cloudflare-dns.com/dns-query,google=https://dns.google/resolve` (commented out) | `config/domains.php` |
| `DOCUP_DOCS_APEX` | `docup-docs.localhost` | `config/docup.php` |
| `DOCUP_DOMAIN_EVENT_RETENTION_DAYS` | `400` (commented out) | `config/retention.php` |
| `DOCUP_DOMAIN_TOMBSTONE_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_EDGE_DRIVER` | `caddy-intercept` | `config/docup.php` |
| `DOCUP_EDGE_EPOCH_FEED_SECONDS` | *empty* (commented out) | `config/docup.php` |
| `DOCUP_EGRESS_ALLOWLIST` | `/app/deploy/egress-allowlist.conf` (commented out) | `config/builds.php` |
| `DOCUP_ENFORCEMENT_TIER` | `a` (commented out) | `config/docup.php` |
| `DOCUP_GC_AGE_FLOOR_HOURS` | `24` | `config/artifacts.php` |
| `DOCUP_GC_MARK_DWELL_HOURS` | `24` | `config/artifacts.php` |
| `DOCUP_GOVERNOR_THRESHOLD` | `25` (commented out) | `config/builds.php` |
| `DOCUP_HTTPS_PORT` | `8443` | compose and `deploy/` |
| `DOCUP_HTTP_PORT` | `8080` | `config/tls.php` |
| `DOCUP_IMAGE_FETCH` | `docup/fetch:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_FETCH_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_MDBOOK` | `docup/build-mdbook:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_MDBOOK_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_MKDOCS` | `docup/build-mkdocs:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_MKDOCS_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_NODE` | `docup/build-node:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_NODE_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_SPHINX` | `docup/build-sphinx:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_SPHINX_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_WARDEN` | `docup/warden:1` (commented out) | `config/builds.php` |
| `DOCUP_INGRESS_ADDRESSES` | *empty* | `config/domains.php` |
| `DOCUP_LOG_FORMAT` | `json` | `config/docup.php` |
| `DOCUP_LOG_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_MAINTENANCE_WINDOW` | *empty* | `config/docup.php` |
| `DOCUP_MAINTENANCE_WINDOW_MINUTES` | `120` | `config/docup.php` |
| `DOCUP_MANIFEST_REVISIONS` | `20` (commented out) | `config/retention.php` |
| `DOCUP_MEILISEARCH_INDEX` | `docup_search` | `config/docup.php` |
| `DOCUP_MEILISEARCH_KEY` | *empty* | `config/docup.php` |
| `DOCUP_MEILISEARCH_TIMEOUT` | `5` | `config/docup.php` |
| `DOCUP_MEILISEARCH_URL` | *empty* | `config/docup.php` |
| `DOCUP_METRICS_TOKEN` | *empty* | `config/docup.php` |
| `DOCUP_MFA_REQUIRED` | `false` (commented out) | `config/docup.php` |
| `DOCUP_NOTIFICATION_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_PASSWORD_BREACH_CHECK` | `false` (commented out) | `config/docup.php` |
| `DOCUP_PERMITTED_AUTH_TYPES` | *empty* | `config/docup.php` |
| `DOCUP_POLL_BATCH_SIZE` | `50` (commented out) | `config/webhooks.php` |
| `DOCUP_POLL_INTERVAL_MINUTES` | `15` (commented out) | `config/webhooks.php` |
| `DOCUP_PREVIEW_APEX` | `docup-previews.localhost` | `config/docup.php` |
| `DOCUP_PREVIEW_ARTIFACT_DAYS` | `7` (commented out) | `config/retention.php` |
| `DOCUP_PROXY_PORT` | `3128` (commented out) | `config/builds.php` |
| `DOCUP_PUBLIC_SUFFIXES` | *empty* | `config/tls.php` |
| `DOCUP_QUARANTINE_GRACE_DAYS` | `14` | `config/retention.php` |
| `DOCUP_QUOTA_DOMAINS_PER_PROJECT` | *empty* (commented out) | `config/artifacts.php` |
| `DOCUP_QUOTA_ORG_ARTIFACT_BYTES` | *empty* (commented out) | `config/artifacts.php` |
| `DOCUP_QUOTA_PROJECTS_PER_ORGANISATION` | *empty* (commented out) | `config/artifacts.php` |
| `DOCUP_QUOTA_REDIRECTS_PER_PROJECT` | `200` (commented out) | `config/artifacts.php` |
| `DOCUP_QUOTA_VERSIONS_PER_PROJECT` | *empty* (commented out) | `config/artifacts.php` |
| `DOCUP_RECOVERY_WINDOW_DAYS` | `30` (commented out) | `config/retention.php` |
| `DOCUP_REDIRECT_REGEX` | `true` (commented out) | `config/redirects.php` |
| `DOCUP_RTD_TOKEN` | *empty* | `config/docup.php` |
| `DOCUP_RUNNER_SPOOL` | `/var/lib/docup/spool` (commented out) | `config/builds.php` |
| `DOCUP_SANDBOX_EGRESS` | `allowlist` | `config/builds.php` |
| `DOCUP_SANDBOX_NETWORK` | `docup_sandboxes` (commented out) | `config/builds.php` |
| `DOCUP_SEARCH_DRIVER` | `mysql_fulltext` | `config/docup.php` |
| `DOCUP_SEARCH_QUERY_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_SECURITY_EVENT_RETENTION_DAYS` | `7` (commented out) | `config/retention.php` |
| `DOCUP_SELF_TEST_URL` | `https://pypi.org/simple/` (commented out) | `config/builds.php` |
| `DOCUP_SOFT_LANDING_SECONDS` | `300` (commented out) | `config/artifacts.php` |
| `DOCUP_TELEMETRY` | `false` | `config/docup.php` |
| `DOCUP_TELEMETRY_ENDPOINT` | *empty* | `config/docup.php` |
| `DOCUP_THEME_ASSET_ROOT` | `/app/storage/app/private/theme-assets` (commented out) | `config/filesystems.php` |
| `DOCUP_TLS_CERTIFICATE_ENDPOINT` | `http://127.0.0.1/_/edge/certificate` | `config/tls.php` |
| `DOCUP_TLS_PERMISSION_ENDPOINT` | `http://127.0.0.1/_/edge/tls-permission` | `config/tls.php` |
| `DOCUP_TRUSTED_PROXIES` | *empty* | `config/docup.php` |
| `DOCUP_UNSAFE_SINGLE_ORIGIN` | `false` | `config/docup.php` |
| `DOCUP_VARIABLE_MAX_BYTES` | `4096` | `config/builds.php` |
| `DOCUP_WEBHOOK_DELIVERY_RETENTION_DAYS` | `30` (commented out) | `config/retention.php` |
| `DOCUP_WEBHOOK_MAX_BODY_BYTES` | `26214400` (commented out) | `config/webhooks.php` |
| `DOCUP_WORKSPACE_ROOT` | `/var/lib/docup/workspaces` | `config/builds.php` |

<!-- END GENERATED: configuration-reference -->
