<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Install DocUp (for AI agents)

Install DocUp on one Linux host with Docker Compose. You run the commands. The person you work for makes the decisions in step 1 and does the three things only they can do: change DNS, give you access to the host, and create their own password.

**Finished means:** `docup:doctor` exits `0`, the dashboard answers `200` over HTTPS, and the person has signed in.

**Time:** the commands take a few minutes. DNS changes can take longer.

## Rules

1. **Never show a secret.** Do not print `.env`, a password, a key or a token, and do not repeat one in chat. Commands on this page write secrets to files without printing them.
2. **Never delete data.** Do not run `docker compose down -v`, `docker volume rm` or `docker system prune --volumes`, and do not overwrite an existing `.env`. If an installation is already there, stop and ask.
3. **Ask before you change the host** beyond DocUp's own directory: installing Docker, opening a firewall port, editing another web server.
4. **Do not turn on building** unless the person asks for it. It gives DocUp control of the host. See [Operate DocUp](operate.md#build-from-repositories).
5. **Read each result** before the next step. If it differs from "Expect", look in [Troubleshoot DocUp](troubleshoot.md). Do not work around a check that fails.

## 1. Ask these questions once

Ask them together, before you touch anything. Use the answers in place of the example values on this page.

| Question | Example here | Notes |
|---|---|---|
| Trial on this machine, or a real installation on a server? | server | A trial needs none of the other answers but the last. Follow the "Trial" notes. |
| How do I reach the server? | `ssh ops@203.0.113.10` | Their SSH key must already work. Never ask for a password or a private key in chat. |
| What is the dashboard's hostname? | `docs-admin.example.com` | |
| What is the documentation's hostname? | `docs.example.net` | 🛑 It must be on a **different registrable domain** from the dashboard: `example.com` and `example.net`, not two names under `example.com`. DocUp does not start otherwise. If they own one domain, they need a second. |
| Who can change DNS for both, and at which provider? | | The records are in [Hostnames and HTTPS](dns-and-tls.md). |
| Is there a proxy, load balancer or tunnel that already provides HTTPS? | no | No: DocUp serves HTTPS itself, on ports 80 and 443. Yes: it goes in front of DocUp. |
| Does anything in front ask people to sign in before they reach a site, such as Cloudflare Access? | no | Yes: it stops programs as well as people. Read [When a gateway asks people to sign in](dns-and-tls.md#when-a-gateway-asks-people-to-sign-in) before step 7. |
| Will you use a free certificate from Let's Encrypt, or does your organisation issue its own? | Let's Encrypt | Let's Encrypt needs their agreement to its terms. For their own, they need one certificate for [three names](dns-and-tls.md#use-a-certificate-the-person-already-has). |
| Will people open it from the internet, or only from inside your network? | the internet | Only inside: the DNS records can exist on their own DNS server alone. |
| What email address and name are for the first administrator? | `grace@example.com` | They choose the password themselves, in step 8. |
| Should people's AI assistants be able to search and read the documentation? | no | Off unless they say yes, because what an assistant reads goes to the company that runs it. Yes: [turn it on](operate.md#let-ai-assistants-read-the-documentation) once something is published. |

Mail (SMTP) can wait. Without it, DocUp works and sends no email.

## 2. Check the host

Run this on the host. It changes nothing.

```bash
. /etc/os-release; echo "os=$PRETTY_NAME arch=$(uname -m) user=$(id -un)"
awk '/MemTotal/{printf "memory_gb=%.1f\n",$2/1048576}' /proc/meminfo
echo "disk_free=$(df -h --output=avail / | tail -1 | tr -d ' ')"
echo "docker=$(docker version -f '{{.Server.Version}}' 2>&1 | tail -1)"
echo "compose=$(docker compose version --short 2>&1 | tail -1)"
for tool in git curl openssl awk; do command -v "$tool" >/dev/null && echo "$tool=ok" || echo "$tool=missing"; done
for port in 80 443; do ss -Hltn "sport = :$port" | grep -q . && echo "port_$port=used" || echo "port_$port=free"; done
[ -e /srv/docup ] && echo "srv_docup=exists" || echo "srv_docup=absent"
```

Expect, and what to do if not:

| Line | Needed | Otherwise |
|---|---|---|
| `arch` | `x86_64` | The published images are x86-64 only. On another processor, add `docker compose build` before step 5. |
| `memory_gb` | 3.7 or more (a "4 GB" server) | Tell the person. Less is not supported. |
| `disk_free` | 20G or more | Tell the person. |
| `docker` | a version number | "permission denied": the user is not in the `docker` group. "not found": ask to install Docker Engine from <https://docs.docker.com/engine/install/>, not from the distribution's own packages. |
| `compose` | 2 or higher | Install the `docker-compose-plugin` package from the same place. |
| `port_80`, `port_443` | `free`, when DocUp serves HTTPS itself | Something else is serving there. Ask. It is probably the proxy to put DocUp behind. |
| `srv_docup` | `absent` | Stop. There may be an installation. Look at it, and ask. |

**Trial:** ports 80 and 443 are not used. On macOS or Windows (in WSL 2), the first two lines and the port check do not apply.

## 3. Get the release

```bash
RELEASE=$(curl -fsSL https://api.github.com/repos/DocUpHQ/DocUp/releases/latest | sed -n 's/^ *"tag_name": *"\([^"]*\)".*/\1/p')
echo "release=$RELEASE"
```

🛑 If the release is lower than `v1.0.0`, DocUp has no installable release yet. Tell the person that and stop. Only if they want a trial of unreleased code, use `development` as the release: Compose then builds the images on the host, which takes several minutes.

```bash
sudo install -d -o "$(id -un)" -g "$(id -gn)" /srv/docup
git clone --quiet https://github.com/DocUpHQ/DocUp.git /srv/docup
git -C /srv/docup checkout --quiet "$RELEASE"
git -C /srv/docup describe --tags --always
```

Expect the release's tag. From here on, read `/srv/docup/agents/` instead of the website: those pages match the version you are installing.

## 4. Write the settings

This makes `.env` with new keys and passwords, readable by its owner only. It does nothing if `.env` exists.

```bash
cd /srv/docup
[ -e .env ] || ( umask 077; sed "s|^APP_KEY=$|APP_KEY=base64:$(openssl rand -base64 32)|; s/^DOCUP_AUDIT_KEY=$/DOCUP_AUDIT_KEY=$(openssl rand -hex 32)/; s/^DB_PASSWORD=$/DB_PASSWORD=$(openssl rand -hex 24)/; s/^DB_ROOT_PASSWORD=$/DB_ROOT_PASSWORD=$(openssl rand -hex 24)/; s/^DB_MAINTENANCE_PASSWORD=$/DB_MAINTENANCE_PASSWORD=$(openssl rand -hex 24)/; s/^DOCUP_METRICS_TOKEN=$/DOCUP_METRICS_TOKEN=$(openssl rand -hex 32)/" .env.example > .env )
awk -F= '/^(APP_KEY|DOCUP_AUDIT_KEY|DB_PASSWORD|DB_ROOT_PASSWORD|DB_MAINTENANCE_PASSWORD)=/{print $1, (length($0) > length($1) + 40 ? "set" : "MISSING")}' .env
```

Expect five lines that end in `set`.

**Trial:** go to step 5. The shipped hostnames work as they are.

Then set the hostnames. Use the person's own names on the last four lines:

```bash
cd /srv/docup
setting() { KEY="$1" VALUE="$2" awk 'BEGIN{k=ENVIRON["KEY"]; v=ENVIRON["VALUE"]} index($0, k "=")==1{print k "=" v; done=1; next} {print} END{if(!done) print k "=" v}' .env > .env.new && cat .env.new > .env; rm -f .env.new; }
umask 077
setting DOCUP_APP_HOST docs-admin.example.com
setting DOCUP_DOCS_APEX docs.example.net
setting DOCUP_ASSET_HOST assets.docs.example.net
setting DOCUP_PREVIEW_APEX ""
```

- `DOCUP_ASSET_HOST` is a name directly below the documentation's hostname.
- An empty `DOCUP_PREVIEW_APEX` turns pull-request previews off. They need a third registrable domain.
- Leave `APP_URL` empty, `APP_ENV=production` and `APP_DEBUG=false`.

Then set how HTTPS arrives. **If DocUp serves HTTPS itself:**

```bash
cd /srv/docup
sed -i 's/^DOCUP_HTTP_PORT=.*/DOCUP_HTTP_PORT=80/; s/^DOCUP_HTTPS_PORT=.*/DOCUP_HTTPS_PORT=443/' .env
```

**If a proxy or tunnel provides HTTPS:** follow [Behind a proxy or tunnel](dns-and-tls.md#behind-a-proxy-or-tunnel) for these two settings and `DOCUP_TRUSTED_PROXIES`, then come back.

## 5. Start it

```bash
cd /srv/docup
docker compose config --quiet && docker compose up -d --quiet-pull --wait --wait-timeout 600 app
docker compose ps --format '{{.Service}} {{.State}} {{.Health}}'
```

Expect `app`, `db` and `cache` as `running healthy`. The first run downloads the images, so allow it several minutes.

If `app` restarts over and over, read `docker compose logs app --tail 20`. DocUp refuses unsafe settings when it starts, and the message names the setting.

## 6. Prepare the database

Three parts, in this order. All are safe to run again.

```bash
cd /srv/docup
docker compose exec -T app php artisan docup:install --no-interaction </dev/null
```

Expect exit code `0` and `ok    migrations applied`. `FAIL` lines about DNS are normal until the records exist. `skip  first administrator` is right: the person makes their own account in step 8.

Then make the audit log append-only. DocUp cannot do this itself, because it takes privileges DocUp must never hold:

```bash
cd /srv/docup
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" docup' < deploy/mysql/init/10-audit-append-only.sql
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD" --init-command="SET @docup_app_user = \"$MYSQL_USER\"" docup' < deploy/mysql/init/30-application-principal.sql
docker compose exec -T db sh -c 'mysql -u root -p"$MYSQL_ROOT_PASSWORD"' <<< "ALTER USER 'docup_maintenance'@'%' IDENTIFIED BY '$(sed -n 's/^DB_MAINTENANCE_PASSWORD=//p' .env)'"
```

Expect no output but MySQL's warning about a password on the command line. That password never leaves the database container.

Then start everything else:

```bash
cd /srv/docup
docker compose up -d
```

## 7. Hostnames and HTTPS

**Trial:** go to step 8.

Follow [Hostnames and HTTPS](dns-and-tls.md). Give the person the DNS records to add, then provide the certificate.

## 8. Have the person create their account

🛑 Do not choose, ask for or handle their password. Give them this command to run in their own terminal. They answer **Yes** to "Create the first administrator account now?", then enter a name, an email address and a password:

```bash
ssh -t ops@203.0.113.10 'cd /srv/docup && docker compose exec app php artisan docup:install'
```

**Trial:** they run `docker compose exec app php artisan docup:install` in `/srv/docup`.

That account owns the installation. The password needs at least 10 characters, with a lower-case letter, an upper-case letter, a number and a symbol.

## 9. Check it

```bash
cd /srv/docup
REPORT=$(docker compose exec -T app php artisan docup:doctor --json </dev/null); echo "exit=$?"
printf '%s\n' "$REPORT" | grep -E -A2 '"status": "(fail|warn)"'
```

Expect `exit=0`, which means nothing failed. Each entry has a `status` (`pass`, `warn`, `fail` or `pending`), a `check` and a `detail`, and `detail` says what to do. `docup:doctor` finds what nothing else notices.

- **Fix every `fail`.** The first account and the DNS records clear the ones left from step 6.
- **Read every `warn`**, and tell the person which apply to them. On one server with no mail, these are expected: previews off, no advisory check, an unencrypted database link inside Docker, one person with both owner roles, no mail, no maintenance window, no audit digest file, and an asset host that shares the documentation's domain.

Then check from outside, on your own machine rather than the server:

```bash
curl -sS -o /dev/null -w 'dashboard %{http_code}\n' https://docs-admin.example.com/login
curl -sS -o /dev/null -w 'documentation %{http_code}\n' https://docs.example.net/
```

Expect `200` from both, with no certificate error. Do not add `-k`: a certificate error is a failure to fix. If a gateway asks people to sign in, the dashboard answers `302` or `403` instead, and the person checks it in their browser.

**Trial:** use `http://docup.localhost:8080/login` and `http://docup-docs.localhost:8080/`.

## 10. Hand over

Tell the person:

1. **Where it is:** the dashboard's address, and the documentation's. Documentation is empty until something is published.
2. **Back up two keys, separately.** `APP_KEY` and `DOCUP_AUDIT_KEY` are in `/srv/docup/.env`. Without `APP_KEY`, every stored secret is lost. They copy them to their password manager themselves. Do not print them.
3. **Backups are not scheduled.** Offer to [set that up](operate.md#back-up).
4. **When the certificate expires,** and whether it renews by itself.
5. **What is off:** mail, building from repositories, previews, and reading by AI assistants.
6. **What `docup:doctor` still warns about.**

Then offer the next step: [publish their documentation](publish.md). If they said yes to AI assistants, [turn that on](operate.md#let-ai-assistants-read-the-documentation) after it.
