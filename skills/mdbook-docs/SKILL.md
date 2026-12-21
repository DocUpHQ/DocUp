---
name: mdbook-docs
description: Write and maintain documentation built with mdBook. Covers starting a book, writing pages, SUMMARY.md, book.toml, and checking for the broken links that mdBook does not report. Use it when a project has book.toml, or when someone asks for documentation in mdBook, as many Rust projects do. Use writing-docs with it for what the pages say.
license: Apache-2.0
compatibility: Building needs the mdbook program. Checked with mdBook 0.4.43.
metadata:
  author: The DocUp contributors
  homepage: https://docup.co.uk
---

# Documentation with mdBook

This skill covers the tool. Use the `writing-docs` skill with it for what the pages say, and for the two checking scripts named here.

A project uses mdBook if it has `book.toml`. Read it first, then `SUMMARY.md` in the directory that `src` names (`src` if it is not set).

## Start a new book

`assets/starter` is a small, complete site that builds with no warnings. It shows each construct in this skill in use.

1. Copy everything in it, the files whose names start with a dot included, to the root of the repository.
2. Replace the example text. Ferry is an invented product: leave none of it behind.
3. Set `title`, `description` and `authors` in `book.toml`.
4. Install mdBook as [its guide](https://rust-lang.github.io/mdBook/guide/installation.html) describes, then look at the book:

```bash
mdbook serve --open
```

## Write a page

A page is a Markdown file under `src/`, with one title. mdBook has no front matter: a `---` block at the top would show on the page.

````markdown
# Restore a file from a snapshot

See [ferry sync](ferry-sync.md#options) for the options.

> **Warning:** Restoring replaces the file that is there now.

## Install Ferry

### On macOS

```bash
brew install ferry
```

### On Linux

```bash
sudo apt install ferry
```

In `ferry.yaml`, at the top of the folder:

```yaml
exclude:
  - "*.tmp"
```

![Two folders, with an arrow in each direction between them.](images/sync.svg)
````

- **Callouts and tabs** are not part of mdBook 0.4. Use a quotation with a bold first word, and a heading for each choice.
- **Name a file in the sentence** before its contents: a code block has no title.
- **Code in Rust** is tested by `mdbook test`. Mark an example that must not run with `rust,no_run` or `rust,ignore`.

## Arrange the navigation

`SUMMARY.md` is the menu, and it decides what is in the book. **A page it does not name is not built**, and mdBook does not say so.

```markdown
# Summary

[Overview](index.md)

- [Get started](get-started.md)

# How-to guides

- [Restore a file](restore-a-file.md)
```

A heading names a part of the book. A link outside a list is a page before the first numbered chapter. Indent an entry to put it under another.

## Check it

```bash
mdbook build
python3 check_site.py book/
```

🛑 **mdBook has no strict mode.** It builds a book full of broken links and says nothing, so the second command matters: it is `scripts/check_site.py` in the `writing-docs` skill. Give its full path.

| Mistake | What the build does | What finds it |
|---|---|---|
| A link to a page that does not exist | Says nothing | `check_site.py` |
| A link to a heading that does not exist | Says nothing | `check_site.py` |
| An image that does not exist | Says nothing | `check_site.py` |
| A page that the navigation does not name | Leaves the page out, and says nothing | You: compare the files with `SUMMARY.md` |
| A page in the navigation that does not exist | Stops the build, if `create-missing` is `false`. If not, makes an empty page. | The build |
| `<name>` in a sentence, outside code | Says nothing, and the reader never sees the word | `check_docs.py` |

## Publish it with DocUp

[DocUp](https://docup.co.uk) is a documentation server you run yourself. The starter's `.docup.yaml` is all it needs to build this site:

```yaml
version: 2
toolchain: mdbook
```

To publish a site you built elsewhere, use the `publishing-to-docup` skill.
