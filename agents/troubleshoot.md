<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Troubleshoot DocUp (for AI agents)

Find the symptom, confirm the cause, then fix it. Start with these two, from `/srv/docup`:

```bash
cd /srv/docup
docker compose ps -a --format '{{.Service}} {{.State}} {{.Health}}'
docker compose exec -T app php artisan docup:doctor </dev/null | grep -E 'FAIL|warn'
```

`docup:doctor` says what to do about each line. If it cannot run, read `docker compose logs app --tail 20`: DocUp writes one JSON object to a line, and `message` is the part to read.

🛑 Do not switch off a check to get past it. Settings that start with `DOCUP_UNSAFE_`, `DOCUP_ALLOW_`, `DOCUP_ACKNOWLEDGE_` or `DOCUP_DANGEROUSLY_` remove a protection. Only the person can decide that.

## It does not start

| Symptom | Cause | Fix |
|---|---|---|
| `permission denied` on `/var/run/docker.sock` | The user is not in the `docker` group | The person agrees to `sudo usermod -aG docker <user>`. Then start a new SSH session |
| `DB_PASSWORD is not set` | `.env` is missing or not filled in | [Step 4 of Install DocUp](install.md#4-write-the-settings) |
| `port is already allocated` or `address already in use` | Another service has port 80 or 443 | Find it with `sudo ss -ltnp 'sport = :80'`. Ask. It is often the proxy to [put DocUp behind](dns-and-tls.md#behind-a-proxy-or-tunnel) |
| `app` restarts, and the log says two origins share a registrable domain | Two of `DOCUP_APP_HOST`, `DOCUP_DOCS_APEX` and `DOCUP_PREVIEW_APEX` are under one domain, or under a country suffix DocUp does not know, such as `com.pl` | Give them different registrable domains. Leave `DOCUP_PREVIEW_APEX` empty if there are only two. If the log names a suffix and says DocUp may not know it, and the person registered both domains, set `DOCUP_PUBLIC_SUFFIXES` to that suffix |
| `app` restarts, and the log names `DOCUP_TRUSTED_PROXIES` | It holds `*`, `private` or something that is not an address | Give the proxy's own address or network |
| Compose starts to build instead of downloading | The checkout is not a release, or the host is not x86-64 | Let it build, or check out a release's tag |
| The doctor says that no scheduled job has succeeded, or names one that fails every time | The scheduler is not running, or its jobs fail while its container says `healthy` | Read `docker compose logs scheduler --tail 50`, then `docker compose restart scheduler`. If the log says that a process cannot be started and DocUp is older than 1.0.0, [upgrade](operate.md#upgrade): earlier versions left a process behind every minute |
| `containment` has exited with `1` | It ran before the database was prepared | Finish step 6 of the install, then `docker compose up -d` |
| `containment` has exited with `1`, and its log says the edge redirected the probe to HTTPS | A proxy or tunnel in front ends TLS, and the self-test connected to the app container directly | Set `DOCUP_CONTAINMENT_EDGE=` (empty) in `.env`, so the self-test goes through the proxy as readers do, then `docker compose up -d` |

## It cannot be reached

| Symptom | Cause | Fix |
|---|---|---|
| The name does not resolve | The DNS record is missing or still spreading | [DNS records](dns-and-tls.md#dns-records) |
| `docup:doctor` says a name resolves on this network and not on the internet | The records exist only on the person's own DNS server | [Names that work only inside a network](dns-and-tls.md#names-that-work-only-inside-a-network) |
| Projects do not resolve, and the dashboard does | There is no wildcard record | Add `*.docs.example.net` |
| `tlsv1 alert internal error`, or "secure connection failed" | DocUp has no certificate for that name | [Import it](dns-and-tls.md#import-it-now-and-at-every-renewal). Import every name, the wildcard included |
| The connection times out | A firewall, at the host or at the hosting provider | Ask the person to open ports 80 and 443 |
| Every page redirects to itself, or `308` behind a proxy | DocUp does not trust the proxy's address | Set `DOCUP_TRUSTED_PROXIES`, and check that the proxy sends `X-Forwarded-Proto: https` |
| `404` on the dashboard's hostname | The request arrives with another `Host` | Compare it with `DOCUP_APP_HOST`. Have the proxy keep the `Host` header |
| The dashboard redirects to another sign-in page, such as one at `cloudflareaccess.com` | A gateway asks people to sign in first | That is right for people. For programs, read [When a gateway asks people to sign in](dns-and-tls.md#when-a-gateway-asks-people-to-sign-in) |
| An AI assistant cannot connect, or no page to allow it ever opens | A gateway stopped it, or assistants are off | [Check it from outside](operate.md#check-it-from-outside): the code says which |
| An AI assistant's sign-in stops at "This sign-in link is not valid (invalid_client)" | DocUp could not fetch the assistant's description of itself, or does not accept it | Read the reason from the log: `docker compose logs app \| grep "description was refused"` gives a `reason` such as `unreachable` or `not_public`. "Why a description was refused" in `docs/operator/docs/agents.md`, in the checkout, says what each means. For `unreachable`, check that the server can reach the internet; for `not_public`, [upgrade](operate.md#upgrade). If it still happens, an administrator can register the assistant: "Register an application that cannot identify itself", in the same page |
| An AI assistant's search says that search is busy | As many searches were running as `DOCUP_SEARCH_CONCURRENCY` allows, 8 unless it is set. It does not mean that nothing was found | Search again in a few seconds. If it happens often, show the person "How many searches run at once" in `docs/operator/docs/search.md`, in the checkout. A higher number needs more memory for MySQL, so they decide |
| An AI assistant gets pages with no lists, tables or commands, `get_outline` says "No pages.", or a question finds nothing although its main words do | A fault in earlier builds of DocUp | [Upgrade](operate.md#upgrade). DocUp then reads every site again within the hour. To do it at once, run `docker compose exec app php artisan docup:search-index` |
| Links in emails go to another address | `APP_URL` is set to something else | Leave `APP_URL` empty, then `docker compose up -d` |

## A document is not there

| Symptom | Cause | Fix |
|---|---|---|
| `404` for a project that exists, to everybody | Its version is still `restricted`, as a new one is | Set the visibility of the version as well as the project: [Create the project](publish.md#2-create-the-project) |
| `404` for a private project, to somebody invited to it | They are not signed in on the documentation's address | Give them [the link that signs them in](publish.md#4-check-it) |
| `404` at the project's own address, and `/en/latest/` works | The project has no default version | `PUT /api/v3/projects/<project>/versions/<version>/default` |
| An upload is refused with `contract.missing_html_index` or another `contract.` code | The archive's layout | It needs `html/index.html`. The rules are in `docs/author/docs/uploads.md` in the checkout |
| `401` from the API | The token is missing, expired or mistyped | Create a new one |
| `429` with `rate_limited` from the API, after `401`s | More than 30 requests a minute from this address had a missing or wrong token, so the address is held for the rest of the minute | Stop retrying. Fix the token first, then wait the `Retry-After` seconds |
| `403` from the API | The token lacks a capability | The error names it. Create a token that has it |
| `403` when inviting somebody with a token | The token can invite, and cannot give that role | The error names the capability. Create a token that has it, or invite with the role `org_member` |
| `413` from an address that is not an upload | A request body can be 1 MB. Only archives, theme files and webhooks can be larger | Send less in one request |
| `503` with "maximum request handling time exceeded" | Every PHP thread was busy for ten seconds | Look for what is slow in `docker compose logs app`. If the server has memory to spare, tell the person: a higher `DOCUP_EDGE_MAX_THREADS` in `.env` (64 unless set) runs more at once |
| `docup:backup` ends with `Allowed memory size of … bytes exhausted` | A fault in releases up to 0.0.1, once a table holds more than about 100 MB | [Upgrade](operate.md#upgrade), then make a backup. Tell the person that there has been none since it began |
| One person gets no notification emails and others do | The mail server refused their address once, and DocUp stopped sending to it | `docker compose exec app php artisan docup:notifications:bounces` shows what the server said. If the person says the address works, add `--clear=` and the address |
| `503` with `search.busy` from search, or the search box says search is busy | The default engine is already running as many searches as `DOCUP_SEARCH_CONCURRENCY` allows (8 unless set) | Wait the `Retry-After` seconds and ask again. If `docup_search_busy_total` on `/metrics` keeps rising, or `docker compose logs app` shows `Searches are being answered busy` every minute, tell the person. Raising the setting costs MySQL memory, about 0.7 KB for each section a search matches, so they decide. `docs/operator/docs/search.md` in the checkout has the arithmetic. Then set it in `.env` and `docker compose up -d` |
| A search does not find a page that was just published, or finds nothing at all after a change of search engine | The page is indexed after the publish, usually within a minute, and later if a build is running. A new engine starts empty | Run `docker compose exec app php artisan docup:search-index`. It names any project it could not index, and why |

## A command refuses

| Symptom | Cause | Fix |
|---|---|---|
| A setting you changed has no effect | The containers were restarted rather than recreated | `docker compose up -d` |
| `docup:upgrade` or `docup:restore` says the account cannot change the database | It ran as DocUp's own account, which must not be able to | Run it as the database's owner: [Upgrade](operate.md#upgrade) |
| `docup:doctor` says the audit log can be changed | The append-only step has not run | [Step 6 of Install DocUp](install.md#6-prepare-the-database) |
| `docup:doctor` cannot read a certificate, and a browser can | The server cannot reach its own public address | It is a warning, but no expiry email is sent until it can. Note the date for the person |

## Ask for help

If none of this fits, collect the output of `docup:doctor`, the last 50 lines of `docker compose logs app`, and the release's tag. 🛑 Remove hostnames, email addresses and tokens. Then offer the person a draft for <https://github.com/DocUpHQ/DocUp/issues>. Do not post it for them. A security problem goes to the address in `SECURITY.md` and never into an issue.
