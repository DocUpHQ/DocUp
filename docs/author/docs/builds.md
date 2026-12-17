# Builds

DocUp builds from your repository only where whoever runs it has turned
building on. Where they have not, build in your own CI and
[upload the result](uploads.md).

## The pipeline, and where you can get in

DocUp runs a predefined pipeline and gives you the Read the Docs hook names to
extend it. `pre_` and `post_` **append** to a step; the bare name **replaces**
it.

```yaml
build:
  jobs:
    post_checkout:
      - python scripts/fetch-diagrams.py
    pre_build:
      - python scripts/generate-api.py
```

`build.commands` discards the predefined pipeline entirely. You then own every
step, including writing `$DOCUP_OUTPUT/html` — and `html/index.html` is
mandatory, so a build that produces no front page fails ingest rather than
publishing a site with a hole in it.

!!! warning "`set -euo pipefail`"

    Every command runs under it. This is a deliberate incompatibility with
    Read the Docs' unflagged `/bin/sh -c`, and it is the one most likely to
    surface on a first build: a command that referenced an unset variable, or
    whose first pipe stage failed, used to produce an empty page and a green
    build.

## What your build can and cannot reach

Your build runs in a sandbox with:

- **no route to the database**, no route to another build, no route to the
  host;
- **egress through an allowlisting proxy** — your package manager works, and
  an arbitrary host does not;
- hard caps on wall time, memory, disk and log output;
- a checkout DocUp performed before any of your code ran, with `.git`
  removed.

Without `.git`, any `git` command that reads history fails, and under
`set -euo pipefail` it fails the build. A Read the Docs configuration that
runs `git fetch --unshallow` in `post_checkout` has to drop that line. The
commit, the ref and the repository URL are in `READTHEDOCS_GIT_COMMIT_HASH`,
`READTHEDOCS_GIT_IDENTIFIER` and `READTHEDOCS_GIT_CLONE_URL` (and their
`DOCUP_` twins). A theme or plugin that reads a "last updated" date from
`git log` gets no date.

Secrets you configure are available as environment variables and are redacted
from the log by value, not by name.

## Offline formats

```yaml
formats: [pdf, epub, htmlzip]
```

or the literal `all`. They are produced by the same build and downloaded from
`/_/downloads/<language>/<version>/<format>`, named after the project and
version rather than after the file in the store.

In a composed project only the **primary** component emits them. Per-mount
downloads would need a URL contract of their own, and one manual that is
several repositories is still one manual.

## Monorepos

```yaml
sparse:
  - docs
  - shared/snippets
```

narrows the checkout with git's sparse-checkout in cone mode, and **fails
loudly** rather than falling back to a full clone — a silent fallback would
turn a deliberate narrowing into an accidental ten-minute fetch nobody
notices.

A push that touches nothing under those paths does not trigger a build.

## Edit this page

Every build is told where its pages came from: the repository, the ref being
built, and the directory of your generator's configuration, counted from the
repository's root. So a component kept in `docs-site/` links each page to
`docs-site/…` on the branch that was built, not to a hard-coded `main`.

| Generator | What DocUp sets | Your file |
|---|---|---|
| Sphinx | `html_context` through `sphinx-build -A`: `display_github` (or `gitlab`, `bitbucket`), the host, owner, repository, ref and `conf_py_path` | untouched |
| MkDocs | `repo_url` and `edit_uri_template`, in a configuration that inherits yours | untouched |
| mdBook | `output.html.git-repository-url` and `edit-url-template`, through mdBook's environment overrides | untouched |
| Antora | each page's edit URL, through an Antora extension | untouched |
| Docusaurus | `editUrl` on the docs and blog, in a configuration that loads yours | untouched |
| Starlight, VitePress | the variables below, for your configuration to read | yours |

These values win over the same keys in your own configuration, because they
describe the source this build was made from. Themes decide whether to show
the link: sphinx-rtd-theme and MkDocs' default theme always do, and Material
for MkDocs does once you enable its `content.action.edit` feature.

For Docusaurus, DocUp builds with a configuration that loads yours, as
Docusaurus would, and sets `editUrl` on the classic preset's docs and blog
and on any docs or blog plugin you list. If that fails, the build goes on
without the links, and its log says why.

Starlight and VitePress keep their configuration in code, and DocUp does not
rewrite your code before running it. Read the variables instead:

| Variable | Example |
|---|---|
| `DOCUP_VCS_URL` | `https://github.com/acme/handbook` |
| `DOCUP_EDIT_URL_TEMPLATE` | `https://github.com/acme/handbook/edit/v2/{path}`, with `{path}` from the repository's root |
| `DOCUP_CONF_EDIT_URL_TEMPLATE` | `https://github.com/acme/handbook/edit/v2/docs-site/{path}`, with `{path}` from your configuration's directory |
| `DOCUP_CONF_PATH` | `/docs-site/` |

Each is empty when the clone URL does not name an owner and a repository, so
set a link only when the variable is set. Fill `{path}` in a template rather
than appending a path to `DOCUP_VCS_URL`: Bitbucket's template continues
after `{path}` with `?mode=edit`.

## Reading the log

Build logs stream line by line while the build runs and are capped at the head
and the tail, so a build that produces a million lines of npm output still
shows you its first and last moments. Cancellation takes effect in seconds,
not at the next step boundary.
