# Writing for DocUp

This guide is for the person who writes documentation in a repository and
publishes it with DocUp. It covers the one file your repository needs,
`.docup.yaml`, and how DocUp builds and serves what you write.

If you run a DocUp installation, see *Operating DocUp* in the navigation.
Every key of `.docup.yaml` is described in the *`.docup.yaml` reference*,
also in the navigation.

## Two ways to publish

How you publish depends on whether your installation builds documentation:

- **DocUp builds it.** Your repository holds a `.docup.yaml` file, and each
  push to the repository starts a build. Building is off on a new
  installation, so ask your operator whether it is on.
- **Your CI builds it, and uploads the result.** DocUp serves the site your
  own pipeline made. This works on every installation.
  [What DocUp will accept](uploads.md) describes the archive to upload.

## Add `.docup.yaml` to your repository

Put a file called `.docup.yaml` in your documentation's folder: the root of
your repository, unless your operator pointed DocUp at a folder inside it (see
[Several documentation folders in one repository](#several-documentation-folders-in-one-repository)).
This is a complete one, for a site built with MkDocs:

```yaml
version: 2
toolchain: mkdocs
mkdocs:
  configuration: mkdocs.yml
```

- **`version: 2`** names the version of the file format. It is required.
- **`toolchain`** names the generator that builds your site.
- **`mkdocs.configuration`** is the path to your MkDocs configuration, from
  the folder `.docup.yaml` is in. Every path in the file is read from there.

### Several documentation folders in one repository

One repository can hold several documentation sites, such as one per package
in a monorepo. Give each its own folder and its own `.docup.yaml`:

```text
docs/guide/.docup.yaml
docs/api/.docup.yaml
```

Your operator points each DocUp component at one folder. DocUp reads that
folder's `.docup.yaml`, builds from there, and reads every path in the file from
there too, so `mkdocs.configuration: mkdocs.yml` means `docs/guide/mkdocs.yml`
for the first one.

## Choose a toolchain

DocUp has seven toolchains: `sphinx`, `mkdocs`, `docusaurus`, `antora`,
`mdbook`, `vitepress` and `starlight`. Name one with `toolchain:`.

If you leave `toolchain:` out, DocUp works it out the way Read the Docs does:
from a `sphinx` key, then a `mkdocs` key, then `build.commands`. That works
for Sphinx and MkDocs only, so name the toolchain for any other generator.

A test checks that each toolchain builds a real site from 12 lines of
configuration or fewer.

### Docusaurus, VitePress and Starlight are given the site's address

These three write the address they are served from into every link and style
sheet, and a site built for another address appears with no styles. When DocUp
builds the site, DocUp sets the address. It takes the place of `baseUrl` or
`base` in your configuration, so you have nothing to add.

You set it yourself in two cases:

- **Your own CI builds the site.** Use the address of the version you upload it
  to, such as `/en/latest/`.
- **`.docup.yaml` replaces the build command.** Pass on `$DOCUP_BASE_PATH`, as
  in `npx vitepress build docs --base "$DOCUP_BASE_PATH"`.

The address is part of the build. When you rename a version or move the
project to another path, DocUp builds the site again by itself, for its new
address, as long as it builds the site from your repository. Until that build
is published, the pages have no styles. If you publish by uploading, upload a
build made for the new address.

## Coming from Read the Docs

DocUp accepts every key and value of Read the Docs' version 2 configuration
file, so you can copy `.readthedocs.yaml` to `.docup.yaml` and DocUp reads it
unchanged. That includes values Read the Docs keeps only for compatibility,
such as `ubuntu-20.04`, `htmldir` and `formats: all`.

Five differences are deliberate, and each one can make a build behave
differently:

| Difference | Why |
|---|---|
| Build commands run under `set -euo pipefail`. | A command that fails part-way stops the build, instead of publishing an empty site. |
| `build.apt_packages` is read, and the packages are not installed. | Build images are fixed, and a build cannot run a package manager. The build log lists what it skipped, and names the packages again if the build fails. |
| `build.os` and `build.tools` are read, then ignored. | Each toolchain builds in its own fixed image, which decides the system and the runtime versions. The build log lists what it ignored. |
| `conda` is read, then refused. | The build's error can then say what is wrong, instead of `unknown key: conda`. |
| Translations are versions of one project, not projects of their own. | One project has one set of domains, one access policy, one brand and a real language menu. |

[Builds](builds.md) explains the first difference, which is the one most
likely to affect your first build.

## What `.docup.yaml` cannot set

No key in `.docup.yaml` names a project, an address, a domain, an access
policy, a visibility level, a version or a retention period. DocUp refuses
any key it does not know, so a key like that cannot be added by mistake.

🛑 The same repository can be part of several projects, at a different
address in each. If a repository could choose its own address or its own
readers, it would decide something that belongs to each project's
administrators.

The one exception is `suggested_mount_path`, and it is only a suggestion.
DocUp records it from your latest build, and shows it to each project's
administrators beside your repository's place in their project, on its
**Overview** page. It never moves your repository: they choose the address.
A build of a pull request, or from a fork, does not change it.

## Next steps

- [Builds](builds.md): what happens during a build, and how to add your own
  steps.
- [Navigation](navigation.md): how your site's menu fits into a project made
  from several repositories.
- [What DocUp will accept](uploads.md): the formats and size limits for a
  built site.
- [Documentation skills](https://github.com/DocUpHQ/DocUp/blob/development/skills/README.md):
  teach an AI agent to write documentation in your toolchain, with a starter
  site for each one.
