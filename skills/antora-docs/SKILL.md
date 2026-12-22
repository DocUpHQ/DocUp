---
name: antora-docs
description: Write and maintain documentation built with Antora in AsciiDoc. Covers starting a site, the playbook and component files, modules, xrefs, admonitions and tables, the navigation file, and a build that stops on broken xrefs. Use it when a project has antora.yml or an Antora playbook, or when someone asks for documentation in Antora or AsciiDoc. Use writing-docs with it for what the pages say.
license: Apache-2.0
compatibility: Building needs Node.js 20 or later and git. Checked with Antora 3.2.3.
metadata:
  author: The DocUp contributors
  homepage: https://docup.co.uk
---

# Documentation with Antora

This skill covers the tool. Use the `writing-docs` skill with it for what the pages say, and for the two checking scripts named here.

A project uses Antora if it has an `antora.yml`, which describes a component, or a playbook such as `antora-playbook.yml`, which describes a site. Read both. A component's pages can be in one repository and the site's playbook in another.

## Start a new site

`assets/starter` is a small, complete site that builds with no warnings. It shows each construct in this skill in use.

1. Copy everything in it, the files whose names start with a dot included, to the root of the repository.
2. Replace the example text. Ferry is an invented product: leave none of it behind.
3. In `docs/antora.yml`, set `name`, which becomes part of every address, and `title`.
4. In `antora-playbook.yml`, set the site's title, and `start_page` to `<name>::index.adoc`.
5. Commit the files, then build the site and look at it:

```bash
git add .docup.yaml .gitignore antora-playbook.yml docs
git commit -m "Start the documentation"
npx --yes antora@3.2.3 antora-playbook.yml
python3 -m http.server --directory build/site
```

Antora reads its pages from a git repository, so there has to be at least one commit. After that, it uses the files as they are on disk, committed or not.

The pages have a fixed place:

```text
docs/
├── antora.yml
└── modules/
    └── ROOT/
        ├── nav.adoc
        ├── images/
        └── pages/
```

`ROOT` is the main module. Its pages have no module name in their address.

## Write a page

A page is an `.adoc` file under `pages/`. Its description goes straight after its title, with no blank line between:

```asciidoc
= Restore a file from a snapshot
:description: Get back a file that a sync deleted or replaced.

See xref:ferry-sync.adoc#options[ferry sync] for the options.

WARNING: Restoring replaces the file that is there now.

. List the snapshots of the file:
+
[source,bash]
----
ferry snapshot list photos/beach.jpg
----
. Restore the one you want, by its number.

.ferry.yaml
[source,yaml]
----
exclude:
  - "*.tmp"
----

[cols="1,3",options="header"]
|===
|Code |Meaning

|`0`
|The folders match.
|===

image::sync.svg["Two folders, with an arrow in each direction between them."]

[#options]
== Options
```

- **One pair of marks:** `*bold*`, `_italic_` and `` `code` ``. Markdown's `**` and `#` headings do not belong here.
- **Code with `--`, `*` or `<`** can be changed by AsciiDoc. Write `` `+--dry-run+` `` to keep it as typed.
- **Links to pages** are `xref:`, never `link:`, so that Antora checks them. To another module: `xref:module:page.adoc[Text]`. To another component: `xref:component:module:page.adoc[Text]`.
- **A list item with more than one part** joins them with `+` on a line of its own.
- **Images** are named without a path. A comma in the description needs quotation marks around it.
- **Callouts** are `NOTE:`, `TIP:`, `IMPORTANT:`, `WARNING:` and `CAUTION:`.
- **Tabs** are not part of AsciiDoc. The starter uses a title on each block instead. Use `[tabs]` only if the playbook lists `@asciidoctor/tabs`.

## Arrange the navigation

`nav.adoc` is a list, and `antora.yml` names it under `nav`:

```asciidoc
* xref:index.adoc[Overview]
* How-to guides
** xref:restore-a-file.adoc[Restore a file]
```

## Check it

```bash
npx --yes antora@3.2.3 antora-playbook.yml
```

The site is in `build/site/`. The starter's `runtime.log.failure_level: warn` is what stops the build on a mistake. Without it, Antora reports a broken `xref` and finishes as if all was well.

| Mistake | What the build does | What finds it |
|---|---|---|
| A link to a page that does not exist | Stops the build | The build |
| A link to a heading that does not exist | Says nothing | `check_site.py` |
| An image that does not exist | Stops the build | The build |
| A page that the navigation does not name | Says nothing | You: compare the files with the navigation |
| A page in the navigation that does not exist | Stops the build | The build |
| `<name>` in a sentence, outside code | Nothing goes wrong: AsciiDoc shows it | Nothing to find |

## Publish it with DocUp

[DocUp](https://docup.co.uk) is a documentation server you run yourself. The starter's `.docup.yaml` is all it needs to build this site:

```yaml
version: 2
toolchain: antora
```

To publish a site you built elsewhere, use the `publishing-to-docup` skill. DocUp's build cannot fetch pages from other repositories, so every source in the playbook has to be local, as `url: .` is. The playbook needs `site.start_page`, or the site has no first page and DocUp refuses it.
