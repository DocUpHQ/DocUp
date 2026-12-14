# Operating DocUp

DocUp is a self-hosted documentation portal: a Read the Docs alternative you
run yourself, under Apache-2.0, with no open core and no licence key.

This guide is for the person who installs and runs it. **Writing for DocUp**
is for the person who writes documentation in a repository, and the
**`.docup.yaml` reference** is the per-key contract. Both are in the
navigation beside this guide.

!!! note "Why those two are not links"

    This manual is three repositories composed into one site, and a
    cross-repository link has no spelling that is correct in both places: a
    relative path is wrong once a component is mounted somewhere else, and
    the serve-time form DocUp provides for exactly this
    (`/_/x/<component>/<path>`) is a dead link in the plain `mkdocs build`
    fallback. Moving between guides is the navigation's job, which is the
    layer designed to span components.

## Two origins, and why that is not negotiable

DocUp serves from **two registrable domains** and refuses to boot if you give
it one:

| Origin | What it serves |
|---|---|
| the dashboard | the application: sign-in, projects, builds, settings |
| the documentation apex | built documentation, on per-project subdomains and custom domains |

Built documentation is attacker-controlled HTML and JavaScript. On a shared
registrable domain it can set cookies the dashboard will read, `Clear-Site-Data`
across tenants, and reach anything a subdomain of the dashboard is trusted for.
Separating the origins is what makes "any repository may publish here" safe,
so the boot assertion is deliberate rather than fussy.

There is one escape hatch, `DOCUP_UNSAFE_SINGLE_ORIGIN`, and it forces every
project public and disables private sharing, tenant CSS and shared-origin
mounts. It exists for a laptop, not for an installation.

With the flag set, every reader is treated as the public. A project is created
public and cannot be made anything else. A project that was private before you
set the flag is not published: its documentation is not served at all until you
make it public or remove the flag.

## What a stranger sees at your apexes

Three URLs on the documentation apex answer to anyone, before any project is
involved:

| URL | What it is |
|---|---|
| `https://docs.example.com/` | the installation's project index |
| `https://docs.example.com/robots.txt` | that index's own crawl rules, offering the sitemap below |
| `https://docs.example.com/sitemap.xml` | one URL per publicly-existing project |

The index lists a project when **all four** of these are true, and the fourth
catches more installations than you would expect:

1. the project's visibility is `public`;
2. it is not deleted;
3. it has at least one *published* version that is itself `public`;
4. it has a canonical mount on a host that can serve.

A project missing any of them is simply absent, with no placeholder and no
explanation. If a project you expect is missing, check 3 and 4 first: a project
set to public with nothing published yet, or whose canonical domain is still
`pending` verification, is not listed — because the page is a set of links and a
link that 404s is worse than no link.

🛑 **The page cannot tell a visitor what it left out, and that is deliberate.**
There is no total, no "showing 3 of 11", no pagination and no empty-state
wording that distinguishes "nothing is public here" from "nothing exists here".
A count would tell a stranger how many private projects you have, which is the
fact the filter exists to withhold. For the same reason the list does **not**
grow when one of your own people signs in: it is the installation's statement
of what exists publicly, not a personalised listing. Your own project list is
in the dashboard.

The same page is served at the dashboard root to signed-out visitors, so
somebody arriving at `https://docup.example.com` sees what the installation
publishes rather than a bare sign-in form. That copy is marked `noindex` and
points at the documentation apex as canonical, so the two are never indexed as
two different pages.

### Branding, and what it will not carry

The page uses your **installation** branding — name, logo, favicon, theme
tokens — resolved through the same path the sign-in pages use, which has no way
to express a single tenant. A project's own logo cannot appear here even by
misconfiguration; it is not merely omitted from the template.

### If you do not want an index at all

Set every project to a visibility other than `public`. The page then renders
its empty state, which says nothing about why. There is no switch that turns
the route off: `robots.txt` has to be answered by *something* — see the note on
that in [Installing](installing.md) — and a page that 404s next to a
`robots.txt` that does not is a worse story than an empty list.

## What DocUp does not do

Stated here because an operator evaluating it deserves the boundaries up
front, not after the migration:

- **No serve-time rewriting of documentation.** Nothing in the request path
  reads or modifies a documentation byte: the application authorises and the
  web server sends the file. Reader chrome is injected once, at artifact
  ingest.
- **No open core.** There is no entitlement check, no licence path and no
  feature behind a plan. An architecture test fails the build if one appears.
- **No unsigned webhook endpoint.** Every incoming hook is signed and
  replay-checked; the generic unsigned endpoint other products ship is a
  build-trigger oracle and does not exist here.
- **No Helm chart, and no multi-replica validation.** The supported
  deployment is `docker compose` on one host. It will probably work on more;
  nobody has proven it, and a deployment shape nobody has tested is not one
  this guide will recommend.

## Where to go next

- [Installing](installing.md) — the compose stack, the one manual step, and
  what `docup:doctor` checks.
- [Composition modes](composition.md) — how one project serves several
  repositories, and the behaviour table that differs between the two modes.
- [Redirects and crawlers](redirects.md) — keeping a URL somebody linked to,
  and the twelve documented cases.
- [Who may read it](access.md) — the one decision behind every reader request,
  and the 48 combinations it is asserted on.
- [Private without an IdP](providers.md) — passwords, share links and reader
  tokens, and why a broken provider answers 503 rather than falling back.
- [Connecting an IdP](oidc.md) — OpenID Connect, one redirect URI for every
  domain, and the eight protocol checks you cannot switch off.
- [Connecting SAML](saml.md) — what DocUp does and does not implement of
  SAML 2.0, and the refusals that are not configurable.
- [Proving who may read it](assurance.md) — the policy simulator, the nightly
  linter and multi-factor enforcement. Read this one before you trust a policy.
- [Running it](operations.md) — the scheduler, backups, the build sandbox.
