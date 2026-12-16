# Migrating in, and leaving

Two directions, deliberately. A documentation portal you cannot leave is a
portal you should not have moved to, so the export is built and tested in the
same phase as the import.

## Coming from Read the Docs

```
docup:import:rtd <rtd-project-slug> [--organisation=<slug>]
```

The bare command is a **dry run**. It reads everything, reports what it would
do and what it cannot do, and writes nothing. Add `--commit` when the report
reads the way you expect.

```
# See what would happen
php artisan docup:import:rtd acme-sdk

# Do it
php artisan docup:import:rtd acme-sdk --commit
```

### What crosses

| Read the Docs | DocUp |
|---|---|
| Project | Project, with its slug |
| Versioning scheme | `projects.versioning_scheme`, one for one — so your URL shape is unchanged |
| Version (branch) | A `channel` version |
| Version (tag) | A `release` version |
| `default_version` | The project's default-version pointer |
| `hidden: true` | An unlisted version — present and served, absent from the flyout |
| *Page* redirect | A version-agnostic rule, with `:splat` when it had a wildcard |
| *Exact* redirect | An exact rule, plus a trailing-slash twin |
| *HTML to clean URL* | A `clean_url` rule |
| *Clean URL to HTML* | An `html_extension` rule |
| Subproject | A collection member at `/projects/<alias>/`, alias unchanged |
| Translation | A **version** of the same project in that language, in a translation group |
| Custom domain | An unverified domain claim |
| Maintainer | An invitation, if you supply an address — see below |

### What cannot cross, and why

Four things are not a limitation of the importer. They are properties of what
Read the Docs publishes, and the import report names each one it hits.

- **Email addresses.** Read the Docs' API carries a username and no address,
  anywhere, for anybody. So an invitation needs an address from you:
  `--maintainer=rbrennan:rowan@example.com`, repeatable, with
  `--invited-by=you@example.com` naming the administrator the invitation comes
  from. Without an address, the username is reported and nothing is sent — an
  invitation to a guessed address is an access grant sent to a stranger.
  DocUp does not send the invitation for you: the committed run prints each
  maintainer's acceptance link **once**, and `--json` carries it under
  `invitations`, because only a hash of the code is kept. Send it to them. A
  dry run names who would be invited and prints no link, because its
  invitation is rolled back with everything else.
- **Custom domains.** There is no API endpoint that lists them. The importer
  finds the one in the project's documentation URL; add any others with
  `--domain=docs.example.com`, repeatable.
- **Slugs with a dot, or over 64 characters.** A DocUp project slug is a path
  segment under a stricter grammar. Rename on the way in with
  `--rename=my.project:my-project`.
- **Redirect types with no equivalent.** Read the Docs has four documented
  types and all four cross. Anything else is reported rather than guessed at.

### The `READTHEDOCS_*` variables your build sees

Many `conf.py` files branch on `READTHEDOCS` and read the variables beside it,
and `sphinx-rtd-theme` consumes several. DocUp sets the same fourteen names, so
those files keep working, with one difference you must know before you
migrate: **four of them are never set.**

A DocUp build belongs to a **component**, not to a project, and one build is
reused by every project that mounts it. A value that differs per consuming
project — its name, its version slug, its language, its canonical URL —
cannot be baked into a build shared by several. So those four are not set at
all. They are not set to an empty string: a `conf.py` that tests
`"READTHEDOCS_CANONICAL_URL" in os.environ` takes the branch for "not on Read
the Docs".

<!-- BEGIN GENERATED: readthedocs-variables -->

