# Connecting repositories

DocUp can build documentation from git repositories, once you have [turned
building on](installing.md#building-from-repositories). Until then a connected
repository publishes nothing, and the page says so.

A public repository needs only its address. For a private one you first connect an **account**: a token
that lets DocUp read the repository and, where the provider allows it, set up
the webhook that tells DocUp about a push.

Both are on the **Repositories** page, which is linked from your
organisation's project list. You need the `organisation.repository.manage`
capability ([roles](roles.md)), and DocUp asks for your password again before
it saves a change.

## What works with which provider

| Provider | Builds from private repositories | Lists your repositories | Sets up the webhook |
|---|---|---|---|
| GitHub, and GitHub Enterprise Server | yes | yes | yes |
| Bitbucket Cloud | yes | yes | yes |
| Bitbucket Data Center | yes | yes | yes |
| GitLab | yes | no | no, you add it |
| Gitea, Forgejo | yes | no | no, you add it |

DocUp reads every repository over HTTPS. You can paste an SSH address
(`git@…` or `ssh://…`), and DocUp stores and uses the HTTPS address of the same
repository. A private one needs an account with a token: DocUp does not use
deploy keys or a GitHub App.

## Your own git server

Builds can reach only the servers in `deploy/egress-allowlist.conf`, which
starts with the public providers. Add yours at the end of that file, then
restart the proxy:

```text
git.example.com
```

```bash
docker compose restart proxy
```

If the server answers HTTPS on another port, give the port in the file
(`git.example.com:8443`) and in the repository's address
(`https://git.example.com:8443/docs/handbook`). DocUp looks for the server's
API on the standard port, so on another port you connect repositories by
address, and add the webhook by hand.

Builds never connect to a private network address, whatever the file says.

## The token

Make a token that reaches only the repositories DocUp should read.

| Provider | Kind of token | What it needs |
|---|---|---|
| GitHub | Fine-grained personal access token | *Contents: read-only* and *Webhooks: read and write* |
| Bitbucket Cloud | API token, or an access token for one repository, project or workspace | `read:repository:bitbucket`, `read:workspace:bitbucket`, `read:webhook:bitbucket`, `write:webhook:bitbucket` |
| Bitbucket Data Center | HTTP access token | *Repository admin*. With less, DocUp can read repositories and cannot set up webhooks |
| GitLab | Personal, project or group access token | `read_repository` |
| Gitea, Forgejo | Access token | Read access to repositories |

For preview comments on GitHub, add *Pull requests* and *Commit statuses*, both
*read and write*.

Without the webhook permission everything else still works. DocUp then shows
you how to add the webhook yourself.

DocUp encrypts the token and never shows it again. It sends the token only to
the server you named, and records each use in the audit log as
`credential.opened`. A build started by a pull request or a fork never gets it.

## Connecting a repository

Choose **Choose a repository** beside an account and pick from the list.
Bitbucket Cloud lists one workspace at a time, so choose the workspace first.
A token made for one workspace may not be allowed to list them, in which case
you type its name.

Or give the repository's address under **Connect a repository by its address**,
with an account if it is private.

DocUp sets up the webhook when you connect, if the token permits it. The page
then shows one of these:

| State | What it means |
|---|---|
| Set up | A push starts a build |
| Has to be added by hand | DocUp has no token that may do it, or does not do it for this provider |
| Could not be set up | The provider refused or did not answer. **Set up the webhook** tries again |
| Not set up | Nobody has tried yet |

In every state but the first, DocUp looks for changes on a timer instead
(`DOCUP_POLL_INTERVAL_MINUTES`, 15 by default), so a push is still built, only
later.

A webhook you added by hand changes to **Set up** when the first push arrives
through it.

## Adding the webhook by hand

**Set up the webhook** shows the address, the content type, the events and the
secret to enter at your provider. 🛑 The secret is shown once. If you lose it,
**Make a new secret** replaces it. The old one stops working at once, so enter
the new one at the provider straight away.

The provider has to be able to reach DocUp over HTTPS. A provider on the
internet cannot deliver to an installation that only your own network can see,
so leave the timer to do it there.

## Removing an account

An account that a repository still uses cannot be removed. Give the repository
another account first, by connecting the same address again with the new one.

Removing an account deletes its token from DocUp. It does not revoke the token
at the provider, so do that as well.

## From a script

```bash
curl -s -X POST https://docup.example.com/api/v3/repository-credentials \
  -H "Authorization: Bearer $DOCUP_TOKEN" -H 'Content-Type: application/json' \
  -d '{"provider":"github","name":"Docs","token":"'"$PROVIDER_TOKEN"'"}'
```

| Request | What it does |
|---|---|
| `GET /api/v3/repository-credentials` | Lists the accounts, without their tokens |
| `GET /api/v3/repository-credentials/{credential}/owners` | The organisations or workspaces an account reaches |
| `GET /api/v3/repository-credentials/{credential}/repositories?owner=` | Its repositories, a page at a time |
| `POST /api/v3/repositories` with `url` and `credential_id` | Connects one, and sets up its webhook where it can |
| `POST /api/v3/repositories/{repository}/webhook` | Sets up the webhook, or answers with the manual steps |

`/api/v3/openapi.json` describes every field.
