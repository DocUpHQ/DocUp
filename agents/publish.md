<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Publish documentation (for AI agents)

Put a built documentation site on a DocUp installation through its API. The site can come from any generator: DocUp serves the HTML you upload.

To write the documentation first, use the [documentation skills](https://docup.co.uk/skills/README.md).

## Words DocUp uses

- An **organisation** holds projects and people. A new installation has none.
- A **project** is one documentation site, such as `handbook`, served at `https://handbook.docs.example.net/`.
- A **version** is one published copy of it, such as `latest` or `v2.1`, served at `/en/latest/`. Each upload goes to one version.

Ask the person for the organisation's name, the project's name and who can read it: anybody, or only people they choose. 🛑 If they do not say it is public, make it private.

## 1. Create the organisation and a token

Run this on the server. It needs the first administrator's email address, and does it for them:

```bash
cd /srv/docup
docker compose exec -T app php artisan docup:organisations:create acme "Acme" --as=grace@example.com </dev/null
( umask 077; docker compose exec -T app php artisan docup:tokens:create grace@example.com acme --name=agent --expires=+1day --capability=project.create --capability=project.update --capability=project.visibility.update --capability=project.version.publish --json </dev/null | sed -n 's/.*"token": *"\([^"]*\)".*/Authorization: Bearer \1/p' > ~/docup-token )
test -s ~/docup-token && echo "token saved"
```

Expect `acme created` and `token saved`. The token works for a day. `~/docup-token` holds it as a header, so that `curl` can read it from the file, and it never appears in a command, in the process list or in chat.

Skip the second line if the organisation exists already.

## 2. Create the project

These commands run anywhere that has `~/docup-token`. Set `DOCUP` to the dashboard's address. On a trial, it is `http://docup.localhost:8080`.

```bash
DOCUP=https://docs-admin.example.com
curl --fail-with-body -sS -X POST "$DOCUP/api/v3/projects" -H @"$HOME/docup-token" -H "Content-Type: application/json" -d '{"slug":"handbook","name":"Handbook","visibility":"public"}'
curl --fail-with-body -sS -X POST "$DOCUP/api/v3/projects/handbook/versions" -H @"$HOME/docup-token" -H "Content-Type: application/json" -d '{"slug":"latest"}'
curl --fail-with-body -sS -X PUT "$DOCUP/api/v3/projects/handbook/versions/latest/visibility" -H @"$HOME/docup-token" -H "Content-Type: application/json" -d '{"visibility":"public"}'
curl --fail-with-body -sS -X PUT "$DOCUP/api/v3/projects/handbook/versions/latest/default" -H @"$HOME/docup-token"
```

Expect JSON from each.

**For a private project, send `"visibility":"members"` in both the first and the third command.** 🛑 Do not leave the third out. A new version is `restricted`: nobody can read it, not even its owner.

| Value | Who can read it |
|---|---|
| `public` | Anybody |
| `authenticated` | Anybody who can sign in |
| `members` | People invited to the organisation or the project |
| `restricted` | Only people a reader policy names. To start with, nobody |

An error is JSON with an `error`, which names it, and usually a `message`. A `403` names the capability the token lacks.

## 3. Upload the site

The archive is a `zip`, a `tar` or a `tar.gz` with one directory called `html`, and `index.html` at the top of it. This makes one from the generator's output directory. Set `SITE` to that directory:

```bash
SITE=site
STAGE=$(mktemp -d) && cp -r "$SITE" "$STAGE/html" && tar -czf site.tar.gz -C "$STAGE" html && rm -r "$STAGE"
DOCUP=https://docs-admin.example.com
curl --fail-with-body -sS -X POST "$DOCUP/api/v3/projects/handbook/versions/latest/uploads" -H @"$HOME/docup-token" -F archive=@site.tar.gz
```

| Generator | Build command | Output directory |
|---|---|---|
| MkDocs | `mkdocs build --strict` | `site` |
| Sphinx | `sphinx-build -W -b html docs _build/html` | `_build/html` |
| Docusaurus | `npm run build` | `build` |
| Antora | `npx antora antora-playbook.yml` | `build/site` |
| mdBook | `mdbook build` | `book` |
| VitePress | `npx vitepress build docs` | `docs/.vitepress/dist` |
| Astro Starlight | `npm run build` | `dist` |

🛑 Docusaurus, VitePress and Astro Starlight write the site's address into every page. Build them for the version's address, `/en/latest/`, or readers get pages with no styles. Set `baseUrl` in Docusaurus, and `base` in the other two.

An upload to `latest` is published at once, unless somebody has rolled the version back. Then the answer is `202` with `"refusal": "pinned"`. Do not work round it: tell the person, who decides whether to unpin it, with **Unpin** in the version's actions menu on the project's **Versions** page, or with `DELETE /api/v3/projects/<project>/versions/<version>/pin` and a token that has `project.version.rollback`. The page shows the reason the version was pinned; read it to them. DocUp refuses an archive that holds a symbolic link, two entries with one name, HTML that is already compressed, or more than 50,000 files. The error's name starts with `contract.` and says which rule.

To publish API references as well, put each OpenAPI file in a directory called `openapi` beside `html` in the archive, as `<name>.yaml` or `<name>.json`.

## 4. Check it

```bash
curl -sS -L -o /dev/null -w '%{http_code} %{url_effective}\n' https://handbook.docs.example.net/
```

Expect `200` and an address that ends in `/en/latest/`.

**A private project answers `404`** to somebody who is not signed in, so `404` is right here. The page says "That page is not here", the same as for an address that does not exist, with a **Sign in** link under it. You can also give the person this link, which signs them in and then opens the documentation:

```text
https://handbook.docs.example.net/_/auth/start?return=/en/latest/
```

You cannot sign in for them, so ask them to open it and tell you what they see. They then invite each reader with the role **Reader** and this project, on the organisation's **Members** page, or you do it with [`docup:users:invite`](operate.md#invite-people). Readers use the same link.

Give the person the address. Then delete the token file, unless you are about to publish again: `rm ~/docup-token`.

## Publish from CI

🛑 Create a token that can only publish, for the pipeline alone. The person makes it in the dashboard, on the organisation's **API tokens** page, with `project.version.publish` and this one project. They put it in the CI's secret store as `DOCUP_TOKEN` themselves.

This is the upload step. It runs after the build, with `site` as the generator's output directory:

```sh
mkdir upload && mv site upload/html && tar -czf site.tar.gz -C upload html
curl --fail-with-body -sS -X POST "$DOCUP_URL/api/v3/projects/handbook/versions/latest/uploads" \
  -H "Authorization: Bearer $DOCUP_TOKEN" -F archive=@site.tar.gz
```

`--fail-with-body` makes the step fail when DocUp refuses the upload, and shows why.

## Build from the repository instead

DocUp can build the site itself on every push. It is off on a new installation, and turning it on gives DocUp control of the host. Read [Build from repositories](operate.md#build-from-repositories) with the person first.

If the repository uses git submodules, connect it with `"submodules_enabled": true` (`POST /api/v3/repositories`); DocUp then checks them out one level deep, and sends the repository's token only to its own host. Without it, a configuration asking for submodules stops the build with `config.submodules_not_enabled`.

Once it builds, a push starts a build. To build a version again without one, for example after a build failed for a reason outside the repository:

```sh
curl --fail-with-body -sS -X POST "$DOCUP_URL/api/v3/projects/handbook/versions/latest/builds" -H "Authorization: Bearer $DOCUP_TOKEN"
```

It answers `202` before the build runs, and `422` with `build.disabled` when building is off or `build.no_source` when no component of the version has a repository. A site made from several repositories builds all of them, and is published when each has a build. The token needs `project.version.publish`. In the dashboard it is **Build now** on the project's **Versions** page.

To rebuild on a schedule, such as nightly, `POST /api/v3/projects/{project}/schedules` with `cron_expression` (five fields, `0 2 * * *` is 02:00 daily), `timezone` (an IANA name such as `Europe/London`) and, for one version, `version`; without it the default version is built. The token needs `project.update`. In the dashboard it is **Scheduled builds** on the **Versions** page. A time the clocks skip is skipped that day and a time that happens twice runs once, so suggest a time outside 01:00–03:00 or `UTC`.

A site made from several repositories has one menu section per repository unless the version has a layout. To arrange the menu by topic, set one; each item is `{"label", "children"}`, `{"label", "link"}` or `{"include": "<repository's short name>"}`, and every required repository must be included:

```sh
curl --fail-with-body -sS -X PATCH "$DOCUP_URL/api/v3/projects/handbook/versions/latest" -H "Authorization: Bearer $DOCUP_TOKEN" -H "Content-Type: application/json" -d '{"layout": [{"label": "Using it", "children": [{"include": "author"}]}, {"label": "Reference", "children": [{"include": "reference"}]}]}'
```

A `422` lists each problem under `errors.layout`; nothing is stored. The menu changes at the version's next publish. The token needs `project.update`.

The API describes itself: `GET /api/v3/openapi.json` on the dashboard's hostname lists every path, the capability each needs, the fields each request takes (`requestBody`), each read's query parameters, and each response. A write that takes no body says why in its `description`. Read the fields from there rather than guessing them; these pages say what they mean.
