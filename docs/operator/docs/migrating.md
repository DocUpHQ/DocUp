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
  `--maintainer=rbrennan:rowan@example.com`, repeatable. Without one, the
  username is reported and nothing is sent — an invitation to a guessed address
  is an access grant sent to a stranger.
- **Custom domains.** There is no API endpoint that lists them. The importer
  finds the one in the project's documentation URL; add any others with
  `--domain=docs.example.com`, repeatable.
- **Slugs with a dot, or over 64 characters.** A DocUp project slug is a path
  segment under a stricter grammar. Rename on the way in with
  `--rename=my.project:my-project`.
- **Redirect types with no equivalent.** Read the Docs has four documented
  types and all four cross. Anything else is reported rather than guessed at.

### Build history and analytics do not cross

By design, not omission. They are records of what happened on another
installation, and importing them would put rows in your audit trail that your
installation did not do.

### Rehearsing a large migration

Read the Docs rate-limits at 60 requests a minute with a token and 5 without
one, so a project with many versions takes a while to read. Save the responses
once and rehearse against them:

```
php artisan docup:import:rtd acme-sdk --capture=/tmp/acme-capture
```

Set `DOCUP_RTD_TOKEN` in your environment for the higher limit. There is no
`--token` flag: an argument is visible in `ps`, in your shell history and in
the logs of whatever ran the command.

### After the import

Your URLs resolve on the project's default subdomain immediately. The custom
domain does **not**: it arrives as a claim with a fresh verification token, and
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
