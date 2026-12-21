# Structuring a documentation site

Any reader, on any page, should know where they are, find the page they need, and see where to go next.

## Plan from the reader's tasks

1. List the kinds of reader: the person who uses the product, the one who runs it, the one who builds on it.
2. For each, list what they want to do and ask, in their words.
3. Give each task or question a page type.
4. Group the pages, write the landing page, then decide the order for a newcomer.
5. Mark the gaps: tasks with no page, and pages that serve no task.

Show the outline before you write any page. Give each page its type and one line on what it is for.

## Group by what readers do

Name a section after an activity or a part of the product that readers know, never after a team or a module. Follow the reader's path:

```text
<Product> user guide
├── Overview                          landing page
├── Get started                       quickstart
├── Tutorials                         in the order to take them
├── <An area, named after the task>
│   ├── <Idea or feature>             concept page or feature guide
│   └── <Verb> <object>               how-to guide, one for each task
├── Run <product>                     how-to guides for administrators
├── Reference
│   ├── <Settings, commands or API>
│   └── Limits
└── Help
    ├── Troubleshoot <area>
    └── Get help
```

Two or three levels are enough. Keep a label in the navigation to two to five words.

## Make every page stand alone

Readers come from a search, not from the page before. So every page says what it needs, explains or links its terms, and sends a reader who is in the wrong place to the right one.

## Titles and descriptions

- A title is unique in the site and starts with the word people search for.
- Give every page a one-sentence description in its front matter. Search results, link previews and AI assistants show it.

## Links

- Link an idea to its own page the first time a page mentions it.
- End a guide with two to four next steps, each with what the reader does there.
- Do not send a reader away in the middle of steps for something they need to finish them.

## One home for each fact

Give a limit, a rule or a procedure one page. Elsewhere, say it in a clause and link. The exception is a reference entry, which repeats what it needs.

## Moving pages

A page's address is a promise. When you rename or move a page, add a redirect from the old address, or say that one is needed. Search the site for links to it, and build with the strict mode on.
