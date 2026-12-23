---
name: vitepress-docs
description: Write and maintain documentation built with VitePress. Covers starting a site, writing Markdown pages (containers, code groups, line highlights), the sidebar, the base address, and a build that stops on dead links. Use it when a project has a .vitepress directory, or when someone asks for documentation in VitePress. Use writing-docs with it for what the pages say.
license: Apache-2.0
compatibility: Building needs Node.js 20 or later. Checked with VitePress 1.6.4.
metadata:
  author: The DocUp contributors
  homepage: https://docup.co.uk
---

# Documentation with VitePress

This skill covers the tool. Use the `writing-docs` skill with it for what the pages say, and for the two checking scripts named here.

A project uses VitePress if it has a `.vitepress` directory, often inside `docs/`. Read its `config.mjs`, `.mts`, `.js` or `.ts` first. The directory that holds `.vitepress` is the root of the site.

## Start a new site

`assets/starter` is a small, complete site that builds with no warnings. It shows each construct in this skill in use.

1. Copy everything in it, the files whose names start with a dot included, to the root of the repository.
2. Replace the example text. Ferry is an invented product: leave none of it behind.
3. Set `title`, `description` and `lang` in `docs/.vitepress/config.mjs`, and `name` in `package.json`.
4. Install the tools and look at it:

```bash
npm install
npm run dev
```

Commit the `package-lock.json` that this makes, so that every build uses the same versions.

## Write a page

A page is a Markdown file, with a description at its top and one title:

````markdown
---
description: Get back a file that a sync deleted or replaced.
---

# Restore a file from a snapshot

See [ferry sync](./ferry-sync.md#options) for the options.

::: warning
Restoring replaces the file that is there now.
:::

::: code-group

```bash [macOS]
brew install ferry
```

```bash [Linux]
sudo apt install ferry
```

:::

```yaml{1-3}
exclude:
  - "*.tmp"
  - drafts/
```

![Two folders, with an arrow in each direction between them.](./images/sync.svg)
````

- **Text is a template here.** VitePress reads each page as a Vue component, so `<name>` in a sentence stops the build, and `{{ value }}` is worked out as code. Put `<name>` in backticks. Backticks do not protect double braces: the text between them disappears, and nothing says so. Put that passage inside `::: v-pre`.
- **Containers** are `info`, `tip`, `warning`, `danger` and `details`. There is no `note`: use `info`. For a title of your own, write `::: tip A title`.
- **A code group** holds code only. For tabs that hold text, use a heading for each choice.
- **A file name on a code block** needs a code group, even for one block.

## Arrange the navigation

`themeConfig.sidebar` is the menu. Links start with `/` and leave out `.md`, and VitePress adds `base` to them:

```js
sidebar: [
  { text: 'Overview', link: '/' },
  { text: 'How-to guides', items: [{ text: 'Restore a file', link: '/restore-a-file' }] },
],
```

## The address the site is served from

VitePress writes the site's address into every link, script and style sheet. If the site is not at the top of its address, and `base` does not say so, readers get pages with no styles and links that fail. DocUp serves a version at `/en/<version>/`, for example.

When DocUp builds the site from its repository, DocUp sets the address, whatever `base` says. Anywhere else, the starter's configuration takes it from `DOCS_BASE_URL`, and uses `/` without one. When you build in CI and upload to a DocUp version called `latest`:

```bash
DOCS_BASE_URL=/en/latest/ npm run build
```

In Git Bash on Windows, put `MSYS_NO_PATHCONV=1` in front of that command, or the address becomes a file path. A DocUp project that serves a single version at the top of its address needs `DOCS_BASE_URL=/`.

## Check it

```bash
npm run build
python3 check_site.py docs/.vitepress/dist --base en/latest
```

The second command is `scripts/check_site.py` in the `writing-docs` skill. Give its full path, and leave out `--base` if you built for `/`. The build stops on a dead link, unless someone set `ignoreDeadLinks`. It says nothing about headings, or about a menu entry that leads nowhere.

| Mistake | What the build does | What finds it |
|---|---|---|
| A link to a page that does not exist | Stops the build | The build |
| A link to a heading that does not exist | Says nothing | `check_site.py` |
| An image that does not exist | Stops the build | The build |
| A page that the navigation does not name | Says nothing | You: compare the files with the navigation |
| A page in the navigation that does not exist | Says nothing | `check_site.py` |
| `<name>` in a sentence, outside code | Stops the build | The build |

## Publish it with DocUp

[DocUp](https://docup.co.uk) is a documentation server you run yourself. The starter's `.docup.yaml` is all it needs to build this site:

```yaml
version: 2
toolchain: vitepress
```

To publish a site you built elsewhere, use the `publishing-to-docup` skill.
