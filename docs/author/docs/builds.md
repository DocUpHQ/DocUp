# Builds

When building is on, DocUp builds your documentation from your repository each
time you push. This page explains how a build runs, how to add your own steps,
what a build can reach, and how to produce offline formats and "Edit this
page" links.

Building is off on a new installation, and only the operator can turn it on.
If it is off, build the site in your own CI and upload it:
[What DocUp will accept](uploads.md) describes the archive.

## How a build runs

DocUp runs your build in fixed steps, in this order:

1. **Checkout**: DocUp fetches your repository, before any of your code runs.
2. **System dependencies**: in Read the Docs, this step installs the packages
   in `build.apt_packages`. DocUp's build images are fixed, so this step
   installs nothing, and the build log lists any packages it skipped.
3. **Create environment**: the virtual environment or package directory.
4. **Install**: your project's dependencies. For Sphinx and MkDocs, what you
   list under `python.install` goes into a virtual environment that already
   sees the generator DocUp ships, so list only what you add to it.
5. **Build**: your generator builds the site.

The steps use Read the Docs' names, so a `.readthedocs.yaml` file's build jobs
work unchanged.

If you push while a version is building, the new push waits. Once the running
build ends, DocUp builds the newest push. If you push several times while it
waits, only the last push is built.

A build that fails because of a fault on the DocUp side, such as the container
runtime refusing to start the checkout, is tried up to three times before it
is marked failed.

## Build again without a push

A push, a schedule, or DocUp's check for new commits starts a build. To build
a version at any other time, such as after a build that failed for a reason
outside your repository, select **Build now** in the version's row on the
project's **Versions** page. The build appears under **Builds**.

**Build now** appears only to somebody who may publish the project's versions,
and only when building is on and a component of the version has a repository. If
the version is made from several repositories, each of them is built.

From the API, with a token that may publish:

```bash
curl -s -X POST https://docs-admin.example.com/api/v3/projects/$PROJECT/versions/$VERSION/builds -H "Authorization: Bearer $DOCUP_TOKEN"
```

Replace `docs-admin.example.com` with your dashboard's hostname. DocUp answers
`202` with the build request, before the build runs. If the version is made from
several repositories, that is the request of the one at the root of the site, and
the others have requests of their own. DocUp answers `422` with
`build.disabled` when building is off, and with `build.no_source` when the
version has nothing to build from.

## Build on a schedule

To build a version again at set times, such as every night, to pick up a
theme or a dependency that changed without a push:

1. Open the project's **Versions** page.
2. Under **Scheduled builds**, choose the **Version**. **The default version**
   builds whichever version is the default when the time comes.
3. In **When (cron)**, enter five fields: minute, hour, day of the month, month
   and day of the week. `0 2 * * *` is every night at 02:00, and `30 3 * * 1`
   is every Monday at 03:30.
4. In **Time zone**, enter a name such as `Europe/London` or `UTC`.
5. Select **Add the schedule**.

The list shows each schedule's next build, in its own time zone. A build that
finds nothing new since the last one publishes nothing. To stop one, select
**Remove** beside it. Adding and removing need somebody who may change the
project's settings, and the audit log records each as `schedule.created` or
`schedule.deleted`.

🛑 **Where the clocks change, a time can happen once, twice or not at all.**
A time that does not exist on the day the clocks go forward, such as 02:30 in
`Europe/London` on the last Sunday in March, is skipped that day. A time that
happens twice on the day they go back runs once, the first time. To avoid both,
pick a time outside the hour the clocks change, or use `UTC`.

From the API, with a token that may change the project, send `cron_expression`,
`timezone` and, for one version, `version` to
`POST /api/v3/projects/{project}/schedules`. `GET` lists them, and `DELETE
/api/v3/projects/{project}/schedules/{schedule}` removes one. DocUp answers
`422` with `schedule.cron_expression_unusable` or `schedule.timezone_unknown`
when it cannot use what was sent.

