---
name: mkdocs-docs
description: Write and maintain documentation built with MkDocs or Material for MkDocs. Covers starting a site, writing pages in its Markdown (admonitions, tabs, code titles), the navigation, and a strict build that stops on broken links. Use it when a project has mkdocs.yml, or when someone asks for documentation in MkDocs. Use writing-docs with it for what the pages say.
license: Apache-2.0
compatibility: Building needs Python 3.8 or later. Checked with MkDocs 1.6.1 and Material for MkDocs 9.8.2.
metadata:
  author: The DocUp contributors
  homepage: https://docup.co.uk
---

# Documentation with MkDocs

This skill covers the tool. Use the `writing-docs` skill with it for what the pages say, and for the two checking scripts named here.

A project uses MkDocs if it has `mkdocs.yml` or `mkdocs.yaml`. Read that file first. `docs_dir` says where the pages are (`docs` if it is not set), `theme` and `markdown_extensions` decide which constructs work, and `nav` is the menu.

## Start a new site

`assets/starter` is a small, complete site that builds with no warnings. It shows each construct in this skill in use.

1. Copy everything in it, the files whose names start with a dot included, to the root of the repository.
2. Replace the example text. Ferry is an invented product: leave none of it behind.
3. Set `site_name`, `site_description` and `nav` in `mkdocs.yml`.
4. Install the tools and look at it:

```bash
python3 -m venv .venv
. .venv/bin/activate
pip install -r requirements.txt
mkdocs serve
```

On Windows, activate it with `.venv\Scripts\activate`.

Material for MkDocs says that it gets fixes until 5 May 2027, and names Zensical as its successor. Tell the person this before you start a new site with it.

## Write a page

A page is a Markdown file under `docs/`. Give it a description, then one title:

````markdown
---
description: Get back a file that a sync deleted or replaced.
---

# Restore a file from a snapshot

See [ferry sync](ferry-sync.md#options) for the options.

!!! warning

    Restoring replaces the file that is there now.

!!! note "A title of your own"

    The text is indented by four spaces.

=== "macOS"

    ```bash
    brew install ferry
    ```

=== "Linux"

    ```bash
    sudo apt install ferry
    ```

```yaml title="ferry.yaml" hl_lines="1-3"
exclude:
  - "*.tmp"
  - drafts/
```

![Two folders, with an arrow in each direction between them.](images/sync.svg)
````

- **Callouts** are `note`, `tip`, `info`, `warning` and `danger`. `??? note` makes one that opens and closes. They need the `admonition` and `pymdownx.details` extensions.
- **Tabs** need `pymdownx.tabbed` and a theme that styles them, such as Material.
- **Links** go to the file, with its `.md`, from the page that links. Never write a link that starts with `/`.
- **In a numbered list**, indent what belongs to a step by four spaces. With three, the numbers start again at 1.
- **A blank line** goes before every list, or it becomes part of the paragraph.

## Arrange the navigation

`nav` in `mkdocs.yml` is the menu. Paths are relative to `docs/`:

```yaml
nav:
  - Overview: index.md
  - Get started: get-started.md
  - How-to guides:
      - Restore a file: restore-a-file.md
```

Add every new page to it, and change it when you rename one.

## Check it

```bash
mkdocs build --strict
```

The site is in `site/`. Never publish a build that ran without `--strict`. The starter's `validation` block makes it stricter still: by default, MkDocs only mentions a missing heading, or a page left out of `nav`. Copy that block into an older site.

| Mistake | What the build does | What finds it |
|---|---|---|
| A link to a page that does not exist | Stops the build | The build |
| A link to a heading that does not exist | Stops the build | The build |
| An image that does not exist | Stops the build | The build |
| A page that the navigation does not name | Stops the build | The build |
| A page in the navigation that does not exist | Stops the build | The build |
| `<name>` in a sentence, outside code | Says nothing, and the reader never sees the word | `check_docs.py` |

## Publish it with DocUp

[DocUp](https://docup.co.uk) is a documentation server you run yourself. The starter's `.docup.yaml` is all it needs to build this site:

```yaml
version: 2
toolchain: mkdocs
mkdocs:
  configuration: mkdocs.yml
  fail_on_warning: true
```

To publish a site you built elsewhere, use the `publishing-to-docup` skill. DocUp has MkDocs and Material already. For another plug-in, list a requirements file under `python.install`. A plug-in that reads git history does not work there, because DocUp removes `.git` before it builds.
