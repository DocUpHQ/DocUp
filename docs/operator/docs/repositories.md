# Connect repositories

Connect your git provider to DocUp, so that a push to a repository builds and
publishes its documentation. This page covers connecting an account,
connecting a repository, and setting up the webhook that reports each push.

A public repository needs only its address. A private one needs an
**account** first: a token that lets DocUp read the repository and, where the
provider allows it, set up the webhook.

## Before you begin

- **Building must be on.** Until it is, a connected repository publishes
  nothing, and the **Repositories** page says so.
  [Install DocUp](installing.md#building-from-repositories) explains how to
  turn it on and what that allows.
- **You need the `organisation.repository.manage` capability.** An
  organisation's administrators have it. [Roles and
  capabilities](roles.md) lists who else does.
- **DocUp asks for your password again** before it saves a change on this
  page.

## What each provider supports

| Provider | Builds private repositories | Lists your repositories | Sets up the webhook |
|---|---|---|---|
| GitHub, and GitHub Enterprise Server | Yes | Yes | Yes |
| Bitbucket Cloud | Yes | Yes | Yes |
| Bitbucket Data Center | Yes | Yes | Yes |
| GitLab | Yes | No | No: you add it |
| Gitea and Forgejo | Yes | No | No: you add it |

DocUp reads every repository over HTTPS. You can paste an SSH address, such
as `git@github.com:acme/handbook.git`, and DocUp stores and uses the HTTPS
address of the same repository. DocUp does not use deploy keys or a GitHub
App: a private repository needs an account with a token.

## Make a token at your provider

Make a token that reaches only the repositories DocUp should read:

| Provider | Kind of token | What it needs |
|---|---|---|
| GitHub | Fine-grained personal access token | *Contents: read-only* and *Webhooks: read and write* |
| Bitbucket Cloud | API token, or an access token for one repository, project or workspace | `read:repository:bitbucket`, `read:workspace:bitbucket`, `read:webhook:bitbucket` and `write:webhook:bitbucket` |
| Bitbucket Data Center | HTTP access token | *Repository admin*. With less, DocUp can read repositories but cannot set up webhooks. |
| GitLab | Personal, project or group access token | `read_repository` |
| Gitea and Forgejo | Access token | Read access to repositories |

For comments on GitHub pull requests that link to their previews, also give
the token *Pull requests* and *Commit statuses*, both *read and write*.

Without the webhook permission, everything else still works, and DocUp shows
you how to add the webhook yourself.

DocUp encrypts the token and never shows it again. It sends the token only to
the server you named, and records each use in the audit log as
`credential.opened`. A build started by a pull request, or from a fork, never
gets the token.

A pull request's preview is built from the commit the pull request names, and
DocUp fetches it through the ref the provider keeps the pull request under:

| Provider | Ref |
|---|---|
| GitHub, Gitea and Forgejo | `refs/pull/<number>/head` |
| GitLab | `refs/merge-requests/<number>/head` |
| Bitbucket Data Center | `refs/pull-requests/<number>/from` |

Bitbucket Cloud keeps no such ref, so there DocUp uses the pull request's
branch.

DocUp reports each preview on the pull request as a status check called
`docup/preview`. When one pull request is previewed in more than one project,
because several projects use the repository, each project's check is called
`docup/preview/<project>` instead, so one cannot overwrite another.

### When a preview closes

A pull request's preview stops being served when the pull request is closed or
merged. DocUp also closes it in two cases where no closing message can arrive:

- **No delivery for 30 days.** If DocUp was down when a pull request closed,
  the provider does not send the message again. `docup:previews:purge` closes
  any open preview that has heard nothing for `DOCUP_PREVIEW_IDLE_DAYS` days, 30
  by default. A later push to a pull request that is still open opens its
  preview again.
- **The repository is disconnected.** Its open previews close at once.

A closed preview's files are deleted `DOCUP_PREVIEW_ARTIFACT_DAYS` days later,
7 by default. Previews do not count towards `DOCUP_QUOTA_VERSIONS_PER_PROJECT`.

### Pull requests from forks

🛑 **By default, a pull request from a fork is not built, and gets no
preview.** Anybody can open one on a public repository, and building it runs a
stranger's commands on your build host. DocUp refuses the build with
`rejected.fork_builds_disabled`, and the pull request's status check shows that
the preview failed. To preview such a change without turning anything on, push
it to a branch of your own repository and open a pull request from there.

To build them for one project:

1. Open the project's **Overview** page.
2. Under **Pull requests from forks**, select **Build pull requests from forks**.
3. Select **Save**.

The page says **Pull requests from forks are built.** Through the API, send
`fork_builds_enabled` to `PATCH /api/v3/projects/{project}`. Either way you
need to be able to change the project's settings, and the audit log records
the change as `project.updated`, with the value it was turned to.

