# Operating DocUp

This guide is for the operator: the person who installs DocUp and keeps it
running. It covers installing, domains and certificates, who can read what,
backups, upgrades and monitoring.

If you write documentation in a repository, see *Writing for DocUp* in the
navigation. The `.docup.yaml` reference is there too.

## Get started

- **[Install DocUp](installing.md)**: bring DocUp up with Docker Compose on
  one host, then check it with `docup:doctor`.
- **[Publish your first project](first-project.md)**: create a project,
  upload a built site and read it in a browser.

## DocUp needs two domains

DocUp serves from two registrable domains, and it does not start with only
one. A **registrable domain** is the name you buy from a registrar, such as
`example.com`. Two subdomains of the same registrable domain do not count as
two.

| Domain | What it serves | Example |
|---|---|---|
| The dashboard | Sign-in, projects, builds and settings | `docs-admin.example.com` |
| The documentation apex | Built documentation, on one subdomain per project and on custom domains | `docs.example.net` |

Built documentation is HTML and JavaScript written by whoever controls a
repository. On the dashboard's domain, a page could set cookies that the
dashboard reads. Keeping the two domains apart is what makes it safe to let
any repository publish.

For a trial on a laptop, the `DOCUP_UNSAFE_SINGLE_ORIGIN` setting lets DocUp
run on one domain. It makes every project public, so it is not for a real
installation. [Unsafe modes](operations.md#unsafe-modes) lists what it turns
off.

## Publish and serve

- [Connect repositories](repositories.md): connect a git provider, so that a
  push can publish.
- [Composition modes](composition.md): serve one site from several
  repositories, and choose between the two ways of combining them.
- [Redirects, 404 pages and crawlers](redirects.md): keep old links working,
  and control what search engines and AI crawlers see.
- [The public project index](project-index.md): the list of public projects
  that DocUp shows at the documentation apex.
- [Domains and certificates](tls.md): serve a project on its own domain, with
  certificates DocUp obtains or ones you bring.
- [Let AI agents read your documentation](agents.md): let AI assistants search
  it, each limited to what its reader may read.
- [Migrate to and from DocUp](migrating.md): import projects from Read the
  Docs, move a project between installations, or leave.

## Control who can read it

- [Who can read your documentation](access.md): visibility levels, reader
  policy rules, and what a refused reader sees.
- [Private documentation without an identity provider](providers.md):
  passwords, share links, reader tokens and IP allowlists.
- [Connect an OpenID Connect provider](oidc.md): let readers sign in with
  your organisation's accounts.
- [Connect a SAML provider](saml.md): the same, for a SAML 2.0 identity
  provider.
- [Directories and edge identity](directories.md): LDAP, client
  certificates, and sign-in handled by a proxy in front of DocUp, set up from
  the command line for the whole installation.
- [Check your access rules](assurance.md): the policy simulator, the nightly
  policy linter and multi-factor enforcement.

## Dashboard accounts

- [Dashboard sign-in](authentication.md): passwords, lockouts and every way a
  person can prove who they are.
- [Roles and capabilities](roles.md): what each dashboard role can do.
- [Sessions](sessions.md): how long people stay signed in, and how sign-out
  reaches every device.

## What readers see

- [Branding and themes](branding.md): your logo, colours and fonts, and the
  contrast checks a theme must pass.
- [Reader chrome](addons.md): the header, version menu, search box and
  banners that DocUp adds around your documentation.
- [Search](search.md): what is indexed, how to choose a search engine, and
  the search API.
- [Analytics and page feedback](analytics.md): page-view counts that store
  no personal data, and when you are allowed to turn them on.

## Connect other systems

- [Webhooks](webhooks.md): send events to your own systems, and verify each
  delivery.
- [Notifications](notifications.md): which events email people, and how each
  person chooses what they receive.

## Run and maintain

- [Running DocUp](operations.md): the services that must run, maintenance
  mode, unsafe modes and feature flags.
- [Monitoring](monitoring.md): metrics, alerts and logs, and the request
  identifier that joins them.
- [Storage, quotas and retention](storage.md): limits per organisation and
  project, and how DocUp reclaims space.
- [The audit log](audit.md): what is recorded, and how to prove nobody
  altered it.
- [Back up and restore](backup.md): what a backup holds, and how to restore
  it on the same or a different host.
- [Keys, escrow and rotation](keys.md): the three keys an installation
  depends on, and how to replace one.
- [Upgrade DocUp](upgrading.md): move to a new release, and what the
  upgrade checks first.
- [Incident runbooks](incidents.md): what to do during a request flood or
  when certificates stop issuing.
- [Data protection and retention](data-protection.md): subject-access
  requests, erasure, and what DocUp sends anywhere.

## Reference

- [Configuration reference](configuration.md): every setting in the
  installation's `.env` file.
- [Command line](cli.md): every `docup:` command, and what DocUp promises
  about them.

## Security and accessibility

- [ASVS 5.0.0 self-assessment](asvs.md): DocUp's own assessment against each
  requirement of the OWASP Application Security Verification Standard, with the
  tests that check it.
- [Accessibility statement](accessibility.md): how accessible DocUp is, and
  how to report a problem.
- [Accessibility conformance report](accessibility-report.md): each WCAG 2.2
  criterion, with its result.

## What DocUp does not do

These limits are stated here so that you know them before you install:

- **No serve-time rewriting of documentation.** Nothing in the request path
  reads or changes a page of your documentation. DocUp decides whether the
  reader may have the file, and the web server sends it. The reader chrome is
  added once, when DocUp receives a build.
- **No open core.** There is no licence check and no feature behind a paid
  plan. A test fails DocUp's own build if one appears.
- **No unsigned webhook endpoint.** Every incoming webhook must be signed, and
  DocUp refuses one it has seen before. An unsigned endpoint would let anyone
  start builds.
- **No Helm chart, and no multi-replica validation.** The supported
  deployment is `docker compose` on one host. More hosts might work, but
  nobody has tested it. [More than one host](operations.md#more-than-one-host)
  lists what a second host would need.
