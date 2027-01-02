# Let AI agents read your documentation

Let people's AI assistants search and read your documentation, each limited to
what the person using it may read. This page is for the operator who turns it
on and for the administrators who decide what agents may reach.

ChatGPT and Claude have been tested with DocUp. To connect your own assistant,
see [Connect an AI application](agents-connect.md). Before you turn this on for
private documentation, read
[What an AI agent can do with what it reads](agents-security.md).

## How it works

DocUp has an **MCP server**. MCP, the Model Context Protocol, is how AI
applications connect to other systems. Each organisation has its own address
for agents, which looks like this:

```text
https://docs-admin.example.com/mcp/acme
```

An agent connected there can search, read a page, and list projects, versions
and menus. It cannot change anything: there is no tool that writes.

Access is off until three people have each said yes:

| Who | Decides | Default |
|---|---|---|
| Operator | Whether agents can connect to this installation | Off |
| Organisation administrator | Which projects agents may read, and which applications may connect | Off, and only applications you approve |
| The reader | Whether this application may read as them | Asked every time they connect one |

A project's own access rules still apply after all three. **Turning agents on
never lets anyone read more than they could before.**

## Turn it on for the installation

You need to be an installation owner. The dashboard must be served over
`https`, because AI applications refuse to sign in anywhere else.

1. In the dashboard, open **AI agent access**.
2. Select **Let AI agents connect**.
3. Leave **Let agents read public pages without signing in** off, unless you
   want anyone's agent to read public pages. It is slower to notice misuse when
   nobody signs in.
4. Select **Save**.
5. Check the result with `docup:doctor`:

    ```bash
    docker compose exec app php artisan docup:doctor
    ```

    It reports whether agents can connect, and whether they can sign in at the
    dashboard's address.

To do the same from the command line:

```bash
docker compose exec app php artisan docup:mcp --enabled=on
```

`DOCUP_MCP_ENABLED` sets the starting value on a new installation. Once
somebody saves the page or runs the command, that choice is used instead.

### Behind a proxy or a tunnel

AI applications call five addresses themselves, all on the dashboard's domain:

| Address | What an application does there |
|---|---|
| `/mcp/*` | Searches and reads |
| `/oauth/token` | Gets and renews its access |
| `/oauth/revoke` | Ends its access |
| `/.well-known/oauth-authorization-server` | Finds out how to sign in |
| `/.well-known/oauth-protected-resource/*` | Finds out which address its access is for |

