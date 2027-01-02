---
name: publishing-to-docup
description: Publish a documentation site to a DocUp server. Covers writing .docup.yaml so that DocUp builds the repository, uploading a site built elsewhere, publishing from CI, and fixing a refused build or upload. Use it when someone wants documentation on DocUp, when a project has a .docup.yaml or .readthedocs.yaml to publish with DocUp, or when a DocUp build or upload fails. To install a DocUp server, read https://docup.co.uk/agents/install.md instead.
license: Apache-2.0
compatibility: The publishing script needs Python 3.8 or later, and access to the DocUp server.
metadata:
  author: The DocUp contributors
  homepage: https://docup.co.uk
---

# Publishing to DocUp

DocUp is a documentation server that people run themselves. Its words:

- **A project** is one documentation site, such as `handbook`.
- **A version** is one published copy of it, such as `latest` or `v2.1`, served at `/en/latest/`.
- **The dashboard** is where people manage projects. The documentation has another address.

There are two ways to publish. Ask the person which one their server uses, if you cannot tell:

| | DocUp builds it | You upload it |
|---|---|---|
| What starts it | A push to the repository | Your CI, or a person |
| What it needs | `.docup.yaml`, and building turned on by the server's operator | An API token |
| Choose it when | Building is on, and the site uses a tool DocUp knows | Building is off, or the site needs something DocUp's sandbox does not have |

Building is off on a new server.

## Let DocUp build it

Put `.docup.yaml` at the root of the repository, or, when the repository holds several documentation sites, in each site's folder, which the operator names as the component's `source_path`. Paths in the file are read from the folder it is in. The skill for the site's tool has the right one. This is the smallest:

```yaml
version: 2
toolchain: mkdocs
```

The tools are `sphinx`, `mkdocs`, `docusaurus`, `antora`, `mdbook`, `vitepress` and `starlight`. For any other, give the commands, and write the site to `$DOCUP_OUTPUT/html`:

```yaml
version: 2
build:
  commands:
    - ./build-docs.sh
    - cp -r public $DOCUP_OUTPUT/html
```

- **A `.readthedocs.yaml` works as it is.** Do not write a second file unless something has to change.
- **An unknown key stops the build**, and the message names it. Every key is in `docs/reference/docs/index.md` in [DocUp's repository](https://github.com/DocUpHQ/DocUp).
- **Any command that fails stops the build.** So does a variable that is not set.
- **There is no `.git`** while the site builds, so anything that reads history fails.
- **The network is limited** to the package registries and hosts the operator allows.

Somebody with access adds the repository to the project in the dashboard. Do not ask the person for their password to do it for them.

## Upload it

The project and the version have to exist, and the person has to have chosen who can read each of them: nobody can read a new version until they do. They also need an API token. They make one in the dashboard, on the organisation's **API tokens** page: choose `project.version.publish` under **What it may do**, and limit **Where it works** to this project.

🛑 **Never ask for the token in the chat, and never write it in a file in the repository.** Ask the person to put it in the `DOCUP_TOKEN` environment variable, or in the CI's secret store under that name.

Build the site with its strict mode on, then send the output directory:

```bash
python3 scripts/publish.py site --server https://docs-admin.example.com --project handbook --dry-run
python3 scripts/publish.py site --server https://docs-admin.example.com --project handbook
```

The path is relative to this file. `--server` is the dashboard's address. The first command checks the site and sends nothing. Add `--version v2.1` for another version, and `--openapi openapi` to publish [API references](https://docup.co.uk/skills/README.md) with it.

🛑 **Publishing replaces what readers see.** Before the second command, tell the person the project and the version, unless they named both.

## Publish from CI

Copy `scripts/publish.py` into the repository, so that the pipeline does not depend on this skill. This is a GitHub Actions job for a MkDocs site:

```yaml
name: Documentation
on:
  push:
    branches: [main]
permissions:
  contents: read
jobs:
  publish:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - uses: actions/setup-python@v5
        with:
          python-version: '3.13'
      - run: pip install -r requirements.txt
      - run: mkdocs build --strict
      - run: python3 publish.py site --server https://docs-admin.example.com --project handbook
        env:
          DOCUP_TOKEN: ${{ secrets.DOCUP_TOKEN }}
```

If the script says that the version is pinned, somebody rolled it back or withdrew it on purpose. Tell the person, who decides whether to unpin it: **Unpin** in the version's actions menu on the project's **Versions** page, which also shows why it was pinned, or `DELETE /api/v3/projects/<project>/versions/<version>/pin` with a token that has `project.version.rollback`. Do not work round it.

Publish from the main branch only. If the repository pins its actions to a commit, pin these too.

## Check it

Open the version's address, such as `https://handbook.docs.example.net/en/latest/`. Look at a page as well as the first one, follow a link, and try the search. A project that is not public answers `404` to anybody who is not signed in.

## When it is refused

| What you see | Why | What to do |
|---|---|---|
| `the site was built for another address` | Docusaurus, VitePress and Starlight write the address into the pages | Build again with the base address `/en/<version>/`. The tool's skill says how |
| `unauthenticated` | The token is missing, wrong or out of date | The person makes a new one |
| `forbidden` | The token cannot publish, or not here | It needs `project.version.publish` for this project |
| `not_found` | No such project or version, or the token cannot see it | Check both names in the dashboard |
| `contract.missing_html_index` | There is no `index.html` at the top | Send the output directory itself. In Antora, set `site.start_page` |
| `contract.symlink_rejected` | The site holds a symbolic link | Put the file there instead |
| Another `contract.` name | The site breaks one of DocUp's rules | Look the name up in `docs/author/docs/uploads.md` in [DocUp's repository](https://github.com/DocUpHQ/DocUp) |
| The site has no styles | It was built for another address and sent another way | As the first row |

For a build that fails, read its log in the dashboard. The first error is the one that matters.
