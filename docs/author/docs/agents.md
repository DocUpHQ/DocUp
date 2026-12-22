# How AI agents read your pages

Write pages that an AI assistant can find and quote correctly. This page
explains what an agent receives when it reads documentation you published, and
which habits help it.

Whether agents may read a project at all is an administrator's choice, in
*Let AI agents read your documentation*, in the *Operating DocUp* guide.

## What an agent receives

An agent does not see your page's design. When DocUp publishes a version, it
turns each page into Markdown, one section for each heading. An agent gets:

- **Search results by section.** Each has the section's title, the headings
  above it, a link and up to 300 characters of text.
- **A page, or one section of it**, as Markdown, up to 32 KiB at a time. It
  comes with the page's link, version and commit, so that the agent can cite
  it.
- **Your project's menu**, with its titles and links.

Headings, paragraphs, lists, tables, links and code blocks are kept, with each
code block's language. An API operation is a section too, with its parameters
and responses.

You can read the same Markdown yourself. Put `/_/md/` straight after the
domain, before the rest of the page's address. For
`https://handbook.example.com/en/latest/install.html`, that is:

```text
https://handbook.example.com/_/md/en/latest/install.html
```

## What an agent does not get

- **Pictures.** It gets an image's alternative text and its address, not what
  the image shows.
- **What a script draws in the browser**, such as a table filled in after the
  page loads.
- **The rest of a very long page.** A page's Markdown stops at 256 KiB, with a
  link to the page.
- **Versions that search does not cover.** Search covers a project's default,
  stable and latest versions.

It does get text that is hidden until a reader selects it, such as the other
tabs in a set.

## Write so that a section stands alone

An agent often reads one section and not the page around it. These habits help
it, and help people who arrive from a search:

- **Give each section a heading that says what it answers.** "Rotate the
  signing key" is found; "Next, the keys" is not.
- **Name the thing in the section's first sentence.** Write "The signing key
  expires after a year", rather than "It expires after a year".
- **State the condition with the rule.** If a step applies only to one
  platform, say so in that section.
- **Put facts in text.** A limit shown only in a diagram cannot be quoted.
- **Name a code block's language**, so that the agent knows what it holds.
- **Declare your menu** under `nav:` in `.docup.yaml`. An agent asks DocUp for
  a version's outline and follows that order. Without a menu, it gets a plain
  list of your pages, in the order of their addresses.

## Hidden characters are removed

Some characters show nothing on screen, but an AI model reads them. They can
hide instructions from the person reviewing a page. DocUp removes these before
search or an agent reads the page:

- Unicode tag characters
- characters that change the direction of text
- zero-width spaces and joiners between words
- runs of variation selectors

Your published page is not changed. If a page had characters that are used to
hide text, it is listed under **Hidden text** on the project's **AI agents**
page. The usual cause is text pasted from another program. Delete the line in
your source and type it again.

## AI crawlers are a separate choice

An agent that a reader connects signs in and is checked. An **AI crawler** is
different: it visits public pages by itself, to train a model or to build a
search service.

A project administrator can ask crawlers to stay away, under **AI crawlers** on
the project's **AI agents** page. There are three kinds: crawlers that train AI
models, AI search crawlers, and agents that fetch a page because a person asked
them to. DocUp then names them in the project's `robots.txt`. Refusing training
crawlers also marks the pages as reserved from text and data mining.

**These are requests, and a crawler may ignore them.** Only making the project
private stops one.

## Next steps

- [Navigation](navigation.md): the menu an agent reads to find its way.
- [Publishing an API reference](api-references.md): how operations become
  pages and sections.