## Add your own steps

Add commands to a step with the `build.jobs` key. A name that starts with
`pre_` or `post_` runs your commands before or after that step. A bare name,
such as `install`, replaces the step with your commands. Only
`create_environment`, `install` and `build` can be replaced.

```yaml
build:
  jobs:
    post_checkout:
      - python scripts/fetch-diagrams.py
    pre_build:
      - python scripts/generate-api.py
```

The names you can use are `post_checkout`, `pre_system_dependencies`,
`post_system_dependencies`, `pre_create_environment`, `create_environment`,
`post_create_environment`, `pre_install`, `install`, `post_install`,
`pre_build`, `build` and `post_build`. Each one runs in the build sandbox,
`post_checkout` included.

`build` takes one list of commands for each format, so that replacing the
HTML build leaves the PDF build alone:

```yaml
build:
  jobs:
    build:
      html:
        - mkdocs build --site-dir $DOCUP_OUTPUT/html
```

To replace every step, use `build.commands` instead. Your commands then own
the whole build, including writing the site to `$DOCUP_OUTPUT/html`. That
directory must contain an `index.html`, or DocUp refuses the build rather
than publish a site with no front page.

!!! warning "Every command runs under `set -euo pipefail`"

    A command that uses an unset variable, or a pipeline whose first command
    fails, now stops the build. Read the Docs runs commands without these
    flags, so the same configuration there publishes an empty page and reports
    success. This difference is the most likely reason a configuration copied
    from Read the Docs fails its first build.

## What a build can reach

Your build runs in a sandbox:

- **No route to DocUp's database**, to another build, or to the host.
- **Internet access through a proxy that allows only listed hosts.** Your
  package manager works, and an arbitrary host does not.
- **Fixed limits** on running time, memory, disk and log size.
- **A checkout without `.git`.** DocUp checks out your repository before any
  of your code runs, then removes the `.git` directory.

Without `.git`, any `git` command that reads history fails, and with
`set -euo pipefail` it fails the build. Remove a `git fetch --unshallow` line
from `post_checkout` when you move from Read the Docs. A theme or plugin that
reads a page's "last updated" date from `git log` gets no date.

These variables give the build what it would otherwise read from git:

| Variable | What it holds |
|---|---|
| `READTHEDOCS_GIT_COMMIT_HASH` | The commit being built. |
| `READTHEDOCS_GIT_IDENTIFIER` | The branch or tag being built. |
| `READTHEDOCS_GIT_CLONE_URL` | The repository's address. |

Each one also has a `DOCUP_` twin with the same value.

Secrets your project's administrators configure reach the build as
environment variables. DocUp removes their values from the build log,
whatever the variable is called.

A value must fit on one line: DocUp refuses one with a line break
(`variable.value_has_line_break`). To pass a key or a JSON document, encode it,
for example in base64, and decode it in the build.

When a variable's value changes, public or secret, the next **Build now**
builds again, even at the same commit, so the site picks up the new value.

## Produce PDF, EPUB and HTMLZip

List the offline formats to build alongside the HTML site:

```yaml
formats: [pdf, epub, htmlzip]
```

`formats: all` builds all three. Readers download them from
`/_/downloads/<language>/<version>/<format>`, under a file name made from the
project and version.

In a project built from several repositories, only the primary repository's
build produces offline formats. The project is still one manual, so it has
one PDF.

## Build part of a monorepo

To check out only the directories your documentation needs, list them under
`sparse`:

```yaml
sparse:
  - docs
  - shared/snippets
```

DocUp narrows the checkout with git's sparse checkout. If that fails, the
build fails, rather than quietly fetching the whole repository.

