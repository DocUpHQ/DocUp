# The `.docup.yaml` reference

`.docup.yaml` tells DocUp how to build your documentation. It lives at the
root of your repository, and DocUp reads it at the start of every build. This
page describes every key the file accepts.

This is a complete file for a Sphinx site with offline formats:

```yaml
version: 2
toolchain: sphinx
python:
  install:
    - requirements: docs/requirements.txt
sphinx:
  configuration: docs/conf.py
formats: [pdf, epub]
```

## Rules for every key

- **Read the Docs files are read unchanged.** DocUp accepts every key and value
  of Read the Docs' version 2 configuration file. Two keys are read and not
  acted on: a file with [`conda`](#conda) fails, because DocUp cannot run conda
  environments, and the packages under
  [`build.apt_packages`](#buildapt_packages) are not installed.
- **An unknown key fails the build.** The error names the key, so a typing
  mistake is found before it changes anything.
- **Paths start at the repository's root.** A path cannot start with `/`,
  contain `..`, or contain a control character.
- **Commands run under `set -euo pipefail`.** A command that fails stops the
  build.
- **No key decides where the documentation is served or who can read it.**
  The project's administrators decide those, in DocUp.

The entries follow the order of the file. They are generated from the
schema DocUp checks each file against, so this page lists every key the
schema accepts, and no other.

<!-- BEGIN GENERATED: docup-yaml -->

## `version`

The version of the configuration file's format.

| Accepts | Default | Required |
|---|---|---|
| `2` | None | Yes |

## `toolchain`

The generator that builds your site. If you leave it out, DocUp works it out the way Read the Docs does: from a `sphinx` key, then a `mkdocs` key, then `build.commands`. That works for Sphinx and MkDocs only, so name any other generator here.

| Accepts | Default | Required |
|---|---|---|
| One of `sphinx`, `mkdocs`, `docusaurus`, `antora`, `mdbook`, `vitepress`, `starlight` | None | No |

## `formats`

The offline formats to build alongside the HTML site: a list of any of `pdf`, `epub` and `htmlzip`, or `all` for all three. Readers download them from `/_/downloads/<language>/<version>/<format>`.

| Accepts | Default | Required |
|---|---|---|
| `all`, or a list of `pdf`, `epub`, `htmlzip` | None | No |

## `build`

How DocUp builds your site: the operating system image, the language runtimes, the system packages and the build steps.

### `build.os`

Read, then ignored. Each toolchain builds in its own fixed image, so this key changes nothing. DocUp accepts it so that a Read the Docs file works unchanged, and the build log says it was ignored.

| Accepts | Default | Required |
|---|---|---|
| One of `ubuntu-20.04`, `ubuntu-22.04`, `ubuntu-24.04`, `ubuntu-26.04`, `ubuntu-lts-latest` | None | No |

### `build.tools`

Read, then ignored. Each toolchain's image decides the versions of its language runtimes, so this key changes nothing. DocUp accepts it so that a Read the Docs file works unchanged, and the build log lists the versions it ignored.

### `build.tools.python`

A Python version. Read, then ignored, like the rest of `build.tools`.

| Accepts | Default | Required |
|---|---|---|
| A string | None | No |

Limits: at most 64 characters.

### `build.tools.nodejs`

A Node.js version. Read, then ignored, like the rest of `build.tools`.

| Accepts | Default | Required |
|---|---|---|
| A string | None | No |

Limits: at most 64 characters.

### `build.tools.ruby`

A Ruby version. Read, then ignored, like the rest of `build.tools`.

| Accepts | Default | Required |
|---|---|---|
| A string | None | No |

Limits: at most 64 characters.

### `build.tools.rust`

A Rust version. Read, then ignored, like the rest of `build.tools`.

| Accepts | Default | Required |
|---|---|---|
| A string | None | No |

Limits: at most 64 characters.

### `build.tools.golang`

A Go version. Read, then ignored, like the rest of `build.tools`.

| Accepts | Default | Required |
|---|---|---|
| A string | None | No |

Limits: at most 64 characters.

### `build.apt_packages`

System packages, by name. DocUp reads this key and does not install the packages: build images are fixed, and a build cannot run a package manager. The build log lists the packages it skipped, and names them again if the build fails. You cannot combine this key with `build.commands`.

| Accepts | Default | Required |
|---|---|---|
| A list of strings | None | No |

Limits: at most 64 entries, each entry at most 128 characters.

### `build.jobs`

Commands to add to the build's steps, or to put in place of a step. A name that starts with `pre_` or `post_` runs its commands before or after that step, and a bare name replaces the step. The steps run in this order: checkout, system dependencies, create environment, install and build.

### `build.jobs.post_checkout`

Commands to run after DocUp checks out your repository. They run in the build sandbox, like every other step.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.pre_system_dependencies`

Commands to run before the system dependencies step.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.post_system_dependencies`

Commands to run after the system dependencies step.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.pre_create_environment`

Commands to run before DocUp creates the build's environment.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.create_environment`

Commands that replace the step that creates the build's environment.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.post_create_environment`

Commands to run after DocUp creates the build's environment.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.pre_install`

Commands to run before DocUp installs your dependencies.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.install`

Commands that replace the step that installs your dependencies.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.post_install`

Commands to run after DocUp installs your dependencies.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.pre_build`

Commands to run before the build step.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.build`

Commands that replace the build step, with one list for each format. A format you leave out keeps DocUp's own build.

### `build.jobs.build.html`

Commands that build the HTML site into `$DOCUP_OUTPUT/html`.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.build.pdf`

Commands that build the PDF into `$DOCUP_OUTPUT/pdf`.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.build.epub`

Commands that build the EPUB into `$DOCUP_OUTPUT/epub`.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.build.htmlzip`

Commands that build the offline HTML zip into `$DOCUP_OUTPUT/htmlzip`.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.jobs.post_build`

Commands to run after the build step.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

### `build.commands`

Commands that replace every step of the build. They must write the site to `$DOCUP_OUTPUT/html`, with an `index.html` at its top. You cannot combine this key with `build.apt_packages`.

| Accepts | Default | Required |
|---|---|---|
| A list of shell commands | None | No |

Limits: at most 64 entries, each entry at most 4096 characters.

## `python`

How DocUp installs your Python dependencies.

### `python.install`

The Python requirements to install, in order. Each entry is either a requirements file, such as `requirements: docs/requirements.txt`, or a package in a directory, such as `path: .`.

Limits: at most 32 entries.

### `python.install[].requirements`

A requirements file to install with pip, as a path from the repository's root.

| Accepts | Default | Required |
|---|---|---|
| A path from the repository's root | None | Yes |

Limits: at most 1024 characters.

### `python.install[].path`

A directory that holds a Python package to install, as a path from the repository's root.

| Accepts | Default | Required |
|---|---|---|
| A path from the repository's root | None | Yes |

Limits: at most 1024 characters.

### `python.install[].method`

How to install the package. DocUp installs it with pip whichever is named: pip builds a setup.py project itself, and the build images do not carry uv.

| Accepts | Default | Required |
|---|---|---|
| One of `pip`, `setuptools`, `uv` | None | No |

### `python.install[].extra_requirements`

The package's optional extras to install with it, such as `docs`.

| Accepts | Default | Required |
|---|---|---|
| A list of strings | None | No |

Limits: at most 32 entries, each entry at most 128 characters.

## `conda`

Read, then refused: DocUp cannot run conda environments. A file with this key fails with an error that says so and names the alternatives.

### `conda.environment`

The conda environment file, as a path from the repository's root.

| Accepts | Default | Required |
|---|---|---|
| A path from the repository's root | None | Yes |

Limits: at most 1024 characters.

## `sphinx`

Settings for a Sphinx build.

### `sphinx.builder`

The Sphinx builder to use. `htmldir` is an older name for `dirhtml`.

| Accepts | Default | Required |
|---|---|---|
| One of `html`, `dirhtml`, `singlehtml`, `htmldir` | `html` | No |

### `sphinx.configuration`

Your Sphinx `conf.py` file, as a path from the repository's root.

| Accepts | Default | Required |
|---|---|---|
| A path from the repository's root | None | No |

Limits: at most 1024 characters.

### `sphinx.fail_on_warning`

Set to `true` to fail the build when Sphinx reports a warning.

| Accepts | Default | Required |
|---|---|---|
| A boolean | `false` | No |

## `mkdocs`

Settings for an MkDocs build.

### `mkdocs.configuration`

Your `mkdocs.yml` file, as a path from the repository's root.

| Accepts | Default | Required |
|---|---|---|
| A path from the repository's root | None | No |

Limits: at most 1024 characters.

### `mkdocs.fail_on_warning`

Set to `true` to fail the build when MkDocs reports a warning.

| Accepts | Default | Required |
|---|---|---|
| A boolean | `false` | No |

## `antora`

Settings for an Antora build.

### `antora.configuration`

Your Antora playbook, as a path from the repository's root.

| Accepts | Default | Required |
|---|---|---|
| A path from the repository's root | None | No |

Limits: at most 1024 characters.

### `antora.start_page`

The page Antora writes at the site's root, as `<component>::<page>`. A project that builds every repository together, in `single_pass` mode, needs it, and reads it from the primary repository only. A project in `mount` mode ignores it.

| Accepts | Default | Required |
|---|---|---|
| A string | None | No |

Limits: at most 255 characters.

## `submodules`

Which git submodules DocUp checks out with your repository. DocUp checks out submodules only for a repository connected with submodules turned on (`submodules_enabled`), and only one level deep. The repository's credential is sent only to its own host, so a private submodule elsewhere cannot be fetched. Asking for submodules when they are not turned on stops the build with `config.submodules_not_enabled`.

### `submodules.include`

The submodules to check out, as paths from the repository's root, or `all`. Leave it out to check out every submodule.

| Accepts | Default | Required |
|---|---|---|
| `all`, or a list of paths from the repository's root | None | No |

### `submodules.exclude`

The submodules to leave out, as paths from the repository's root, or `all`.

| Accepts | Default | Required |
|---|---|---|
| `all`, or a list of paths from the repository's root | None | No |

### `submodules.recursive`

DocUp does not check out the submodules of submodules. `true` stops the build with `config.submodules_recursive`, so that a site is never built without them unnoticed.

| Accepts | Default | Required |
|---|---|---|
| A boolean | `false` | No |

## `search`

How DocUp indexes your pages for search. DocUp's search indexer reads these settings, not the build.

### `search.ranking`

Raises or lowers pages in search results. Each key is a path pattern, and each value is a rank from -10 to 10.

| Accepts | Default | Required |
|---|---|---|
| A map of keys to integers | None | No |

Limits: at most 128 keys, each value from -10 to 10.

### `search.ignore`

Pages to leave out of the search index, as path patterns.

| Accepts | Default | Required |
|---|---|---|
| A list of strings | None | No |

Limits: at most 128 entries, each entry at most 512 characters.

## `sparse`

The directories to check out, for a repository that holds more than your documentation. DocUp uses git's sparse checkout, and fails the build if it cannot, rather than checking out the whole repository. It decides what a build checks out, not which pushes start one: to skip a push that changes nothing under your documentation, a project administrator sets the source's path filters.

| Accepts | Default | Required |
|---|---|---|
| A list of paths from the repository's root | None | No |

Limits: at least 1 entry, at most 64 entries.

## `suggested_mount_path`

Where you suggest a project places this repository, such as `reference`. DocUp records it from your latest build and shows it to each project's administrators beside the repository's place in their project. It never moves the repository: they choose where it goes.

| Accepts | Default | Required |
|---|---|---|
| A string | None | No |

Limits: at most 255 characters.

## `nav`

Your site's navigation, which takes the place of the menu your generator makes. Write each link relative to your repository's root: DocUp drops a link that starts with `/` or a scheme.

Each entry is one menu entry: a single `label: page.html` pair, an object with `label`, `href` and `children`, or a bare path, which is also its label.

| Accepts | Default | Required |
|---|---|---|
| A list of objects or strings | None | No |

Limits: at most 500 entries, each entry at most 512 characters.

<!-- END GENERATED: docup-yaml -->