| Variable | Scope | DocUp name | Value |
|---|---|---|---|
| `READTHEDOCS` | installation | `DOCUP` | always the literal `True`, the exact string `conf.py` files compare against |
| `READTHEDOCS_CANONICAL_URL` | project | — | **never set**: the canonical URL is emitted when the page is served (§8.11.9), because it changes per domain |
| `READTHEDOCS_GIT_CLONE_URL` | component | `DOCUP_GIT_CLONE_URL` | the component's repository URL, with any credentials removed |
| `READTHEDOCS_GIT_COMMIT_HASH` | component | `DOCUP_GIT_COMMIT_HASH` | the full commit SHA being built |
| `READTHEDOCS_GIT_IDENTIFIER` | component | `DOCUP_GIT_IDENTIFIER` | the ref being built: a branch or tag name |
| `READTHEDOCS_LANGUAGE` | project | — | **never set**: the consuming project's language |
| `READTHEDOCS_OUTPUT` | installation | `DOCUP_OUTPUT` | `/workspace/output`, the directory a build writes its site into |
| `READTHEDOCS_PRODUCTION_DOMAIN` | installation | `DOCUP_PRODUCTION_DOMAIN` | the installation's documentation origin (`DOCUP_DOCS_APEX`), not a project's domain |
| `READTHEDOCS_PROJECT` | project | — | **never set**: a build is shared by every project that mounts it |
| `READTHEDOCS_REPOSITORY_PATH` | installation | `DOCUP_REPOSITORY_PATH` | `/workspace/source`, the checked-out source |
| `READTHEDOCS_VERSION` | project | — | **never set**: the consuming project's version slug, which differs per project |
| `READTHEDOCS_VERSION_NAME` | component | `DOCUP_VERSION_NAME` | the **ref's** label (`main`, `v2.1`), which the component owns |
| `READTHEDOCS_VERSION_TYPE` | component | `DOCUP_VERSION_TYPE` | `branch`, `tag` or `external` |
| `READTHEDOCS_VIRTUALENV_PATH` | installation | `DOCUP_VIRTUALENV_PATH` | `/workspace/venv` |

<!-- END GENERATED: readthedocs-variables -->

Every `READTHEDOCS_*` name that is set also has a `DOCUP_*` twin with the same
value. New configuration should read the twin.

🛑 **`build_context_mode: project_bound` is not available.** The specification
describes it as an opt-in that would set the four project variables, at the
cost of the build no longer being shared between projects. It is not
implemented: neither the API nor the dashboard offers it, and a component set
to it is refused at the Plan step with `config.project_bound_unavailable`
rather than built without the variables it asked for. If your theme wants the canonical URL, it does not need
it: DocUp sends `rel="canonical"` as an HTTP `Link` header when each page is
served, for the domain the reader is actually on. That is the case Read the
Docs' build-time value gets wrong for a project served on more than one
domain.

The aliases are a compatibility shim, not a convenience. Removing one would
change what an existing build does, so it follows the same two-minor
deprecation window as DocUp's public contracts ([Upgrading](upgrading.md)):
announced in one minor release and removed no earlier than two minors later.

### Build history and analytics do not cross

By design, not omission. They are records of what happened on another
installation, and importing them would put rows in your audit trail that your
installation did not do.

### Rehearsing a large migration

Read the Docs rate-limits at 60 requests a minute with a token and 5 without
one, so a project with many versions takes a while to read. Save the responses
once and rehearse against them. The importer reads five files for each project:

```
mkdir -p /tmp/acme-capture
for part in project versions redirects subprojects translations; do
  path="$part/?limit=50"; [ "$part" = project ] && path=""
  printf 'header = "Authorization: Token %s"\n' "$DOCUP_RTD_TOKEN" |
    curl -sS --config - "https://app.readthedocs.org/api/v3/projects/acme-sdk/$path" \
    > "/tmp/acme-capture/acme-sdk.$part.json"
done
php artisan docup:import:rtd acme-sdk --capture=/tmp/acme-capture
```

Save the same five for each subproject and translation, under its own slug. A
saved file holds one page, so for a project with more than 50 versions let the
importer read Read the Docs itself.

🛑 **Without a token the redirects do not arrive.** Read the Docs shows a
project's redirects only to somebody signed in who maintains it. Everything
else about a public project can be read by anyone, so the import runs without a
token and says in its findings that the redirects are missing. If the project
has any, old links that rely on them will not work until you import with one.

Set `DOCUP_RTD_TOKEN` in your environment. It also raises the limit. There is no
`--token` flag: an argument is visible in `ps`, in your shell history and in
the logs of whatever ran the command.

### After the import

🛑 **The project arrives private, whatever it was on Read the Docs.** Who may
read it is your decision and not something an import takes from another
service, so no old URL works for a reader until you open it. Do it in this
order. The token is made as in [Your first project](first-project.md).

First, the project. Its versions are still closed, so nobody can read anything
yet:

