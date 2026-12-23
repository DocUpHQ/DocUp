# Connect an AI application

Connect your AI assistant to your organisation's documentation, so that it can
search and quote the pages you can read. This page is for readers. If you run
DocUp, see [Let AI agents read your documentation](agents.md).

## Before you start

You need three things:

- **An AI application that supports remote MCP servers.** It must be able to
  connect to a web address and sign in. One that runs only local commands
  cannot connect.
- **Your organisation's connection address.** An administrator finds it on the
  organisation's **AI agents** page. It ends in `/mcp/` and your organisation's
  short name, such as `https://docs-admin.example.com/mcp/acme`.
- **An account that can read the documentation.**

🛑 **What the application reads is sent to the company that runs it.** If the
documentation is private, check that you may share it with them.

## Connect it

1. In your AI application, add a remote MCP server or a custom connector, and
   paste the connection address. Applications name this setting differently.
2. If it asks how to sign in, choose OAuth. Leave any client ID and secret
   empty, unless your administrator gave you them.
3. Your browser opens DocUp's page **Sign in to connect an AI agent**. Sign in
   as you normally do.
4. If you see **Waiting for approval**, an administrator has to allow the
   application first. They have been asked. Reload the page once they have
   approved it, or connect again.
5. On **Allow this AI application?**, check the name and the address, and how
   long it can read for. Select **Allow** if you started this yourself.
6. Return to your application. It now lists DocUp's five tools: `search`,
   `fetch`, `list_projects`, `list_versions` and `get_outline`.

If a page asks you to allow an application and you did not start connecting
one, select **Do not allow**. Somebody may have sent you the link.

## Try it

Ask something your documentation answers, and name it as the source:

```text
Search our documentation: how do I rotate the signing key? Link to the page.
```

A good answer links to the page it came from. Open the link and check, because
an assistant can still misread a page.

## Disconnect it

1. In DocUp, open your **Account** page.
2. Under **Connected AI applications**, select **Disconnect** beside the
   application.

It stops reading at its next request. What it has already read stays with the
company that runs it, so delete it there too if you need to.

A connection also ends by itself, after 30 days unless your administrator chose
another time. Connect again to continue.

## When it does not work

| What happens | What to do |
|---|---|
| The application says the address was not found | Check it for typing mistakes. If it is right, ask your administrator whether agents are turned on. |
| It cannot find a page you can open | Ask your administrator whether that project is exposed to agents. |
| It asks you to sign in again | The connection ended, or somebody disconnected it. Connect again. |
| It says there are too many projects to search | Name the project in your question. |
| It says search is busy | Ask again in a few seconds. It does not mean that the documentation has no answer. |

## Next steps

- [What an AI agent can do with what it reads](agents-security.md): what to
  watch for when an assistant reads documentation for you.
