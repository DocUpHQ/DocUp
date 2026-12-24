# Migrate to and from DocUp

Bring a project over from Read the Docs, move a project between DocUp
installations, or take everything with you when you leave. A documentation
portal you cannot leave is one you should not move to, so the export is built
and tested alongside the import.

## Import a project from Read the Docs

The importer reads a project from Read the Docs' API and creates the same
project in DocUp, with its versions, redirects, subprojects and translations,
so that its addresses keep working.

### Before you begin

- **An organisation** to import into. [Publish your first
  project](first-project.md#step-1-create-an-organisation) shows how to create
  one.
- **A Read the Docs API token**, if the project has redirects. Read the Docs
  shows a project's redirects only to a signed-in maintainer. Export it as
  `DOCUP_RTD_TOKEN` in your shell; the commands below pass it into the
  container with `-e DOCUP_RTD_TOKEN`, because `docker compose exec` does not
  forward your shell's variables. There is no `--token` option, because an
  option's value is visible in `ps`, in your shell history and in the logs of
  whatever ran the command.

Without a token, the import still works for a public project. It reads at 5
requests a minute instead of 60, and reports that the redirects are missing.

A large project can take several minutes to read. DocUp reads everything
first, and writes only when it has all of it, so the rest of the installation
carries on as normal while the import reads.

### Run the import

Run the importer without `--commit` first. That is a dry run: it reads
everything, reports what it would do and what it cannot do, and changes
nothing.

```bash
docker compose exec -e DOCUP_RTD_TOKEN app php artisan docup:import:rtd acme-sdk --organisation=acme
```

When the report reads as you expect, run it again with `--commit`:

```bash
docker compose exec -e DOCUP_RTD_TOKEN app php artisan docup:import:rtd acme-sdk --organisation=acme --commit
```

### What the import brings across

| Read the Docs | DocUp |
|---|---|
| Project | A project, with the same slug |
| Versioning scheme | The same scheme, so addresses keep their shape |
| A branch version | A `channel` version |
| A tag version | A `release` version |
| `default_version` | The project's default version |
| `hidden: true` | A version hidden from lists, still served at its own address |
| *Page* redirect | A `version_agnostic` rule, with `:splat` when it had a wildcard |
| *Exact* redirect | An `exact` rule, plus a second one for the address with a slash |
| *HTML to clean URL* | A `clean_url` rule |
| *Clean URL to HTML* | An `html_extension` rule |
| Subproject | A collection member at `/projects/<alias>/`, with the same alias |
| Translation | A **version** of the same project, in that language |
| Custom domain | An unverified domain, which you verify before it serves anything |
| Maintainer | An invitation, if you give an email address for them |

### What the import cannot bring across

Four things cannot cross, because of what Read the Docs' API publishes. The
import report names each one it meets.

- **Maintainers' email addresses.** Read the Docs' API has a username and no
  email address for anybody. To invite a maintainer, give their address with
  `--maintainer=rbrennan:rowan@example.com`, once per maintainer, and name the
  administrator the invitations come from with `--invited-by=you@example.com`.
  Without an address, DocUp reports the username and invites nobody, because an
  invitation to a guessed address would give access to a stranger.
  DocUp does not send the invitations. The committed run prints each
  maintainer's acceptance link **once**, and `--json` carries it under
  `invitations`, because DocUp keeps only a hash of the code. Send each link
  yourself. A dry run names who it would invite and prints no links.
- **Custom domains.** Read the Docs' API has no endpoint that lists them. The
  importer finds the one in the project's documentation address. Add others
  with `--domain=docs.example.com`, once per domain.
- **Slugs with a dot, or over 64 characters.** Rename them on the way in, with
  `--rename=my.project:my-project`.
- **Redirect types DocUp has no match for.** All four of Read the Docs'
  documented types cross. The import reports anything else, rather than
  guessing.

Build history and analytics also stay behind, by design. They record what
happened on another service, and importing them would put entries in your
audit log for things your installation did not do.

### Rehearse a large migration

Read the Docs allows 60 requests a minute with a token and 5 without, so a
project with many versions takes a while to read. To rehearse, save the five
responses the importer reads, on the host:

```bash
mkdir -p /tmp/acme-capture
for part in project versions redirects subprojects translations; do
  path="$part/?limit=50"; [ "$part" = project ] && path=""
  printf 'header = "Authorization: Token %s"\n' "$DOCUP_RTD_TOKEN" |
    curl -sS --config - "https://app.readthedocs.org/api/v3/projects/acme-sdk/$path" \
    > "/tmp/acme-capture/acme-sdk.$part.json"
done
```

Then copy them into the application container, and import from them as often
as you like:

```bash
docker compose cp /tmp/acme-capture app:/tmp/acme-capture
docker compose exec app php artisan docup:import:rtd acme-sdk --organisation=acme --capture=/tmp/acme-capture
```

Save the same five files for each subproject and translation, under its own
slug. A saved file holds one page of results, so for a project with more than
50 versions, let the importer fetch them from Read the Docs itself.

### Open the project to readers

🛑 **The project arrives private, whatever it was on Read the Docs.** Who can
read it is your decision, not something an import copies from another
service, so no old address works for readers until you open it.

Open it in this order, with a token made as in [Publish your first
project](first-project.md#publish-from-a-script). First, open the project.
Its versions are still closed, so nobody can read anything yet:

```bash
DOCUP=https://docs-admin.example.com
PROJECT=$(curl -s "$DOCUP/api/v3/projects" -H "Authorization: Bearer $TOKEN" | jq -r '.data[] | select(.slug == "acme-sdk") | .id')
curl -s -X PUT "$DOCUP/api/v3/projects/$PROJECT/visibility" -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"visibility":"public"}'
```

Next, publish the pages and check them. A page keeps the access level its
project had when the page was first published, which is why the project comes
first. If you published first, see [Pages that stay
locked](access.md#pages-that-stay-locked).

Last, open the versions. The project's **Versions** page in the dashboard can
do this one version at a time, or this script does them all:

```bash
for VERSION in $(curl -s "$DOCUP/api/v3/projects/$PROJECT/versions" -H "Authorization: Bearer $TOKEN" | jq -r '.data[].id'); do
  curl -s -X PUT "$DOCUP/api/v3/projects/$PROJECT/versions/$VERSION/visibility" -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -d '{"visibility":"public"}'
done
```

The project's addresses then work on the address DocUp gives it. The custom
domain does **not** work yet: it arrives unverified, with a new verification
record, and serves nothing until you publish that record and verify it, as
[Domains and certificates](tls.md#add-a-custom-domain-to-a-project) describes.
Your domain can therefore keep pointing at Read the Docs while you check the
copy in DocUp.

## Read the Docs build variables

Many Sphinx `conf.py` files check `READTHEDOCS` and read the variables beside
it, and the Read the Docs Sphinx theme reads several. DocUp sets the same 14
names, so those files keep working, with one difference: **four of them are
never set.**

A DocUp build belongs to a component, not to a project, and every project
that mounts the component reuses the same build. A value that differs between
those projects, such as the project's name, its version, its language or its
canonical address, cannot be built in. So DocUp leaves those four variables out
altogether, rather than setting them to an empty string. A `conf.py` that tests
`"READTHEDOCS_CANONICAL_URL" in os.environ` takes its "not on Read the Docs"
branch.

<!-- BEGIN GENERATED: readthedocs-variables -->

| Variable | Scope | DocUp name | Value |
|---|---|---|---|
| `READTHEDOCS` | installation | `DOCUP` | always the literal `True`, the exact string `conf.py` files compare against |
| `READTHEDOCS_CANONICAL_URL` | project | — | **never set**: the canonical URL is emitted when the page is served, because it changes per domain |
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

Every `READTHEDOCS_` variable that DocUp sets has a `DOCUP_` twin with the same
value. New configuration should read the twin.

🛑 **`build_context_mode: project_bound` is not available.** It would set the
four project variables, at the cost of a build no longer being shared between
projects, and it is not built. Neither the API nor the dashboard offers it, and
DocUp refuses a component set to it, with `config.project_bound_unavailable`,
rather than build it without the variables it asked for.

If your theme wants the canonical address, it does not need the variable.
DocUp sends `rel="canonical"` as an HTTP `Link` header with each page, for the
domain the reader is actually on. Read the Docs' build-time value is wrong for
a project served on more than one domain.

The `READTHEDOCS_` names are kept for compatibility. Removing one would change
what an existing build does, so DocUp would announce it in one minor release
and remove it no earlier than two minor releases later, as for its other public
interfaces. [Upgrade DocUp](upgrading.md) describes that policy.

## Move a project to another DocUp installation

Export the project as a bundle into the `backups` volume, then copy the
bundle out of the container. `--to` must name a directory that exists and is
empty:

Name the project as `<organisation>/<project>`. A bare project name works only
while one organisation uses it; if two do, the command refuses rather than
choosing one:

```bash
docker compose exec app mkdir -p /var/lib/docup/backups/handbook
docker compose exec app php artisan docup:export --project=acme/handbook --to=/var/lib/docup/backups/handbook
docker compose cp app:/var/lib/docup/backups/handbook ./handbook
```

On the other installation, copy the bundle in and import it:

```bash
docker compose cp ./handbook app:/var/lib/docup/backups/handbook
docker compose exec app php artisan docup:import /var/lib/docup/backups/handbook --commit
```

Like the Read the Docs importer, `docup:import` is a dry run without
`--commit`.

The bundle holds the project's settings, its versions, its redirect rules, its
collection members and its domains, as unverified claims. It also holds the
published files, at the paths readers see. A `MANIFEST.sha256` file covers every
file in the bundle, and `docup:import` checks it before it reads anything,
because otherwise a transfer that stopped part-way would show only when someone
read half a page.

The imported project gets this installation's own address, as any new project
does, so it works at once. Its URL prefix, its versions' publishing mode and
the collections it parents arrive as they were. Its domains arrive as custom
domains that need verifying again; the report says where to mount the project
on each once it is verified.

🛑 **The project and its versions arrive private.** Making them readable by
more people is a decision DocUp leaves to you. The report names each one that
was more open in the bundle, and `docup:import` exits with status 1 while the
report names anything you need to act on. Change each level in the order
[Open the project to readers](#open-the-project-to-readers) gives.

### Identifiers

By default, DocUp gives every imported row a new identifier. That suits the
usual cases, a staging copy, a split or a merge, where the original still
exists and its identifiers would collide.

To restore onto an empty installation after a disaster, add `--preserve-ids`
to keep the bundle's identifiers. If any of them is already taken, DocUp
refuses the whole import rather than merging.

### What the bundle cannot restore

DocUp does not publish the bundle's files again: it publishes a build's
archive, not a folder of loose files. So the imported project arrives with
its settings, its addresses and its domains, and its versions are empty until
they are built or uploaded again. The report says so. The bundle's `artifacts/`
directory is yours to serve or upload again.

## Leave DocUp

Export every project as a plain HTML site that needs no server and no DocUp,
then copy it out of the container:

```bash
docker compose exec app mkdir -p /var/lib/docup/backups/exported
docker compose exec app php artisan docup:export --static --to=/var/lib/docup/backups/exported
docker compose cp app:/var/lib/docup/backups/exported ./exported
```

Open `index.html` from the folder, or copy the folder to any static host. The
paths match the addresses you had, `<project>/<language>/<version>/`, so the
links your generator wrote still work. Version channels, such as `stable`, are
real folders with copied files, because a link inside an archive does not
survive and a redirect would need a server.

Every component of a project built from several repositories is exported, at
the address it is served from.

To refresh a mirror, export into the same folder again. The export first
removes every file the previous one listed in `MANIFEST.sha256`, so a version
made private or a project deleted since is gone from the folder too. Files
the previous export did not write are left alone.

Four things are not in the export:

- **Redirect rules that need a server.** The rules that a static host can
  follow are written to one `_redirects` file at the root of the export, in
  the format Netlify and Cloudflare Pages read. Publish the export folder
  itself, so that the file stays at the root. Each rule names paths in the
  export, such as `/handbook/en/latest/guides/*`, and a rule that applies in
  every version is written once for each version exported. Vercel does not
  read `_redirects`, so there you must write the rules again in `vercel.json`.
  Each project's `redirects.json` lists its rules, and those that need a
  server, with the reason, rather than approximated by a rule that behaves
  differently.
- **Access control.** A static site enforces none, so the export leaves out
  every page that an anonymous reader cannot read today. The manifest names
  each version left out, under `skipped_non_public`, and each single file that
  a path rule or a component's level protects, under
  `skipped_protected_paths`. Add `--include-private` to include everything, and
  read the manifest: it says, in those words, that private content is included
  and that the export enforces nothing.
- **Search.** The search index lives on the server. The export can be browsed
  but not searched.
- **Pull-request previews.** A preview is a contributor's build, not the
  project's documentation, so neither a static export nor a bundle holds one.

🛑 DocUp leaves files out, and never changes one. A public page that links to a
protected page, or a search index your generator built, still names it. Read
[what a path rule hides](access.md#what-a-path-rule-hides-and-what-it-cannot)
before you publish the folder.

The export needs no licence, support contract or key. It is the same Apache-2.0
product you are leaving.

## Next steps

- [Composition modes](composition.md): combine several repositories into one
  project after the import.
- [Back up and restore](backup.md): a full backup, rather than one project.
- [Domains and certificates](tls.md#add-a-custom-domain-to-a-project): verify
  the custom domain the import brought across.
