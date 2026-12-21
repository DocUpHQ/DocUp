<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Documentation skills

These skills teach an AI agent to write documentation that people can follow, and to build it in the tool your project uses. They work with any agent that reads the [Agent Skills](https://agentskills.io) format, such as Claude Code, Codex and Gemini CLI. You do not need DocUp to use them.

## What each skill does

| Skill | What it does |
|---|---|
| `writing-docs` | How to write each kind of page, and two scripts that check the writing and the links |
| `mkdocs-docs` | MkDocs and Material for MkDocs |
| `sphinx-docs` | Sphinx, in Markdown or reStructuredText |
| `docusaurus-docs` | Docusaurus |
| `antora-docs` | Antora, in AsciiDoc |
| `mdbook-docs` | mdBook |
| `vitepress-docs` | VitePress |
| `starlight-docs` | Starlight, for Astro |
| `openapi-docs` | API references, as OpenAPI descriptions |
| `publishing-to-docup` | Publishing a site to a DocUp server |

Install `writing-docs` and the skill for your tool. Installing them all does no harm: an agent reads a skill only when it needs it.

Each tool's skill comes with a small, complete site that builds with no warnings. An agent can start a new site from it.

## Install them

### In Claude Code

```text
/plugin marketplace add DocUpHQ/DocUp
/plugin install documentation-skills@docup
```

### In Gemini CLI

```bash
gemini skills install https://github.com/DocUpHQ/DocUp --path skills
```

### In Codex and other agents

This asks which skills you want and which agents to give them to. It needs Node.js 22.20 or later:

```bash
npx skills add DocUpHQ/DocUp
```

### By hand

Copy the directories you want into the place your agent looks:

| Agent | For one project | For you, everywhere |
|---|---|---|
| Claude Code | `.claude/skills/` | `~/.claude/skills/` |
| Codex | `.agents/skills/` | `~/.agents/skills/` |
| Gemini CLI | `.gemini/skills/` or `.agents/skills/` | `~/.gemini/skills/` or `~/.agents/skills/` |

The skills are also [one download](https://docup.co.uk/skills/documentation-skills.zip).

## Use them

Ask for what you want. The agent chooses the skills:

- "Write a getting started guide for this project."
- "This repository uses Docusaurus. Add a how-to page for exporting data."
- "Review the pages in `docs/` and fix what is hard to follow."
- "Plan the documentation for this product before you write any of it."

## What they run

Three Python scripts come with the skills, and need nothing installed but Python 3.8:

- `check_docs.py` and `check_site.py` read files. They change nothing and never use the network.
- `publish.py` sends a site to the DocUp server you name, and nowhere else.

Read a skill before you install it, from here or from anywhere. A skill tells your agent what to do.

## Licence

Apache-2.0, as DocUp is. The starter sites are yours to change and publish as you like, with no notice to keep.
