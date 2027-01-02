<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Operate DocUp (for AI agents)

Look after a running installation. Every command runs in `/srv/docup` on the server, as a user in the `docker` group.

DocUp has no program on the host. Its commands are `docker compose exec -T app php artisan docup:<name>`. Add `--help` to see a command's options, and `--json` for output to parse. `docup:doctor --json` is the health check: it exits `0` when nothing failed.

🛑 Ask the person before you restore, upgrade, delete anything or turn on building.

## Look at it

```bash
cd /srv/docup
docker compose ps -a --format '{{.Service}} {{.State}} {{.Health}}'
docker compose logs app --since 10m --tail 50
```

`app`, `db`, `cache`, `worker` and `scheduler` run all the time. `containment` is a check that runs once and exits with `0`.

## Change a setting

Edit `.env`, then run `docker compose up -d`. 🛑 `docker compose restart` keeps the old settings, because Compose reads `.env` only when it creates a container.

`docs/operator/docs/configuration.md`, in the checkout, lists every setting. Put a value that contains `$`, `#` or a space in single quotes.

## Turn on mail

Until this is done, invitations and warnings are written to the log and nobody receives them. Ask for the SMTP server, port, username and sender address, and set them:

```sh
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=docup@example.com
MAIL_FROM_ADDRESS="docup@example.com"
```

🛑 The person types `MAIL_PASSWORD` into `.env` on the server themselves. Then run `docker compose up -d`, and `docup:doctor`: its **Mail delivery** check connects to the relay and signs in, without sending anything. To prove a message arrives, have the person invite themselves or trigger a notification they subscribe to.

## Invite people

```bash
cd /srv/docup
docker compose exec -T app php artisan docup:users:invite ada@example.com acme org_member --as=grace@example.com </dev/null
```

It prints a link that lets its holder join, for 14 days. Without mail, the person passes it on themselves. The roles are `org_admin`, `org_member` and `org_auditor`, and with `--project=acme/handbook`, `project_admin`, `project_maintainer`, `project_writer` and `project_reader`.