A proxy in front of DocUp needs the settings in
[A proxy, load balancer or tunnel in front](tls.md#a-proxy-load-balancer-or-tunnel-in-front).
For agents, check two more things:

- **It passes the `Authorization` header on.** Without it, every request looks
  as though nobody signed in.
- **It does not ask these addresses for a browser check or a second sign-in.**
  An AI application cannot answer one. The person still signs in to DocUp in
  their own browser.

If a gateway such as Cloudflare Access asks people to sign in before they reach
the dashboard, let those five addresses past it, and nothing else. In
Cloudflare Access:

1. Under **Zero Trust** > **Access controls** > **Applications**, edit the
   application that covers the dashboard.
2. Go to **Destinations**. Under **Public path overrides**, select **Manage
   public paths**.
3. Enter each of the five addresses as it is written above, with its star if
   it has one, and select **Add path pattern** after each.
4. Select **Apply**, then **Save** on the application. Nothing changes until
   you save.

The rest of the dashboard stays behind the gateway, and that includes the page
where a reader signs in. So a reader who cannot get past the gateway cannot
connect an application.

🛑 Anybody on the internet can then reach the five addresses. DocUp's own checks
protect them: without signing in, nobody can read anything there unless you
turned on **Let agents read public pages without signing in**.

To test it from outside your network, open the last address in a private
browser window, with your own domain and short name. It is a short JSON
document. If you see a sign-in page instead, a gateway is still in the way.
`docup:doctor` cannot detect that:

```text
https://docs-admin.example.com/.well-known/oauth-protected-resource/mcp/acme
```

### If a web page needs to connect

AI applications do not need this. A web page that calls DocUp from a visitor's
browser does. Add its address, such as `https://app.example.com`, to **Web
origins that may call the endpoint**, one to a line. Requests from any other
web page are refused, so that a site somebody visits cannot use an agent's
connection.

## Choose what agents may read

You need to be an administrator of the organisation.

1. Open the organisation, then **AI agents**.
2. Under **Agent access**, choose which projects agents may read:

    - **None: agents cannot connect** is the default.
    - **Only projects marked “exposed”** lets agents read the projects you
      name, one by one.
    - **Every project not marked “hidden”** includes each project you add
      later.

3. Select **Save**. The page then shows the **Connection address** to give to
   your readers.
4. To expose or hide one project, open that project's **AI agents** page and
   choose under **Agent access**.

If you hold private documentation, start with **Only projects marked
“exposed”**. A new project then stays out of reach until somebody chooses
otherwise.

From the command line, this exposes one project of the organisation `acme`:

```bash
docker compose exec app php artisan docup:agents acme --access=opt_in --as=admin@example.com
docker compose exec app php artisan docup:agents acme --project=handbook --exposure=exposed --as=admin@example.com
```

## Choose which applications may connect

An application sends what it reads to its own service. So this setting decides
where your documentation can go.

By default, **People may connect** is set to **Only applications you approve**.
When a reader connects a new application, they are told to wait, and your
organisation's administrators are notified.

To decide:

1. On the organisation's **AI agents** page, find **Applications people have
   asked for**.
2. Check the application's address, not only its name. An application chooses
   its own name, but its address is where its description was fetched from.
3. Select **Approve** or **Refuse**.

Everyone in the organisation can then connect an application you approved, and
each of them is still asked to agree. Refusing one also ends any connections it
had.

### Register an application that cannot identify itself

Most applications identify themselves with a web address, and need nothing
from you. For one that cannot, such as an agent you wrote, use **Register an
application** on the same page. Give it a name and each address it may return
to. DocUp shows its client ID, and its secret if it has one. The secret is
shown once.

DocUp does not let applications register themselves.

### Let your identity provider connect applications

If your identity provider supports it, it can connect applications for people,
under your company's own policy.
[Let your identity provider connect AI applications](oidc.md#let-your-identity-provider-connect-ai-applications)
explains what it needs and how to turn it on.

### Set how long a connection lasts

**Days before someone must connect again** is 30, and can be from 1 to 90.
A shorter time limits how long a forgotten connection keeps working.

## Connect a machine with a reader token

An agent with no person behind it, such as a scheduled job, uses a
[reader token](providers.md#a-reader-token). When you issue one, select **AI
agents may use this token**. The token reaches one project, limited to the
versions and paths you give it. Tokens you issued earlier cannot be used by
agents.

A project whose readers sign in only through that project's own binding can be
reached by agents only this way.

!!! note "Which sign-in methods people can use"
    People connect an agent with their DocUp account, or through an identity
    provider that serves the whole organisation. The operator adds one from
    the command line:
    [For a whole organisation](oidc.md#for-a-whole-organisation).

## See what agents do

- **Connected now**, on the organisation's **AI agents** page, lists every
  connection, the person it reads as and when it was last used.
- **See how much they read** opens the usage page: requests, results and data
  sent, by application, person, project and day. It never shows what anyone
  asked.
- **AI agents' searches**, on a project's
  [Analytics](analytics.md#what-ai-agents-searched-for-is-listed-apart) page,
  shows what agents looked for, once enough different people have asked.
- **The audit log** records each connection, approval, refusal, disconnection
  and change of setting. It does not record each request.
- **`/metrics`** counts requests by tool and outcome. See
  [Monitoring](monitoring.md).

Each person may make 120 requests a minute, and each application 1,200 across
an organisation. The operator can change these limits with `docup:limits`.

## Stop access

Each of these takes effect at the agent's next request:

| To stop | Do this |
|---|---|
| One connection | **Disconnect**, under **Connected now** |
| One application, for your organisation | **Refuse**, under **Applications people have asked for** |
| One application, everywhere | **Block**, on the operator's **AI agent access** page |
| One project | **Hidden from agents**, on the project's **AI agents** page |
| Your organisation | **None: agents cannot connect** |
| The whole installation | Clear **Let AI agents connect** |

Removing somebody from the organisation also stops their agents.

🛑 **Stopping access does not call back what was already read.** DocUp cannot
delete it from the application's service.

## When an agent cannot connect

| What you see | Likely cause |
|---|---|
| The address answers "not found" | Agents are off for the installation or the organisation, or the organisation's name in the address is wrong. All three look the same on purpose. |
| **Waiting for approval** | An administrator has not approved the application yet. |
| **This application is not allowed** | An administrator refused it, or an operator blocked it. |
| **This sign-in link is not valid (invalid_client)** | DocUp could not fetch the description at the application's address, or does not accept what it says. The application log says which, in a warning beginning `An AI application's description was refused`. See [Why a description was refused](#why-a-description-was-refused). |
| It connects but finds nothing | No project is exposed, or this person may read none of the exposed ones. |
| It says search covers too many projects | One search covers up to 25 projects. Ask it to name a project. |
| Every application fails to sign in | Something in front of DocUp is in the way. See [Behind a proxy or a tunnel](#behind-a-proxy-or-a-tunnel). |
| A search takes several seconds | It asked for a word that is on nearly every page. [Monitoring](monitoring.md#performance-as-measured) has the measured times. |
| It says search is busy | As many searches were running as DocUp allows at once. The same question works a few seconds later. If it happens often, see [How many searches run at once](search.md#how-many-searches-run-at-once). |
| "Too many requests" | A limit was reached. `docup:limits` shows them. |

To see what an agent would be told about one page, use the
[policy simulator](access.md): it shows the answer for a reader and for that
reader's agent.

### Why a description was refused

The person sees the same page for every reason, so the page tells nobody what
your server can reach. The reason is in the application log instead, as a
warning beginning `An AI application's description was refused`. It carries
the application's host name and one of these reasons:

| Reason | What it means | What to do |
|---|---|---|
| `unreachable` | DocUp could not fetch the description. `egress` says why, for example a private address or a failed connection. | Check that the server can reach the internet on port 443. |
| `internal_destination` | The host is one you allowed DocUp to reach on your private network, in `deploy/internal-destinations.conf`. Those are never a place for an application. | Nothing: an application's description must be on the public internet. |
| `not_ok` | The address answered with something other than 200, given in `status`. A redirect is never followed. | The application's publisher must fix it. [Register the application](#register-an-application-that-cannot-identify-itself) meanwhile. |
| `too_large` | The description is over 5 KiB. | As for `not_ok`. |
| `not_json` | The answer was not a JSON object. | As for `not_ok`. |
| `client_id_mismatch` | The description names another address as its own. | As for `not_ok`. |
| `not_public` | The application can only sign in with a secret or a signed key, which DocUp does not offer. | Update DocUp. If it still happens, [register the application](#register-an-application-that-cannot-identify-itself). |
| `redirects_refused` | A return address is missing, not `https`, or not an address. | As for `not_ok`. |

The log never holds the application's address or anything from its
description, because a stranger wrote both. Anybody can cause a refusal
without signing in, so each reason is logged at most once a minute.

## Next steps

- [What an AI agent can do with what it reads](agents-security.md): the risks
  that remain, and how to limit them.
- [Connect an AI application](agents-connect.md): the page to send your
  readers.
- [Redirects, 404 pages and crawlers](redirects.md#files-for-crawlers-and-agents):
  how to ask AI crawlers to stay away from public pages.