A fork's build still gets no token, no variables and no secrets. It reaches
only the servers in `deploy/egress-allowlist.conf`, even where your other
builds may reach more. What it can do is use your build host's time, reach
those servers, and show its own pages in the preview.

## Connect an account

1. In the dashboard's sidebar, select **Repositories**.
2. Under **Accounts**, enter a **Name** for the account, and choose its
   **Provider**.
3. For a provider you run yourself, enter its **Server**, such as
   `git.example.org`.
4. Paste the token into **Access token**. Enter a **Username** too if your
   provider needs one.
5. Select **Connect the account**.

The page shows **The account is connected.**

## Connect a repository

To pick a repository that an account can reach:

1. Beside the account, select **Choose a repository**.
2. For Bitbucket Cloud, choose a workspace under **Organisation or
   workspace**, then select **Show**. Bitbucket Cloud lists one workspace at a
   time. If the token cannot list workspaces, type the workspace's name.
3. Beside the repository, select **Connect**.

To connect a repository by its address instead, use **Connect a repository by
its address**. Enter the repository's **Address**, and choose an **Account**,
or **None: the repository is public**. This is the only way to connect a
GitLab, Gitea or Forgejo repository.

When you connect a repository, DocUp sets up its webhook if the token allows
it. **Connected repositories** then shows the webhook's state:

| State | What it means |
|---|---|
| **Set up** | A push starts a build. |
| **Has to be added by hand** | DocUp has no token that can do it, or cannot do it for this provider. |
| **Could not be set up** | The provider refused or did not answer. Select **Set up the webhook** to try again. |
| **Not set up** | Nobody has tried yet. |

If DocUp answers `source.address_reused`, the repository DocUp knows was
deleted at the provider and a new one made with the same name. Disconnect the
old repository first, which needs its components to stop reading from it,
then connect the new one. A repository that was renamed or moved answers its
old address with a redirect, which DocUp does not follow: its builds fail with
`source.remote_redirected` until you connect it again at its new address.

In every state but **Set up**, DocUp checks the repository for changes every
15 minutes instead, so a push is still built, only later.
`DOCUP_POLL_INTERVAL_MINUTES` sets the interval. A repository whose webhook is
set up is checked once, so that DocUp learns which branches and tags it already
has, and then once a day, in case the webhook leaves an event out.

## Fetch git submodules

DocUp checks out a repository's git submodules only if you turn them on for
that repository, and only one level deep. Turn them on when you connect it
through the API, with a token that may connect repositories:

```bash
curl -s -X POST https://docs-admin.example.com/api/v3/repositories \
  -H "Authorization: Bearer $DOCUP_TOKEN" -H "Content-Type: application/json" \
  -d '{"url": "https://github.com/acme/handbook", "submodules_enabled": true}'
```

Replace `docs-admin.example.com` with your dashboard's hostname. Every
submodule is then checked out, unless the repository's configuration file
names some with `submodules.include` or leaves some out with
`submodules.exclude`.

- 🛑 The repository's token is sent only to the repository's own host. A
  private submodule on another host cannot be fetched.
- A submodule's host must be on the build network's allowlist,
  `DOCUP_EGRESS_ALLOWLIST`, as the repository's is.
- A configuration that asks for submodules when they are not turned on stops
  the build with `config.submodules_not_enabled`, and `recursive: true` stops
  it with `config.submodules_recursive`. DocUp never builds a site without
  submodules it was asked for and says nothing.

## Add the webhook by hand

1. In the repository's row, select **Set up the webhook**.
2. In the repository's settings at your provider, add a webhook with the
   **Address**, **Content type**, **Events** and **Secret** that DocUp shows.
   Tick every event DocUp names. On GitLab that is **Push events**, **Tag push
   events** and **Merge request events**; without tag push events, a new tag
   becomes a version only at the next daily check.
