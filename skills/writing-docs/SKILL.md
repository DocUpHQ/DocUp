---
name: writing-docs
description: Write, restructure or review documentation that people read to use a product, whichever documentation tool builds it. Covers user guides, quickstarts, tutorials, how-to guides, concept pages, reference pages, troubleshooting pages and whole documentation sites. Use it when asked to write, plan, edit, improve or check documentation, a manual, a help page or a README for users. Use the skill for the site's own tool with it, such as mkdocs-docs or sphinx-docs, for syntax and builds. Not for internal design documents, marketing copy or code comments.
license: Apache-2.0
compatibility: The two checking scripts need Python 3.8 or later. Everything else needs nothing.
metadata:
  author: The DocUp contributors
  homepage: https://docup.co.uk
---

# Writing documentation

Documentation takes a reader from a question to a result they are sure of. Know who is reading and what they want to do. Give each page one job. Say exactly what to do and what will happen. Stop when the job is done.

This skill covers the words and the structure. The skill for the site's tool covers its syntax, its navigation file and its build: `mkdocs-docs`, `sphinx-docs`, `docusaurus-docs`, `antora-docs`, `mdbook-docs`, `vitepress-docs` or `starlight-docs`. Use both.

## Work in this order

1. **Look at what exists.** Find the tool, the navigation file, the house style and the pages near the one you are changing. Follow them where they disagree with this skill.
2. **Settle the reader, the goal and the page type** (section 1).
3. **Collect the facts** (section 2). Do not draft around a gap.
4. **Outline from the page type's anatomy** in [page types](references/page-types.md), then write.
5. **Put the page in the navigation**, and link to it from the pages that lead to it.
6. **Check it**: read it against section 7, run the two scripts, and build the site with its strict mode on.
7. **Tell the person** which reader you assumed, what you could not confirm, and which pages you would add next.

## 1. Reader, goal, page type

- **Reader:** who arrives here, and what do they know already?
- **Goal:** what can they do or understand at the end? Write it as a result: "turn on two-step sign-in", not "two-step sign-in".
- **Page type:** choose one.

| The reader asks | Page type | It ends with |
|---|---|---|
| Where do I start? | Landing page | Links by situation, not prose |
| What is this, and why would I use it? | Concept page | A link to using it |
| How do I use this feature? | Feature guide | Next steps |
| How do I get a first result? | Quickstart | What to try next |
| I am new. Can you teach me? | Tutorial | What was learned, and its limits |
| How do I do this one task? | How-to guide | How to check it worked |
| What exactly does this accept or do? | Reference page | Nothing; it is looked up |
| What went wrong? | Troubleshooting page | Where to get more help |

A page with two jobs does neither. Write two pages and link them.

If nobody told you who the reader is, work it out from the product, say what you assumed, and carry on. Ask only if the answer would change the page type or the facts.

## 2. Facts before words

Fluent documentation that is wrong does more harm than none.

- **Take names from the product.** That means labels, commands, options, field names, error messages, limits, defaults and versions. Copy them exactly.
- **Read the source, not your memory.** Use the code, the `--help` output, the schema, the API description and the running product. Run the commands you document, where that is safe.
- **Never invent a detail to finish a sentence.** Write `TODO: confirm the button's label` where it belongs, and list every TODO for the person at the end.
- **Find what varies**: the plan, the role, the operating system, the version. Say which case each instruction is for.
- **Keep secrets and personal data out**, from examples and from screenshots too.

## 3. Voice

Write as a knowledgeable colleague beside the reader: plain, calm and exact.

- Call the reader "you". Name the product as the one that acts: "Ferry copies the file."
- Use the present tense and the active voice: "The import fails", not "The import will be failed".
- Give instructions as instructions: "Select **Save**", not "You should select" or "Please select".
- Leave out words that belittle: simply, just, easy, obviously. A reader who finds the step hard now feels slow as well.
- Leave out words that sell: powerful, seamless, robust, effortless. Say what the thing does and where it stops.
- Leave out exclamation marks.
- Say what is not supported, what costs money, what cannot be undone, and which errors are expected.
- Reassure with a fact: "Nothing is deleted until you select **Delete** a second time."

