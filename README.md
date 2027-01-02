<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="resources/brand/docup-logo-dark.svg">
    <img src="resources/brand/docup-logo.svg" alt="DocUp" width="300">
  </picture>
</h1>

**Your docs, your servers, nothing held back.**

[![Test coverage](https://codecov.io/gh/DocUpHQ/DocUp/branch/development/graph/badge.svg)](https://app.codecov.io/gh/DocUpHQ/DocUp)
[![Quality gate](https://sonarcloud.io/api/project_badges/measure?project=DocUpHQ_DocUp&metric=alert_status)](https://sonarcloud.io/project/overview?id=DocUpHQ_DocUp)
[![CodeRabbit reviews](https://img.shields.io/coderabbit/prs/github/DocUpHQ/DocUp?label=CodeRabbit%20reviews)](https://github.com/DocUpHQ/DocUp/pulls?q=is%3Apr+reviewed-by%3Acoderabbitai%5Bbot%5D)

A self-hosted documentation portal. Upload the site your own CI builds, or let
DocUp build it from your repository, and it is served on your own domains:
versioned, searchable, and private if you want it private.

A Read the Docs alternative you run yourself. Apache-2.0, no open core: there
is no entitlement check anywhere in the codebase and an architecture test fails
the build if one appears.

```
MkDocs · Sphinx · mdBook · Docusaurus → built in a sandbox → served from your domains
```

---

## Install it

**Fifteen minutes on a clean host, to a running installation you are signed in
to.** Follow this verbatim; every command is meant to be pasted.

### 0. What you need

- **Docker** with Compose v2 (`docker compose version` prints 2.x).
- **Two hostnames on different registrable domains.** Not two subdomains of one
  domain. For a local trial the defaults below need no DNS at all.
- 4 GB of RAM and 20 GB of disk to start with.

🛑 **The two domains are not negotiable and DocUp refuses to boot without
them.** Built documentation is attacker-controlled HTML and JavaScript. On a
shared registrable domain it can set cookies your dashboard will read and
`Clear-Site-Data` across your tenants. Separating the origins is the whole
reason "any repository may publish here" is safe. There is an escape hatch for
a laptop, `DOCUP_UNSAFE_SINGLE_ORIGIN`, and it forces every project public.

### 1. Clone and configure

```bash
git clone https://github.com/DocUpHQ/DocUp.git
cd DocUp
install -m 600 .env.example .env
```

`install -m 600` rather than `cp`: `.env` will hold the application key, the
audit key and the database passwords, so only your account may read it.

That is the development branch. To install a release, check out its tag first
(`git checkout v1.0.0`): Compose then runs that release's signed images. Where
there is no image to pull, it builds them from this directory instead, which
takes some minutes longer.

Make the installation's own keys and database passwords. Nothing ships with a
default, because a default is one every reader of this repository holds:

```bash
sed -i "s|^APP_KEY=$|APP_KEY=base64:$(openssl rand -base64 32)|; s/^DOCUP_AUDIT_KEY=$/DOCUP_AUDIT_KEY=$(openssl rand -hex 32)/; s/^DB_PASSWORD=$/DB_PASSWORD=$(openssl rand -hex 24)/; s/^DB_ROOT_PASSWORD=$/DB_ROOT_PASSWORD=$(openssl rand -hex 24)/; s/^DB_MAINTENANCE_PASSWORD=$/DB_MAINTENANCE_PASSWORD=$(openssl rand -hex 24)/" .env
```

🛑 **Back up both keys now, and separately.** Losing `APP_KEY` makes every
stored provider secret unrecoverable — you would re-enter every
identity-provider secret by hand. Whoever holds `DOCUP_AUDIT_KEY` can forge an
audit anchor, so it does not belong in the same place as `APP_KEY`.
See [Keys, escrow and rotation](docs/operator/docs/keys.md).

The shipped host names are `docup.localhost` and `docup-docs.localhost`. Those
are two different registrable domains, every browser resolves `*.localhost` to
the loopback, and nothing needs editing to try it. For a real installation, set
these four in `.env`:

```dotenv
DOCUP_APP_HOST=docs-admin.example.com
DOCUP_DOCS_APEX=docs.example.net
DOCUP_PREVIEW_APEX=
DOCUP_ASSET_HOST=assets.docs.example.net
```

A blank `DOCUP_PREVIEW_APEX` turns pull-request previews off. To have them,
give it a hostname on a **third** registrable domain, such as
`previews.example.org`: previews show code nobody has reviewed yet, and DocUp
refuses to boot if they share a domain with either of the other two.

The file ships `APP_ENV=production` and `APP_DEBUG=false`, so an installation
made from it is safe by default. Leave them that way on any host other people
can reach. Debug mode is refused at boot on any origin that is not a
`.localhost` name, because its error pages show the request's headers, the
session cookie included. To work on DocUp itself, see
[CONTRIBUTING.md](CONTRIBUTING.md).

### 2. Bring up the stack

```bash
docker compose up -d
```

The images hold the application, built: there is nothing to compile, and
nothing to install on your host but Docker. The application runs as an ordinary
user on a read-only filesystem, and no container can see this directory.

### 3. Prepare the installation

```bash
docker compose exec app php artisan docup:install
```

Read what it prints. It runs the migrations and creates your first
administrator. If a key is missing it stops, and gives you the command that
makes one.

🛑 **After changing `.env`, `docker compose restart` will not do.** Compose
reads the file **when a container is created**, and restart reuses the
environment the container already has. Run `docker compose up -d` instead.

### 4. The one manual step

Two scripts and one password, as the database's administrator, once the
installer has migrated:

```bash
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" docup' < deploy/mysql/init/10-audit-append-only.sql
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" --init-command="SET @docup_app_user = \"$MYSQL_USER\"" docup' < deploy/mysql/init/30-application-principal.sql
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD"' <<< "ALTER USER 'docup_maintenance'@'%' IDENTIFIED BY '$(sed -n 's/^DB_MAINTENANCE_PASSWORD=//p' .env)'"
```

The first makes the audit log append-only and creates the maintenance account
that partition work and the audit log's retention run as. The second takes
every privilege that changes a table's definition away from the application's
own database account, so that it cannot remove the first one's guards. The
last line gives the maintenance account the password you made in step 1, in
place of the one the script ships with. The application genuinely cannot do any
of it for itself: it takes privileges it must never hold. `docup:doctor` fails
until all three have run.
[The reasoning is here](docs/operator/docs/audit.md#why-the-append-only-step-is-manual).

🛑 From then on the application's account cannot migrate, so upgrades and
restores run as the database's owner:
[upgrading](docs/operator/docs/upgrading.md#run-it-as-the-databases-owner).

The password and the account name come from the **database container's own
environment**, so you do not need to know them and nothing of yours has to
hold them. All three are safe to run twice.

### 5. Check it

```bash
docker compose exec app php artisan docup:doctor
```

Sixty-three checks (63). It is meant to be read, not merely to exit zero: it
finds a missing DNS wildcard, weak Argon2 parameters, an exposed phpMyAdmin, a
non-TLS database link, debug mode left on in production, a serving domain with
no HSTS policy, a shared-origin hostname nobody acknowledged, an unsandboxed build runtime, a missing next-month partition, a
cached private asset, an unbuilt dashboard, an ACME directory with no account
behind it, and an application account that can still alter its own audit log.
A failure names the remedy rather than the symptom.

### 6. Open it

| | |
|---|---|
| Dashboard | `http://docup.localhost:8080` |
| Documentation | `http://docup-docs.localhost:8080` |

The documentation apex serves your installation's project index: a
visibility-filtered list of what you publish, with its own `robots.txt` and
`sitemap.xml`. It is empty until you add a project, and it says nothing about
how many private ones you have.

Sign in on the dashboard. It creates, lists and configures projects (an
organisation's **New project** page makes one), and the organisation's
**Repositories** page connects the repositories they build from. A component,
which joins a repository to a project, is created through the API, which can do
all of the rest too. Mint yourself a token for it:

```bash
docker compose exec app php artisan docup:tokens:create you@example.com <organisation> \
    --capability=organisation.repository.manage \
    --capability=organisation.component.manage \
    --capability=project.create --capability=project.update
```

With it, the first project takes six calls: `POST /api/v3/repositories`,
`POST /api/v3/components`, `POST /api/v3/components/{component}/sources`,
`POST /api/v3/projects`, `POST /api/v3/projects/{project}/versions`, and
`POST /api/v3/projects/{project}/versions/{version}/mounts`.
`/api/v3/openapi.json` on the dashboard host describes every path: the
fields each request takes, its query parameters, and each response. And
[Your first project](docs/operator/docs/first-project.md) walks the shortest
path to a published page. A test runs every command on that page.

Connecting a repository builds nothing until building is on (step 7). A build
starts when the repository's push webhook arrives at `/_/webhook/{integration}`,
on a schedule (`POST /api/v3/projects/{project}/schedules`, which needs the same
`project.update`), or when you select **Build now** on the project's **Versions**
page. A token holding `project.version.publish` starts one through the API's
`/api/v3/projects/{project}/versions/{version}/builds` too.

Contributing rather than operating? `compose.source.yaml` runs your checkout in
place of the images' code, and `compose.dev.yaml` adds MailPit and
phpMyAdmin — both bound to loopback, and both **absent from `compose.yaml` as
images** rather than merely switched off. [CONTRIBUTING.md](CONTRIBUTING.md) has
the development setup and the quality gates.

### 7. Building from your repositories, if you want DocUp to

An installation starts with building **off**. You build in your own CI, as many
teams already do, and [upload the result](docs/operator/docs/first-project.md).
Nothing in DocUp can control Docker, and no repository's code runs here.

DocUp can also do the building. 🛑 That takes control of Docker, which is
control of the whole machine, so decide it on purpose and give DocUp a machine
of its own. [Building from repositories](docs/operator/docs/installing.md#building-from-repositories)
says exactly what you would be allowing, and the three commands that turn it
on.

### For a real installation, before you let anyone in

Four things, each one page:

1. **[Wildcard DNS](docs/operator/docs/installing.md#the-dns-wildcard)** —
   `*.docs.example.net` must resolve here. Without it every project you create
   is unreachable, and `docup:doctor` fails on it first.
2. **[TLS and certificates](docs/operator/docs/tls.md)** — mandatory on every
   serving host. A custom domain's certificate is obtained on demand. The
   installation's own names (`DOCUP_APP_HOST`, the documentation apex and its
   wildcard) are not: import a certificate for them, or put a proxy that
   provides HTTPS in front. Publish the standard ports by setting
   `DOCUP_HTTP_PORT=80` and `DOCUP_HTTPS_PORT=443` in `.env`; the shipped
   8080 and 8443 are for a laptop. 🛑 Port 80 must stay published, or every
   public issuance fails at the CA with nothing logged on this side.
3. **[Backups](docs/operator/docs/backup.md)** — `docup:backup` has a required
   ordering, and the restore drill runs in CI on every release so the procedure
   is known to work rather than assumed to.
4. **[Who may read it](docs/operator/docs/access.md)** — four visibility levels,
   one authorisation function, and a simulator that tells you what a given
   reader would actually get.

---

## What it does

- **Builds in a sandbox, when you turn building on.** MkDocs, Sphinx, mdBook,
  Docusaurus and plain static output, each in a pinned image with no network
  except an allowlist. A build cannot reach your database, your other tenants,
  or the internet at large.
- **Serves without PHP in the path.** The application authorises; the web
  server sends the file. 🛑 Nothing reads or rewrites a documentation byte at
  request time — reader chrome is injected once, at ingest.
- **Versions and languages** with the URL grammar you already have, so a
  Read the Docs import keeps resolving at its old URLs.
- **Private documentation** behind your own identity provider: OIDC, SAML,
  LDAP, or DocUp's own reader accounts. Four visibility levels, decided at
  request time by one function.
- **Composes several repositories into one manual**, which is how this
  repository's own documentation is served.
- **Pull-request previews** on their own hosts, never indexed.
- **Search** across a project or a whole collection, with the reader's own
  permissions applied.
- **Custom domains** with automatic TLS, or bring your own certificate, or
  terminate in front of DocUp.

## What it deliberately does not do

Stated up front, because finding out after a migration is worse:

- **No serve-time rewriting of documentation.** If you want a banner on every
  page, it is injected at ingest, not at request time.
- **No open core.** No entitlement check, no licence key, no feature behind a
  plan — enforced by an architecture test, not by a promise.
- **No unsigned webhook endpoint.** Every incoming hook is signed and
  replay-checked. The generic unsigned endpoint other products ship is a
  build-trigger oracle.
- **No Helm chart, and no multi-replica validation.** The supported deployment
  is `docker compose` on one host. It will probably work on more; nobody has
  proven it, and we would rather say so.

[The operator guide states each of these with its
reason](docs/operator/docs/index.md#what-docup-does-not-do).

---

## Documentation

DocUp serves its own manual, composed from three repositories. The sources are
in `docs/` and build with plain `mkdocs build` as well — deliberately, so a
broken DocUp cannot take its own manual offline.

| | |
|---|---|
| [Operating DocUp](docs/operator/docs/index.md) | install, run, back up, upgrade |
| [Incident runbooks](docs/operator/docs/incidents.md) | a flood you cannot cache away; certificates that have stopped issuing |
| [AI agents](docs/operator/docs/agents.md) | let AI assistants search your documentation over MCP: read-only, off by default, and limited to what each reader may read |
| [Writing for DocUp](docs/author/docs/index.md) | `.docup.yaml`, builds, navigation |
| [`.docup.yaml` reference](docs/reference/docs/index.md) | every key, generated from the schema |
| [Documentation skills](skills/README.md) | teach an AI agent to write documentation, in every toolchain DocUp builds |
| [DocUp for AI agents](AGENTS.md) | what an agent reads to install, run or change DocUp |
| [Accessibility statement](docs/operator/docs/accessibility.md) | what meets WCAG 2.2 AA, what does not yet, and who to write to |

## Project

| | |
|---|---|
| [CONTRIBUTING.md](CONTRIBUTING.md) | DCO, the quality gates, how to get a change in |
| [GOVERNANCE.md](GOVERNANCE.md) | release cadence, the support window, backports, the security-release process |
| [SECURITY.md](SECURITY.md) | reporting a vulnerability, and what is in scope |
| [TRADEMARKS.md](TRADEMARKS.md) | what a fork may call itself |
| [LICENSE](LICENSE) | Apache-2.0 |

Every release publishes its container images on GitHub's registry
(`ghcr.io/docuphq`), each scanned, signed by its digest and carrying an SBOM of
what is inside it. Beside them are the source archive, two SBOMs of it
(CycloneDX and SPDX), a signature over each of the three and an in-toto
attestation tying each SBOM to the archive. All are verified in the release run
against the one workflow allowed to sign them, and nothing is published until
the gate has passed on the tagged commit. `VERIFYING.md` ships with them and shows the commands.
