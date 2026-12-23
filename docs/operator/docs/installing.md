# Install DocUp

This page takes you from a clean host to a running DocUp installation that you
can sign in to. DocUp runs with Docker Compose on one host. A trial on one
machine takes about 15 minutes.

The installation serves documentation that you upload. DocUp can also build
documentation from your repositories, but that is off until you
[turn building on](#building-from-repositories).

## Before you begin

You need:

- **Docker with Compose v2.** `docker compose version` prints `2.x`.
- **4 GB of memory and 20 GB of disk** to start with.
- **A checkout of DocUp.** Clone `https://github.com/DocUpHQ/DocUp.git` and
  change into the new `DocUp` directory. To install a release, check out its
  tag, such as `git checkout v1.0.0`. Every command on this page runs from
  that directory.

For a trial on your own machine, that is all. The shipped hostnames,
`docup.localhost` and `docup-docs.localhost`, need no DNS: every browser sends
`*.localhost` to your own machine.

For a real installation, you also need:

- **Two hostnames on different registrable domains**: one for the dashboard
  and one for documentation. [Operating DocUp](index.md#docup-needs-two-domains)
  explains why one domain is not enough.
- **DNS records**: an address for the dashboard host and the documentation
  apex, and a wildcard record under the apex, such as `*.docs.example.net`.
- **A certificate** for the dashboard and the documentation apex, with a
  wildcard for the names below the apex. DocUp obtains certificates for custom
  domains, but not for these.
  [The installation's own certificates](tls.md#the-installations-own-certificates)
  shows how to get one and where it goes. If a proxy, load balancer or tunnel
  in front of DocUp provides HTTPS, the certificate is its job instead.
- **Ports 80 and 443** open to the internet, so that certificates can be
  issued and readers can connect.

## Step 1: Create the configuration file

```bash
install -m 600 .env.example .env
```

`.env` holds every setting the installation reads, and once you have
generated them it holds the application key, the audit key and the database
passwords. `install -m 600` makes it readable by your account only; `cp`
would leave it readable by every account on the host. The
[Configuration reference](configuration.md) lists them all.

## Step 2: Make the keys and passwords

```bash
sed -i "s|^APP_KEY=$|APP_KEY=base64:$(openssl rand -base64 32)|; s/^DOCUP_AUDIT_KEY=$/DOCUP_AUDIT_KEY=$(openssl rand -hex 32)/; s/^DB_PASSWORD=$/DB_PASSWORD=$(openssl rand -hex 24)/; s/^DB_ROOT_PASSWORD=$/DB_ROOT_PASSWORD=$(openssl rand -hex 24)/; s/^DB_MAINTENANCE_PASSWORD=$/DB_MAINTENANCE_PASSWORD=$(openssl rand -hex 24)/" .env
```

The command fills in `APP_KEY`, `DOCUP_AUDIT_KEY` and three database
passwords, each only where `.env` has none. DocUp ships no default for any of
them, because a default is one that every reader of the repository knows.

Keep `.env` readable by you alone, with `chmod 600 .env`. No container can
read it, but anyone who can read it on the host holds every password in it.

!!! warning "Back up both keys now, and separately"

    🛑 Losing `APP_KEY` makes every stored secret unreadable, so you would
    enter every identity-provider secret again by hand. Anyone who holds
    `DOCUP_AUDIT_KEY` can forge an entry in the audit log, so keep it apart
    from `APP_KEY`. [Keys, escrow and rotation](keys.md) explains both.

## Step 3: Set your hostnames

For a trial, skip this step.

For a real installation, set your hostnames in `.env`:

```dotenv
DOCUP_APP_HOST=docs-admin.example.com
DOCUP_DOCS_APEX=docs.example.net
DOCUP_PREVIEW_APEX=
DOCUP_ASSET_HOST=assets.docs.example.net
```

| Setting | What it is |
|---|---|
| `DOCUP_APP_HOST` | The dashboard. |
| `DOCUP_DOCS_APEX` | The documentation. Each project is served one name below it, such as `handbook.docs.example.net`. It needs a different registrable domain from the dashboard. |
| `DOCUP_PREVIEW_APEX` | Previews of pull requests. Blank turns them off. They need building, and a hostname on a third registrable domain, such as `previews.example.org`, because they show code that nobody has reviewed. |
| `DOCUP_ASSET_HOST` | Logos and fonts that people upload. A name directly below the documentation apex needs no DNS record or certificate of its own. |

DocUp refuses to start if two of the first three share a registrable domain.
The containers then restart over and over, and `docker compose logs app` names
the two hostnames.

Leave `APP_URL` blank. Links in emails, and passkeys, then use
`DOCUP_APP_HOST`.

Set `DOCUP_HTTP_PORT=80` and `DOCUP_HTTPS_PORT=443` as well. The stack
publishes ports 8080 and 8443 until you do.

Leave `APP_ENV=production` and `APP_DEBUG=false` as they are shipped. Debug
error pages show the request's headers, including the visitor's session
cookie. DocUp refuses debug mode on any hostname that is not a `.localhost`
name.

## Step 4: Start the stack

```bash
docker compose up -d
```

Compose starts the application, a MySQL 8.4 database, Valkey for the cache, a
queue worker and a scheduler. It runs the images of the release you checked
out, so there is nothing to compile and nothing to install on the host but
Docker. [The images](#the-images) says where they come from.

## Step 5: Prepare the installation

```bash
docker compose exec app php artisan docup:install
```

The installer runs the database migrations, then asks for the name, email
address and password of the first administrator. That person becomes the
installation owner and its security administrator.

Read what the installer prints. It checks what a reader's browser will need:

- **Dashboard DNS**: whether the dashboard hostname has an address.
- **Documentation and preview wildcards**: whether a random name under each
  apex resolves.
- **Certificates**: on a real installation, whether certificates can be
  issued. On `.localhost` names there is nothing to issue.

A finding does not stop the installation. DNS is often set up after the
software, so the installer prints the missing record and finishes.
`docup:doctor` asks again each time you run it.

If `APP_KEY` or `DOCUP_AUDIT_KEY` is missing, the installer stops and prints
the command that makes it. No container can read `.env`, so the installer
cannot make a key itself.

## Step 6: Make the audit log append-only

Run these three commands once, after the installer has migrated the database:

```bash
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" docup' < deploy/mysql/init/10-audit-append-only.sql
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" --init-command="SET @docup_app_user = \"$MYSQL_USER\"" docup' < deploy/mysql/init/30-application-principal.sql
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD"' <<< "ALTER USER 'docup_maintenance'@'%' IDENTIFIED BY '$(sed -n 's/^DB_MAINTENANCE_PASSWORD=//p' .env)'"
```

Each command does one thing:

- **The first** makes the audit log append-only, and creates the maintenance
  account that removes old audit records on schedule. The account starts with
  a password that every reader of the repository knows.
- **The second** stops the application's own database account from changing
  any table's definition, so the application cannot remove the first
  command's protection.
- **The third** gives the maintenance account the `DB_MAINTENANCE_PASSWORD`
  you made in step 2.

The commands read the root password and the account name from the database
container's own environment, so you do not type either. All three are safe to
run again. The application cannot do this step for itself, because it would
need privileges it must never hold. [The audit log](audit.md) explains what
the step protects.

!!! warning "Upgrades and restores now need the database's owner"

    🛑 From now on, the application's database account cannot change the
    schema. `docup:upgrade` and `docup:restore` stop before they start and
    tell you to run them as the database's owner.
    [Upgrade DocUp](upgrading.md#run-it-as-the-databases-owner) shows how.

## Step 7: Check the installation

```bash
docker compose exec app php artisan docup:doctor
```

`docup:doctor` checks what nothing else notices. That covers the two domains,
DNS, the audit log's protection, the queue and scheduler, and certificates.
Each line starts with `ok`, `warn` or `FAIL`, and the last line counts them,
for example:

```text
  41 ok, 7 warnings, 0 failures, 0 pending
```

Read every `warn` and `FAIL` line. Each one says what to do about it. Run
`docup:doctor` again after any change to `.env`, after an upgrade, and
whenever something seems wrong. The dashboard's **Health** page, under
**Installation**, shows the same checks.

## Step 8: Sign in

Open the dashboard at `http://docup.localhost:8080`, or at your own dashboard
hostname, and sign in as the administrator you created in step 5.

The documentation apex, `http://docup-docs.localhost:8080` on a trial, shows
the [public project index](project-index.md). It is empty until you publish a
public project.

## Change a setting later

After you change `.env`, run `docker compose up -d`. Compose reads `.env`
only when it creates a container, and `docker compose restart` keeps the old
settings.

## The images

Each release publishes its images at `ghcr.io/docuphq`, tagged with the
release's version and never as `latest`. `compose.yaml` names the version, so
the tag you check out decides which release runs. You do not need an account to
pull them. The release's `VERIFYING.md` lists each image's digest and the
command that checks its signature.

| Image | What it runs |
|---|---|
| `docup` | The application, the queue worker, the scheduler and the containment self-test |
| `docup-runner` | The build runner. Only with building on |
| `docup-proxy` | The proxy that limits what a build can reach. Only with building on |
| `docup-warden`, `docup-fetch`, `docup-build-*` | Started by the runner, once for each build |

The images are built for x86-64. On another processor, or to run a checkout
that is not a release, build them on the host:

```bash
docker compose build
docker compose -f compose.images.yaml build
```

You need the second command only if the installation builds documentation.

## How the containers are locked down

No container mounts the DocUp directory, so none of them can read `.env` or
change the code another container runs. Compose gives each service only the
settings it needs: only the database container gets the database's root
password.

- **The application's containers** run as `www-data` (uid 33), with a
  read-only file system and no Linux capabilities.
- **The database and the cache** run as their images' own accounts
  (uid 999), also with no capabilities. If you mount a directory of your own
  for either one, make uid 999 its owner first.
- **The runner**, only with building on, runs as root, because the container
  runtime's socket requires it. It keeps three capabilities, and holds no
  database password and no key.

Data that must outlive a container is kept in Compose volumes: `db` and
`cache` for the database and the cache, and `artifacts`, `storage`,
`backups`, `spool` and `caddy` for the application.

## Building from repositories

A new installation publishes what you upload: your own CI builds the site, and
DocUp serves it. DocUp can do the building too, and that is **off** until you
turn it on, because of what it requires.

### What you would be allowing

🛑 **Building gives DocUp control of the machine it runs on.**

- **A build runs code from your repositories**: their plugins, their scripts
  and whatever they install. DocUp runs each build in a container of its own,
  with no password, no route to the database and almost no network.
  [The build sandbox](operations.md#the-build-sandbox) describes it.
- **Something has to start those containers.** That is the `runner` service,
  and to do it, the runner holds Docker's socket. Docker has no smaller
  permission to give: whoever controls the socket controls the host, and
  everything else on it.
- **The runner is kept apart for that reason.** It answers no request, shares
  no network with the application or the database, and holds no password and
  no key. It accepts one fixed form of instruction. That makes it hard to
  reach, but it does not make what it holds smaller.

So if you turn building on, **give DocUp a machine of its own**, with nothing
else on it that matters to you. If your security team does not allow a
service to hold Docker's socket, leave building off.

Without building, you lose a push that publishes by itself, previews of pull
requests, and one site built from several repositories. Serving, search,
access control and domains work the same either way.

The runner must be on the same machine as the application, because the two
pass work through a shared directory.

### Turn building on

First choose what separates a build from this machine. DocUp refuses to
start with building on until `DOCUP_BUILD_ISOLATION` in `.env` says:

- `runc` runs every build with no capabilities, a read-only root and fixed
  limits, but on this machine's kernel. It needs nothing installed.
- `gvisor` is the stronger choice. It needs Linux 5.6 or later, with `runsc`
  installed and registered as a Docker runtime. Some generators' native
  extensions do not run under it. To use it, write `gvisor` in place of
  `runc` in the first command below.

```bash
echo 'DOCUP_BUILD_ISOLATION=runc' >> .env
echo 'COMPOSE_FILE=compose.yaml:compose.builds.yaml' >> .env
docker compose -f compose.images.yaml create
docker compose up -d
```

- **The first command** adds `compose.builds.yaml` to the stack. That file adds
  the runner, the proxy that limits what a build can reach, and the setting
  that lets the application build. On Windows, the separator is `;` rather
  than `:`. If `.env` already has a `COMPOSE_FILE` line, add the file to that
  line instead.
- **The second command** fetches the images that builds run in, and starts
  nothing.
- **The third** starts the new services.

`DOCUP_BUILD_ISOLATION` in `.env` sets what separates a build from the host.
It ships unset, and DocUp refuses to start with building on until you set it.

Then run `docup:doctor`. Its **Build network isolation self-test** passes once
the runner has proved that a build cannot reach the database, and that a
request through the egress proxy reaches the host `DOCUP_SELF_TEST_URL` names,
`pypi.org` by default. If PyPI is not on your allowlist, set it to a host that
is, and the runner will start.

🛑 **Whoever can reach the container runtime's socket can read a running
build's secret variables.** DocUp keeps them out of every command line, but
Docker gives them to the container's configuration, which `docker inspect`
shows. The socket already gives root on the host, so keep it to the runner.

### Turning it off again

Remove `compose.builds.yaml` from `COMPOSE_FILE` in `.env`, then remove the
services it started:

```bash
docker compose up -d --remove-orphans
```

Everything already published stays published.

### Pin the images builds run in

The runner never pulls an image: a build runs in an image that is already on
the host. `docker compose -f compose.images.yaml create` puts them there.
Without them, the runner's own self-test fails and no build starts.

A tag can be moved to a different image. To hold builds to the exact images
of a release, add the release's `build-images.env` file to `.env`, then
recreate the containers. Check its signature first: the file chooses the
images that run untrusted builds, and everything in it becomes DocUp's
environment. The check needs [cosign](https://docs.sigstore.dev/cosign/system_config/installation/)
3 or newer:

```bash
base=https://github.com/DocUpHQ/DocUp/releases/download/v1.0.0
curl -fsSLO "$base/build-images.env"
curl -fsSLO "$base/build-images.env.cosign.bundle"
cosign verify-blob \
  --bundle build-images.env.cosign.bundle \
  --certificate-identity 'https://github.com/DocUpHQ/DocUp/.github/workflows/release.yml@refs/tags/v1.0.0' \
  --certificate-oidc-issuer https://token.actions.githubusercontent.com \
  --certificate-github-workflow-trigger push \
  build-images.env
cat build-images.env >> .env
docker compose up -d
```

`cosign verify-blob` prints `Verified OK`. If it prints anything else, do not
add the file. The release's `VERIFYING.md` explains the check.

`build-images.env` gives each image's digest. `docup:doctor` warns under
**Build image pinning** until you add it. The digest also decides whether a
project needs building again, so without it a fixed build image does not
reach a project that has not changed.

## Create the first administrator from a script

`docup:install` asks for the first administrator when it has a terminal. A
provisioning script has none, so name the account with options and pass the
password in a file or a pipe:

```bash
printf '%s' "$ADMIN_PASSWORD" | docker compose exec -T app php artisan docup:install \
    --no-interaction --admin-name='Grace Hopper' --admin-email=grace@example.com \
    --admin-password-file=/dev/stdin
```

There is no `--admin-password` option, because an option's value is kept in
the shell's history and shown in the process list. The password must meet the
same rules as one typed at the prompt. Without `--admin-email`, the installer
creates no administrator.

If you name an administrator and the installer cannot create the account, for
example because the password does not meet the rules or the file is empty, the
command exits with status 1, so a provisioning script stops there.

## Understand the DNS and clock checks

Two of `docup:doctor`'s checks need explaining, because what they can prove is
not obvious from the line they print.

### The DNS wildcard

`docup:doctor` looks up a random name under your documentation apex, such as
`docup-doctor-<random>.docs.example.com`. Nobody created that name, so only a
wildcard record can answer it. An answer proves the wildcard exists. Looking
up the apex itself would succeed with or without a wildcard.

| Report | What it means |
|---|---|
| `*.docs.example.com answers for a name nobody created` | Healthy. |
| `no wildcard record: a random label resolves to nothing` | **Every project you create is unreachable.** A failure: add the wildcard record. |
| `resolves on this network and not on the internet` | A warning. The record exists on your own DNS server only. If DocUp is only for your network, set `DOCUP_INGRESS_ADDRESSES` to the address in the report, and the check passes. If it is not, create the record in public DNS. |
| `cannot confirm: fewer than two resolvers answered` | A warning. A resolver had a bad minute, so run the check again. |
| `cannot confirm: the configured resolvers disagree` | A warning. A DNS change has reached some resolvers and not others, so run the check again in a few minutes. |
| `cannot check: no DNS-over-HTTPS resolvers are configured` | Nothing is proven either way. Set `DOCUP_DNS_RESOLVERS`. |
| `docs.localhost is a .localhost name` | The trial default. Every name under it reaches your own machine. |

The dashboard has its own row, **Dashboard DNS**. The dashboard is one
hostname, so that row looks up its address. No address at all is a failure.
An outage, a disagreement, or an answer with only private addresses is a
warning that says which.

The preview apex gets the same wildcard check, as a warning rather than a
failure: previews that do not work are a problem, but the installation is
still up.

The check does not test whether the wildcard points at this installation.
With anycast, round-robin DNS or a CDN in front, the apex and a random name
can answer differently on a healthy installation. DocUp checks where each
hostname points when it issues a certificate for it instead.

### The clock

DocUp decides some things by comparing the application's clock with the
database's. The application writes the time a reader's access expires, and
MySQL compares it with its own clock. If the two drift apart, people are signed
out early and SAML sign-ins are accepted late, while every part reports itself
healthy.

- **Over 2 seconds of difference** is a warning. Below that, the reading is
  noise.
- **Over 120 seconds** is a failure. At that difference, SAML identity
  providers' assertions start to be refused, so some single sign-ons already
  fail.
- **A time zone other than UTC**, in the application or in the database
  session, is a failure that no setting changes. Every stored time assumes
  UTC. With another time zone, scheduled clean-up would delete data early.

🛑 **The check cannot prove that the host's clock is right.** If both clocks
are wrong together, nothing inside the host can see it. Run NTP on the host.
DocUp reports the one symptom it can see: an audit entry dated in the future,
which means the clock has gone backwards since that entry was written.

## Next steps

- [Publish your first project](first-project.md): create a project and
  publish a page in a few minutes.
- [Domains and certificates](tls.md): set up HTTPS for a real installation.
- [Back up and restore](backup.md): schedule backups before you rely on the
  installation.
- [Let AI agents read your documentation](agents.md): off until you turn it on.
- [Configuration reference](configuration.md): every setting in `.env`.