3. On GitLab 19.1 and later, choose a **signing token** instead of the secret
   token, and paste it into **GitLab signing token** on DocUp's steps. Each
   delivery is then signed. [Webhooks](webhooks.md#gitlab-use-the-signing-token)
   says why.

🛑 DocUp shows the secret once. If you lose it, select **Make a new secret**.
The old secret stops working at once, so enter the new one at your provider
straight away.

The webhook's state changes to **Set up** when the first push arrives through
it.

Your provider must be able to reach DocUp over HTTPS. A provider on the
internet cannot deliver to an installation that only your own network can
reach, so there DocUp's 15-minute check does the work instead.

## Branches and tags become versions

Each branch and tag of a connected repository becomes a version of every project
that uses the repository. `stable` moves to the highest tag, and `latest`
follows the default branch. In a project made from several repositories,
`latest` follows the one at the root of the site.

- **When you push to a branch**, DocUp updates that branch's version and leaves
  the others as they are.
- **In a project made from several repositories**, a push builds only the
  component that comes from that repository. The rest of the site stays as it
  is. A second repository may call its branch something else, `master` where the
  first has `main`: the default version of your project then follows that
  repository's own default branch, and a mount that names a branch follows that
  one. A version that has never been published builds all of its components,
  because a site is published whole.
- **When you delete a branch or tag at your provider**, DocUp hides its version:
  it leaves the version menu, the sitemap and search, and its pages stay at their
  addresses. If the branch comes back, the version is listed again, unless you
  hid it yourself. If the project uses another repository that has a branch or
  tag of the same name, nothing is hidden.
- **When you delete a version in DocUp**, it stays deleted, even while its
  branch or tag is still in the repository. To publish that branch again, delete
  it at your provider, wait until DocUp has seen that it is gone, and push it
  again.

🛑 The address of a deleted version is never given to another version, because
readers' links and bookmarks still point at it. If you try to use it, DocUp
answers `version.slug_taken`. Only the branch or tag that had the address can
have it back.

### Act on new and lost branches

An automation rule does something each time a branch or tag appears or goes. You
manage rules through the API, at
`/api/v3/projects/{project}/automation-rules`:

```bash
curl -s -X POST https://docup.example.com/api/v3/projects/handbook/automation-rules \
  -H "Authorization: Bearer $DOCUP_TOKEN" -H 'Content-Type: application/json' \
  -d '{"label":"Build releases","trigger":"version_created","ref_kind":"tag","ref_pattern":"^v","action":"build","position":1}'
```

A token needs `project.update` to write a rule, and for these actions it also
needs what the action needs when you take it by hand:

| Action | Also needs |
|---|---|
| `make_public`, `make_private` | `project.visibility.update` |
| `build` | `project.version.publish` |

Give each rule of a project a `position` of its own. Rules are tried in that
order, and the first one that matches is the only one that acts, unless it has
`continue_matching`.

A rule can narrow what it matches by `ref_kind`, `ref_pattern`, `path_globs`
and `commit_message_pattern`. Two filters are refused with
`automation.filter_never_matches`, because nothing could ever satisfy them:
`pr_label`, since rules do not see pull requests, and `path_globs` on a
`version_disappeared` rule, since a deleted branch or tag changes no files.

## Connect your own git server

Builds can reach only the servers listed in `deploy/egress-allowlist.conf`,
which starts with the public providers. Add your server's name at the end of
that file:

```text
git.example.com
```

Then restart the proxy that enforces the list:

```bash
docker compose restart proxy
```

If the server answers HTTPS on another port, give the port in the file, such
as `git.example.com:8443`, and in the repository's address, such as
`https://git.example.com:8443/docs/handbook`. DocUp looks for the server's API
on the standard port only, so on another port, connect repositories by their
address and add webhooks by hand.

A build never connects to a private network address, whatever the file says.

## Remove an account

DocUp does not remove an account that a repository still uses. Give the
repository another account first, by connecting its address again with the new
account.

Removing an account deletes its token from DocUp. It does not revoke the token
at your provider, so revoke it there as well.

## Connect from a script

The same tasks work through the API, with a DocUp token that has
`organisation.repository.manage`:

```bash
curl -s -X POST https://docup.example.com/api/v3/repository-credentials \
  -H "Authorization: Bearer $DOCUP_TOKEN" -H 'Content-Type: application/json' \
  -d '{"provider":"github","name":"Docs","token":"'"$PROVIDER_TOKEN"'"}'
```

| Request | What it does |
|---|---|
| `GET /api/v3/repository-credentials` | Lists the accounts, without their tokens. |
| `GET /api/v3/repository-credentials/{credential}/owners` | Lists the organisations or workspaces an account reaches. |
| `GET /api/v3/repository-credentials/{credential}/repositories?owner=` | Lists an account's repositories, a page at a time. |
| `POST /api/v3/repositories` with `url` and `credential_id` | Connects a repository, and sets up its webhook where it can. |
| `POST /api/v3/repositories/{repository}/webhook` | Sets up the webhook, or answers with the steps to add it by hand. |

`/api/v3/openapi.json`, on the dashboard host, lists every path, the
capability each needs, and each response. It does not yet describe request
bodies or query parameters.

## Next steps

- [Composition modes](composition.md): build one site from several
  repositories.
- [Webhooks](webhooks.md): send DocUp's own events to your systems.
- [Publish your first project](first-project.md#build-from-a-repository-instead):
  attach a connected repository to a project.