To let somebody only read a private project, make them its `project_reader`, and send them [the link that signs them in](publish.md#4-check-it).

## Brand it

An organisation's theme covers every project in it. With an API token that holds `organisation.update`, draft it, then publish the revision the answer names:

```bash
curl -sS -X POST "$DOCUP_URL/api/v3/organisation/theme-revisions" -H "Authorization: Bearer $DOCUP_TOKEN" \
  -H 'Content-Type: application/json' -d '{"tokens": {"brand.name": "Acme Docs", "color.brand.primary": "#0b5cd5"}}'
curl -sS -X POST "$DOCUP_URL/api/v3/organisation/theme-revisions/$REVISION/publish" -H "Authorization: Bearer $DOCUP_TOKEN"
```

A `422` with `contrast_too_low` means a colour pair is below 3:1. Change the colours rather than sending `override_contrast`; 🛑 an override is the person's decision, and needs their reason.

🛑 The sign-in pages show the **installation's** theme, which no API token can change. Hand it to the person: "Open **Installation** › **Theme** in the dashboard, set `brand.name` and the colours, save the draft, then publish it." Check it was done: `curl -sS "$DOCUP_URL/login"` holds the brand name they chose.

DocUp has no raw HTML in themes. If `.env` still sets `DOCUP_ALLOW_RAW_HTML_BRANDING`, delete the line: DocUp no longer reads it.

## Add security headers to a domain

A domain's documentation pages can carry extra security headers. With an API token that holds `organisation.domain.manage`, set one by name:

```bash
HEADER=referrer-policy
curl -sS -X PUT "$DOCUP_URL/api/v3/domains/$DOMAIN/header-policies/$HEADER" -H "Authorization: Bearer $DOCUP_TOKEN" \
  -H 'Content-Type: application/json' -d '{"value": "strict-origin-when-cross-origin"}'
```

`GET .../header-policies` lists the names DocUp allows. A `422` with `domain.header_not_allowed` means the name is not one of them. A Content-Security-Policy is sent beside DocUp's own, so it can only tighten it, and one with `sandbox` is refused with `domain.header_value_unsafe`. Check it arrived: `curl -sSI "https://<domain>/"` shows the header on the page it redirects to.

## Set up sign-in for the whole installation

LDAP, client certificates and a trusted header serve every organisation, and only a person with the security administrator role can set them up. 🛑 Hand it over: "Add `DOCUP_PERMITTED_AUTH_TYPES=ldap` (or the method you use) to `.env` and restart, then open **Installation** › **Sign-in methods**, create the method, probe it, test a login and make it active. Map each directory group to a reader group for the organisation it is for." Check it was done: `docker compose exec app php artisan docup:auth:list` shows the method as `active`.

## Let AI assistants read the documentation

DocUp has an MCP server, through which somebody's AI assistant can search and read what that person may read. It cannot change anything. It is off until the person asks for it.

🛑 Before you turn it on, tell the person that what an assistant reads is sent to the company that runs it. Then ask:

1. **Which projects may assistants read?** Expose those and no others.
2. **Does a gateway in front of the dashboard ask people to sign in,** such as Cloudflare Access? If so, they have [five paths to let past it](dns-and-tls.md#when-a-gateway-asks-people-to-sign-in) first.

It needs the dashboard on `https`, so it does not work on a trial. This lets assistants read the project `handbook` of the organisation `acme`:

```bash
cd /srv/docup
docker compose exec -T app php artisan docup:mcp --enabled=on --as=grace@example.com </dev/null
docker compose exec -T app php artisan docup:agents acme --access=opt_in --as=grace@example.com </dev/null
docker compose exec -T app php artisan docup:agents acme --project=handbook --exposure=exposed --as=grace@example.com </dev/null
```

Expect `enabled on` from the first. The change takes effect at once.

### Check it from outside

Run this on your own machine, not on the server. It asks each path an AI application uses, with no sign-in:

```bash
DOCUP=https://docs-admin.example.com
curl -sS -o /dev/null -w 'server %{http_code}\n' "$DOCUP/.well-known/oauth-authorization-server"
curl -sS -o /dev/null -w 'organisation %{http_code}\n' "$DOCUP/.well-known/oauth-protected-resource/mcp/acme"
curl -sS -o /dev/null -w 'endpoint %{http_code}\n' -X POST "$DOCUP/mcp/acme"
curl -sS -o /dev/null -w 'token %{http_code}\n' -d grant_type=none "$DOCUP/oauth/token"
curl -sS -o /dev/null -w 'revoke %{http_code}\n' -d token=none "$DOCUP/oauth/revoke"
```

| Path | Expect | Why |
|---|---|---|
| `server` | `200` | |
| `organisation` | `200` | |
| `endpoint` | `401` | DocUp asks the application to sign in |
| `token` | `400` | DocUp refuses a request with nothing in it |
| `revoke` | `200` | There was nothing to end |

- **`302` or `403`** means a gateway answered instead of DocUp. The person has not let that path past it yet.
- **`404`** means that assistants are off for the installation or for that organisation, or that its short name is wrong.

### Tell the person

1. **The address to give an AI application** is `https://docs-admin.example.com/mcp/acme`. `docs/operator/docs/agents-connect.md`, in the checkout, has the steps for readers. ChatGPT, on the web, and Claude have been tested. Do not promise that another application works.
2. **The first connection waits for approval.** An administrator approves each new application on the organisation's **AI agents** page.
3. **Readers need a DocUp account,** or an identity provider that serves the whole organisation.
4. **To stop it all,** run `docup:mcp --enabled=off`. `docs/operator/docs/agents.md` has everything smaller than that.

## Back up

A backup holds the documentation and the database. It does not hold `APP_KEY` or `DOCUP_AUDIT_KEY`, and it cannot be restored without `APP_KEY`, so the person keeps both keys somewhere else.

```bash
cd /srv/docup
docker compose exec -T app php artisan docup:backup </dev/null
```

It goes into the `backups` volume, in a directory named after the time. That volume is on the same disk as the database, so also copy it off the server. This lists the backups, then copies the newest to `./docup-backup`:

```bash
cd /srv/docup
docker compose exec -T app ls /var/lib/docup/backups </dev/null
docker compose cp "app:/var/lib/docup/backups/$(docker compose exec -T app ls /var/lib/docup/backups </dev/null | tail -1)" ~/docup-backup
```

To back up every night, offer this line for `crontab -e`:

```text
15 2 * * *  cd /srv/docup && docker compose exec -T app php artisan docup:backup
```

DocUp never deletes an old backup. Agree with the person how many to keep.

To restore one, read `docs/operator/docs/backup.md` in the checkout first. `docup:restore` only checks the backup until you add `--confirm`, and then it replaces everything. Stop the edge (`docker compose stop caddy`) before a confirmed restore and start it after. 🛑 Tell the person that anything revoked since the backup (API tokens, share links, sessions, removed accounts, access rules) is live again and must be revoked again: that step is theirs.

## Upgrade

Any `1.x` to `1.y`, at most two minor versions apart. Read the release notes of every release between the two first, and tell the person about anything they must do. There is no way back but a restore, so back up first. Set `RELEASE` to the new release's tag:

```sh
cd /srv/docup
docker compose exec -T app php artisan docup:backup </dev/null
git fetch --quiet --tags && git checkout --quiet "$RELEASE"
```

If building is on (`COMPOSE_FILE` in `.env` names `compose.builds.yaml`), fetch the new release's build images too, or every build fails until someone does:

```sh
cd /srv/docup
docker compose -f compose.images.yaml create
```

🛑 If `.env` has `DOCUP_IMAGE_*` lines, those images are pinned by digest and stay on the old release. Replace the lines with the new release's `build-images.env`, after checking its signature, as `docs/operator/docs/installing.md` ("Pin the images builds run in") describes. If you cannot check the signature, stop and hand that step to the person.

Then:

```sh
cd /srv/docup
docker compose up -d --quiet-pull --wait --wait-timeout 600 app
docker compose exec -T app php artisan docup:upgrade </dev/null
```

The last command changes nothing. It says what the upgrade would do, and refuses if it is not safe. Show the person what it says. If they agree:

```sh
cd /srv/docup
DB_USERNAME=root DB_PASSWORD="$(docker compose exec -T db printenv MYSQL_ROOT_PASSWORD </dev/null)" docker compose exec -T -e DB_USERNAME -e DB_PASSWORD app php artisan docup:upgrade --confirm </dev/null
docker compose up -d
docker compose exec -T app php artisan docup:doctor </dev/null
```

It runs as the database's owner, because DocUp's own account cannot change a table. The dashboard is down while it runs, and the documentation stays up.

## Build from repositories

Off by default. 🛑 **Turning it on gives DocUp control of the host.** Each build runs code from the repositories in a container of its own, and the service that starts those containers holds Docker's socket, which is as good as `root`. Give DocUp a machine with nothing else on it. If the person cannot, build in their CI and [upload the result](publish.md#publish-from-ci) instead.

With their clear agreement, and their choice of what separates a build from the host: `gvisor` (stronger; needs `runsc` registered as a Docker runtime, which the person installs) or `runc` (builds share the host's kernel). DocUp will not start with building on until `DOCUP_BUILD_ISOLATION` is set, and the choice is theirs, not yours:

```sh
cd /srv/docup
echo 'DOCUP_BUILD_ISOLATION=runc' >> .env   # or gvisor, as the person chose
echo 'COMPOSE_FILE=compose.yaml:compose.builds.yaml' >> .env
docker compose -f compose.images.yaml create
docker compose up -d
docker compose exec -T app php artisan docup:doctor </dev/null
```

Then the repository needs a `.docup.yaml`, which the documentation skills cover, and the person connects it in the dashboard under **Repositories**. For a GitLab repository, the webhook is added at GitLab by the person: tell them to choose a **signing token** there (GitLab 19.1 and later) rather than a secret token, and to paste it into **GitLab signing token** in DocUp's webhook steps. The secret token signs nothing, so a captured delivery can be replayed as any push. Check it took: the page says DocUp now checks the repository's deliveries against the signing token.

A pull request from a fork is refused with `rejected.fork_builds_disabled` unless the project turned on **Pull requests from forks** on its **Overview** page (`fork_builds_enabled` in `PATCH /api/v3/projects/{project}`). It is off by default. Turning it on runs strangers' commands on the build host, without secrets, so it is the person's decision: never turn it on for them unasked. The same goes for **Build logs for everyone** (`anonymous_build_logs`), which lets anybody read a public project's build logs, with their file paths and dependency versions. Releases up to 0.0.1 did build them. After an upgrade from one, ask the person to look through **Builds** for pull requests they do not recognise.

A build that a restart cut off is marked `infra.runner_lost` within a few minutes. Start it again with [the builds request](publish.md#build-from-the-repository-instead).

## Stop it

`docker compose stop` stops DocUp and keeps everything. It can take 10 minutes, because the worker finishes the build it is on. `docker compose down` also removes the containers, and still keeps the data.

🛑 `docker compose down -v` deletes every document, account and backup in the installation, and cannot be undone. Run it only when the person has asked for exactly that, and confirm it with them first.
