---
name: starlight-docs
description: Write and maintain documentation built with Starlight, the documentation theme for Astro. Covers starting a site, writing Markdown and MDX pages (asides, tabs, code titles), the sidebar, the base address, and finding the broken links that Astro does not report. Use it when a project has @astrojs/starlight in astro.config.mjs, or when someone asks for documentation in Starlight or Astro. Use writing-docs with it for what the pages say.
license: Apache-2.0
compatibility: Building needs Node.js 22.23.4 or later. Checked with Starlight 0.43.3 and Astro 7.5.1.
metadata:
  author: The DocUp contributors
  homepage: https://docup.co.uk
---

# Documentation with Starlight

This skill covers the tool. Use the `writing-docs` skill with it for what the pages say, and for the two checking scripts named here.

A project uses Starlight if its `astro.config.mjs`, `.ts`, `.js`, `.cjs`, `.mts` or `.cts` has the `starlight()` integration. Read that file first. Pages are in `src/content/docs/`.

## Start a new site

`assets/starter` is a small, complete site that builds with no warnings. It shows each construct in this skill in use.

1. Copy everything in it, the files whose names start with a dot included, to the root of the repository.
2. Replace the example text. Ferry is an invented product: leave none of it behind.
3. Set `site`, `title` and `description` in `astro.config.mjs`, and `name` in `package.json`.
4. Install the tools and look at it:

```bash
npm install
npm run dev
```

Commit the `package-lock.json` that this makes, so that every build uses the same versions.

## Write a page

A page is a file under `src/content/docs/`. It must have a `title`, which Starlight shows as the heading. **Do not write a `#` heading as well**, or the page has two titles.

````mdx
---
title: Restore a file from a snapshot
description: Get back a file that a sync deleted or replaced.
---

import { Tabs, TabItem } from '@astrojs/starlight/components';

See [ferry sync](../ferry-sync/#options) for the options.

:::caution
Restoring replaces the file that is there now.
:::

<Tabs syncKey="operating-system">
<TabItem label="macOS">

```bash
brew install ferry
```

</TabItem>
<TabItem label="Linux">

```bash
sudo apt install ferry
```

</TabItem>
</Tabs>

```yaml title="ferry.yaml" {1-3}
exclude:
  - "*.tmp"
  - drafts/
```

![Two folders, with an arrow in each direction between them.](../../assets/sync.svg)
````

- **Links go to addresses, not files.** From `restore-a-file.md`, the page `ferry-sync.md` is `../ferry-sync/`. From `index.md`, it is `./ferry-sync/`. A link that starts with `/` has to include the site's `base`.
- **Asides** are `note`, `tip`, `caution` and `danger`. There is no `warning`. For a title of your own, write `:::tip[A title]`.
- **A page that uses a component** is named `.mdx`. There, `<name>` or `{value}` in a sentence is read as code: put it in backticks.
- **Images** go in `src/assets/`, so that the build checks them.

## Arrange the navigation

`sidebar` in `astro.config.mjs` is the menu. `slug` is the page's path without its extension:

```js
sidebar: [
  { label: 'Overview', slug: 'index' },
  { label: 'How-to guides', items: [{ label: 'Restore a file', slug: 'restore-a-file' }] },
],
```

## The address the site is served from

Astro writes the site's address into every link, script and style sheet. If the site is not at the top of its address, and `base` does not say so, readers get pages with no styles and links that fail. DocUp serves a version at `/en/<version>/`, for example.

When DocUp builds the site from its repository, DocUp sets the address, whatever `base` says. Anywhere else, the starter's configuration takes it from `DOCS_BASE_URL`, and uses `/` without one. When you build in CI and upload to a DocUp version called `latest`:

```bash
DOCS_BASE_URL=/en/latest/ npm run build
```

In Git Bash on Windows, put `MSYS_NO_PATHCONV=1` in front of that command, or the address becomes a file path. A DocUp project that serves a single version at the top of its address needs `DOCS_BASE_URL=/`.

## Check it

```bash
npm run build
python3 check_site.py dist --base en/latest
```

🛑 **Astro does not check links**, and the starter's link plug-in checks only those that start with `/`. The second command checks them all: it is `scripts/check_site.py` in the `writing-docs` skill. Give its full path, and leave out `--base` if you built for `/`.

| Mistake | What the build does | What finds it |
|---|---|---|
| A link to a page that does not exist | Says nothing | `check_site.py` |
| A link to a heading that does not exist | Says nothing | `check_site.py` |
| An image that does not exist | Stops the build | The build |
| A page that the navigation does not name | Says nothing | You: compare the files with the navigation |
| A page in the navigation that does not exist | Stops the build | The build |
| `<name>` in a sentence, outside code | In `.md`, says nothing, and the reader never sees the word. In `.mdx`, stops. | `check_docs.py` |

## Publish it with DocUp

[DocUp](https://docup.co.uk) is a documentation server you run yourself. The starter's `.docup.yaml` is all it needs to build this site:

```yaml
version: 2
toolchain: starlight
```

To publish a site you built elsewhere, use the `publishing-to-docup` skill.