`sparse` decides what a build checks out, not which pushes start one. A push
that changes only code outside those paths still starts a build. To skip those
pushes, ask a project administrator to set path filters on the repository's
source in the project (`path_filters` in the API). A filter is a pattern
like `.gitignore`'s: `docs/**` matches everything under `docs/`, and
`**/*.md` matches every Markdown file, `README.md` at the root included.
A force push from GitHub
always starts a build, because it can remove pages that are already published.
GitLab, Gitea, Forgejo and Bitbucket Data Center do not say when a push was
forced, so after a force push there that removes pages, select **Build now** on
the **Versions** page.

## Add "Edit this page" links

DocUp tells each build where its pages came from: the repository, the branch
or tag being built, and the directory that holds your generator's
configuration. So a site kept in `docs-site/` links each page to
`docs-site/…` on the branch that was built, rather than to a fixed `main`.

For most generators, DocUp sets the link itself and does not change your
files:

| Generator | What DocUp sets |
|---|---|
| Sphinx | `html_context`, through `sphinx-build -A`: `display_github` (or `gitlab` or `bitbucket`), the host, owner, repository, branch and `conf_py_path` |
| MkDocs | `repo_url` and `edit_uri_template`, in a configuration that inherits yours |
| mdBook | `output.html.git-repository-url` and `edit-url-template`, through mdBook's environment overrides |
| Antora | Each page's edit address, through an Antora extension |
| Docusaurus | `editUrl` for the docs and the blog, in a configuration that loads yours |

These values win over the same keys in your own configuration, because they
describe the source this build came from. Your theme decides whether to show
the link. Sphinx's Read the Docs theme and MkDocs' default theme always do.
Material for MkDocs does once you turn on its `content.action.edit` feature.

For Docusaurus, DocUp sets `editUrl` on the classic preset's docs and blog,
and on any docs or blog plugin you list. If that fails, the build goes on
without the links, and the build log says why.

Starlight and VitePress keep their configuration in code, and DocUp does not
change your code. Read these variables in your configuration instead:

| Variable | Example |
|---|---|
| `DOCUP_VCS_URL` | `https://github.com/acme/handbook` |
| `DOCUP_EDIT_URL_TEMPLATE` | `https://github.com/acme/handbook/edit/v2/{path}`, with `{path}` from the repository's root |
| `DOCUP_CONF_EDIT_URL_TEMPLATE` | `https://github.com/acme/handbook/edit/v2/docs-site/{path}`, with `{path}` from your configuration's directory |
| `DOCUP_CONF_PATH` | `/docs-site/` |

Each variable is empty when the repository's address does not name an owner
and a repository, or when the repository is on a generic git server whose page
addresses DocUp cannot know, so add a link only when the variable is set. Fill in
`{path}` in a template rather than adding a path to `DOCUP_VCS_URL`: the
template has each forge's own form. Gitea and Forgejo edit at `/_edit/`,
GitLab at `/-/edit/`, and Bitbucket's templates continue after `{path}`, with
`?mode=edit` or `?at=` and the branch.

## Read the build log

A request can be refused before a build begins, for example when its branch
has been deleted or the repository needs a credential DocUp does not have.
There is then no build and no log. The project's **Builds** page lists such
requests from the last 30 days under **Requests that built nothing**, each
with what to do about it.

The build log appears line by line while the build runs. A very long log
keeps its first and last lines, so you still see how a build with a million
lines of output started and ended. Cancelling a build takes effect within
seconds, not at the end of the current step.

Only people who may see the project's builds can read its logs. To let
anybody read them, without signing in, open the project's **Overview** page,
select **Let anybody read this project's build logs** under **Build logs for
everyone**, then select **Save**. It is off by default, and it applies only
while the project is public: a log shows file paths, the versions of what the
build installed, and sometimes parts of your pages. Through the API, send
`anonymous_build_logs` to `PATCH /api/v3/projects/{project}`. You need to be
able to change the project's settings, and the audit log records each change
as `project.updated`, with the value it was turned to.

## Next steps

- [Navigation](navigation.md): how your site's menu fits into a project made
  from several repositories.
- [What DocUp will accept](uploads.md): the limits every build and upload
  must meet.