A tutorial can be warm. A how-to guide is brisk. A reference page is terse. A troubleshooting page is steady, because its reader is under stress.

## 4. Sentences and paragraphs

| Measure | Aim for |
|---|---|
| Words in a sentence, on average | 10 to 16, with some variety |
| Sentences over 25 words | Fewer than one in ten |
| Sentences in a paragraph | 1 to 3 |
| Words between headings | 100 to 200 |

- **Start with the point.** The first sentence of a page says what the thing is, or what the page helps the reader do.
- **One idea in a paragraph, one action in a step, one new term in a section.**
- **Show, then explain.** Give the command or the screen first.
- **Put the common case first**, and move exceptions to a later section.
- **Put a warning just before the step it is about**, not at the top of the page.

## 5. Structure

- **Headings** use capitals as a sentence does. A task heading starts with a verb: "Restore a snapshot". A concept heading is a noun: "Snapshots". A troubleshooting heading is the symptom in the reader's words.
- **One title**, and no skipped levels.
- **Number a list** only when the order matters. Introduce each list with a sentence that ends in a colon.
- **Use a table** to compare things that share attributes, or to look something up. Keep a cell to a phrase.
- **Callouts:** three on a page at most. A note is easy to miss, a tip is optional, and a warning is for loss, cost, exposure, or anything that cannot be undone. Never put a step in one, because readers skip them.
- **Code** is for anything typed or seen exactly. Name the language of every block. Put a command and its output in separate blocks, so that the command copies cleanly.
- **Placeholders** look like `<household-name>`. Say what goes in each one.
- **Link text** names the page it leads to. Never "here".
- **Images** need alternative text that says what they show. Never put a fact only in an image.

[Style](references/style.md) settles the finer points: word choice, interface verbs, numbers, dates, tables and accessibility.

## 6. Steps

1. Say what the steps achieve, then what the reader needs first.
2. Write one action in each step, with the place before the action: "On **Members**, select **Invite**."
3. Put the condition first: "To keep a copy, select **Download**."
4. Say what the reader sees when it worked, at least at the end.
5. Warn before a step that cannot be undone, and say how to keep a copy.
6. Past seven steps, divide the task and give each part a heading.
7. Finish with how to check the result, and where to go next.

## 7. Check it

Read the page once as its reader:

- [ ] It does one job, and its first sentence says what that is.
- [ ] A reader who came to the wrong page is sent to the right one near the top.
- [ ] Every label, command, value and limit is real, or is marked TODO.
- [ ] What the reader needs comes before the steps. Results are shown. Warnings come first.
- [ ] Each term is explained where it first appears, and keeps one name.
- [ ] Every link and image works, and link text names its target.
- [ ] A guide ends with next steps.

Then run the scripts that come with this skill. Paths are relative to this file; on Windows, use `python`.

```bash
python3 scripts/check_docs.py docs/ --reader technical
```

`check_docs.py` reads Markdown, reStructuredText and AsciiDoc. It lists long sentences, wording that slows a reader down, vague links and missing alternative text. Use `--reader general` for people who are not technical, and `--reader reference` for reference pages. Its findings are prompts to read a line again: fix what reads badly and leave what is right.

Build the site as the tool's skill says, then check what was built:

```bash
python3 scripts/check_site.py site/
```

`check_site.py` finds links, headings and images that go nowhere, in the HTML of any tool. An error is always a fault. Several tools build a site with broken links and say nothing.

## References

| Read | When |
|---|---|
| [Page types](references/page-types.md) | Before you outline a page: its parts, a skeleton and its length |
| [Explaining an idea](references/explaining.md) | The reader is new to the subject |
| [Reference pages](references/reference-pages.md) | You document settings, a configuration file, a command or an API |
| [Structuring a site](references/structure.md) | You plan or rearrange more than one page |
| [Style](references/style.md) | You need to settle a detail |

The examples use an invented command-line tool, Ferry, which keeps two folders the same.
