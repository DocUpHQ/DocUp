---
name: sphinx-docs
description: Write and maintain documentation built with Sphinx, in MyST Markdown or reStructuredText. Covers starting a site, directives and roles, cross-references, the toctree, and a strict build that stops on broken references. Use it when a project has a Sphinx conf.py, or when someone asks for documentation in Sphinx, MyST or reStructuredText. Use writing-docs with it for what the pages say.
license: Apache-2.0
compatibility: Building needs Python 3.13 or later (Sphinx 9.2 requires it). Checked with Sphinx 9.2.0, MyST-Parser 5.2.1 and Furo 2025.12.19.
metadata:
  author: The DocUp contributors
  homepage: https://docup.co.uk
---

# Documentation with Sphinx

This skill covers the tool. Use the `writing-docs` skill with it for what the pages say, and for the two checking scripts named here.

A project uses Sphinx if it has a `conf.py` that sets `extensions` or `html_theme`, usually in `docs/` or `docs/source/`. Read it first. If `extensions` has `myst_parser`, pages can be Markdown. Write new pages in the language the others use.

## Start a new site

There are two starters with the same pages: `assets/starter` in MyST Markdown, and `assets/starter-rst` in reStructuredText. Use Markdown unless the project or its writers already use reStructuredText. Each builds with no warnings.

1. Copy everything in one of them, the files whose names start with a dot included, to the root of the repository.
2. Replace the example text. Ferry is an invented product: leave none of it behind.
3. Set `project`, `author` and `copyright` in `docs/conf.py`.
4. Install the tools, build it and look at it:

```bash
python3 -m venv .venv
. .venv/bin/activate
pip install -r docs/requirements.txt
sphinx-build -W --keep-going -b dirhtml docs docs/_build/html
python3 -m http.server --directory docs/_build/html
```

On Windows, activate it with `.venv\Scripts\activate`.

## Write a page in MyST Markdown

`````markdown
# Restore a file from a snapshot

See [ferry sync](ferry-sync.md#options) for the options.

:::{warning}
Restoring replaces the file that is there now.
:::

::::{tab-set}

:::{tab-item} macOS

```bash
brew install ferry
```

:::

:::{tab-item} Linux

```bash
sudo apt install ferry
```

:::

::::

```{code-block} yaml
:caption: ferry.yaml
:emphasize-lines: 1-3

exclude:
  - "*.tmp"
  - drafts/
```

![Two folders, with an arrow in each direction between them.](images/sync.svg)
`````

- `:::` needs `colon_fence` in `myst_enable_extensions`. Without it, open and close the callout with three backticks instead, and keep `{warning}` after the first three.
- A link to a heading needs `myst_heading_anchors` in `conf.py`.
- A block that holds others has more colons than they do: `::::` around `:::`.

## Write a page in reStructuredText

```rst
Restore a file from a snapshot
==============================

See :doc:`ferry sync <ferry-sync>`, or :ref:`its options <ferry-sync-options>`.

.. warning::

   Restoring replaces the file that is there now.

.. tab-set::

   .. tab-item:: macOS

      .. code-block:: bash

         brew install ferry

   .. tab-item:: Linux

      .. code-block:: bash

         sudo apt install ferry

.. code-block:: yaml
   :caption: ferry.yaml
   :emphasize-lines: 1-3

   exclude:
     - "*.tmp"
     - drafts/

.. image:: images/sync.svg
   :alt: Two folders, with an arrow in each direction between them.
```

- **A heading's line** is at least as long as its text. Use `=` for the title, then `-`, then `~`, in every file.
- **To link to a heading**, put a label such as `.. _ferry-sync-options:` before it, with a blank line between, and use `:ref:`.
- **Code** takes two backticks: ` ``--dry-run`` `. One backtick means something else.
- **A directive's text** is indented by three spaces, after a blank line.

In both languages, tabs need the `sphinx_design` extension.

## Arrange the navigation

The menu comes from `toctree` directives, usually in the home page. Every page belongs to one:

````markdown
```{toctree}
:hidden:
:caption: How-to guides

restore-a-file
```
````

```rst
.. toctree::
   :hidden:
   :caption: How-to guides

   restore-a-file
```

Name pages without their extension. `:hidden:` keeps the list out of the page and leaves it in the menu.

On DocUp, the reader menu is built from the toctrees in the home page only, so put the top level of the menu there. `self`, `:glob:`, a section's `index` page and a name with its extension all work. With the `singlehtml` builder there are no separate pages, so DocUp builds no menu.

## Document code from its own comments

For a Python package, `sphinx.ext.autodoc` writes reference pages from docstrings. The build imports the package, so its requirements have to be installed where the site is built. Read the result as a reader would: a docstring written for a colleague is rarely enough for a user.

## Check it

```bash
sphinx-build -W --keep-going -b dirhtml docs docs/_build/html
```

`-W` makes every warning an error, and `--keep-going` shows them all. Never publish a build that ran without `-W`. The starters set `nitpicky = True`, which reports references that Sphinx would otherwise pass over. In a site that documents Python code, that can report many types from other packages: add those to `nitpick_ignore`, or leave the setting out.

| Mistake | What the build does | What finds it |
|---|---|---|
| A link to a page that does not exist | Stops the build | The build |
| A link to a heading that does not exist | Stops the build | The build |
| An image that does not exist | Stops the build | The build |
| A page that the navigation does not name | Stops the build | The build |
| A page in the navigation that does not exist | Stops the build | The build |
| `<name>` in a sentence, outside code | In MyST, says nothing, and the reader never sees the word | `check_docs.py` |

## Publish it with DocUp

[DocUp](https://docup.co.uk) is a documentation server you run yourself. The starter's `.docup.yaml` is all it needs to build this site:

```yaml
version: 2
toolchain: sphinx
python:
  install:
    - requirements: docs/requirements.txt
sphinx:
  configuration: docs/conf.py
  builder: dirhtml
  fail_on_warning: true
```

To publish a site you built elsewhere, use the `publishing-to-docup` skill. Add `formats: [pdf, epub]` for a PDF and an EPUB of the manual.