```
DOCUP=https://docs-admin.example.com
PROJECT=$(curl -s "$DOCUP/api/v3/projects" -H "Authorization: Bearer $TOKEN" | jq -r '.data[] | select(.slug == "acme-sdk") | .id')
curl -s -X PUT "$DOCUP/api/v3/projects/$PROJECT/visibility" -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"visibility":"public"}'
```

Next, publish the pages and look at them. Pages keep the access level their
project had when they were first published, which is why the project comes
first. If you published first, see
[Pages that stay locked](access.md#pages-that-stay-locked). Last, open the versions:

```
for VERSION in $(curl -s "$DOCUP/api/v3/projects/$PROJECT/versions" -H "Authorization: Bearer $TOKEN" | jq -r '.data[].id'); do
  curl -s -X PUT "$DOCUP/api/v3/projects/$PROJECT/versions/$VERSION/visibility" -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"visibility":"public"}'
done
```

Your URLs then resolve on the project's default subdomain. The custom domain
does **not** yet: it arrives as a claim with a fresh verification token, and
serves nothing until you publish the DNS record and verify it. That is the
point — your host is still pointed at Read the Docs while you check this one,
and an installation that served a hostname on the strength of an API response
would be claiming it on somebody else's evidence.

## Moving a project between installations

```
php artisan docup:export --project=handbook --to=/srv/bundles/handbook
php artisan docup:import /srv/bundles/handbook --commit
```

The bundle holds the project's metadata, its versions and their pointers, its
redirect rules, its collection members and its domains as **unverified claims**
— plus the published files, at the paths a reader sees them. A `MANIFEST.sha256`
covers every file; `docup:import` checks it before reading a single row,
because a truncated transfer is invisible otherwise until somebody reads half a
page.

Each project gets this installation's default subdomain as it is created, as
any new project does, so it resolves at once. The bundle's domains arrive as
custom claims needing proof, whatever kind a row states. No export writes a
default subdomain or a preview host, so a row that names one was edited, and
the report says so.

`docup:import` is a dry run without `--commit`, like the Read the Docs
importer.

### Identifiers

Every row is **re-keyed** by default: it gets a fresh identifier, and the
bundle's own identifiers are used only to join rows inside the bundle. That is
what you want for the common case — a staging copy, a tenant split, a merge —
where the original still exists and keeping its identifiers is a primary-key
collision rather than provenance.

For a disaster restore onto an empty installation, `--preserve-ids` writes the
bundle's identifiers as they stand. If any one of them is already present the
whole import is **refused**, not merged: `--preserve-ids` means these
identifiers or none.

### What the bundle cannot restore

The published bytes are in the bundle and are **not** re-ingested. One
component validates and publishes documentation, and it validates a build's
archive rather than a directory of loose files. So a restored project arrives
with its metadata, its URLs and its claims, and its versions are empty until
they are built. The report says so; the bundle's `artifacts/` directory is
yours to serve or re-ingest deliberately.

## Leaving entirely

```
php artisan docup:export --static --to=/srv/exported
```

Every project, as a plain HTML tree. No server, no rewrite rules, no DocUp:
open `index.html` from a folder, or drop the tree on any static host.

The paths mirror the URLs you had — `<project>/<language>/<version>/` — so the
relative links your generator wrote still work. Version channels like `stable`
are real directories, copied rather than linked, because a symlink does not
survive an archive and a redirect would need a server.

Three things are not in the tree, and each is named in the manifest it writes:

- **Redirect rules that need a server.** The expressible ones are written to a
  `_redirects` file in the format Netlify, Cloudflare Pages and Vercel read.
  The ones DocUp computes per request against the published file set are listed
  in `redirects.json` with the reason, rather than approximated into a rule
  that behaves differently from the one it replaced.
- **Access control.** A static tree enforces none. So a version an anonymous
  reader cannot read today is **skipped**, and the manifest names it. Add
  `--include-private` if you genuinely want everything, and read the manifest:
  it will say, in those words, that private content is included and that the
  tree enforces nothing.
- **Search.** The index is server-side. The tree is browsable, not searchable.

Nothing about this export requires a licence, a support contract or a key. It
is the same Apache-2.0 product you are leaving.
