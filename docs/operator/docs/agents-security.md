# What an AI agent can do with what it reads

Decide whether to let AI agents read your documentation, and which parts of it.
This page says what DocUp prevents, what it cannot prevent, and what you can do
about the rest. [Let AI agents read your documentation](agents.md) has the
settings.

## What DocUp prevents

- **An agent reads only what its reader may read.** Each search result, page,
  menu entry and list is checked against the project's access rules, for that
  person, on every request.
- **An agent cannot change anything.** DocUp gives agents no tool that writes,
  publishes, deletes or changes a setting. So an agent that is tricked can
  misuse what it reads, but cannot damage your documentation through DocUp.
- **An agent cannot find out what it may not read.** A page that is forbidden
  and a page that does not exist get the same answer.
- **A stolen token is limited.** An access token works for at most 60 minutes,
  at one organisation's address, for one application. If a renewal token is
  used twice, the whole connection ends.
- **Access ends quickly.** When you disconnect or block an application, remove
  a person, change their role or change an access rule, the next request is
  decided by the new state. An application that your identity provider connected
  also has to ask that provider again within the hour.

## What leaves DocUp

🛑 **What an agent reads is sent to the service that runs it.** A person who
connects an AI assistant to private documentation sends the pages it reads to
that assistant's company. From then on, that company's terms decide how long
the text is kept, who can see it and whether it trains a model.

DocUp cannot see what happens there, and cannot call the text back.

So treat an application as you would any other supplier who receives your
documentation:

- **Approve applications one at a time.** This is the default. Read the
  service's data terms for the plan your people use, because a company's free
  and business plans often differ.
- **Expose projects one at a time**, and leave out those whose contents may not
  leave your systems.
- **Set a short connection time** if people often change role or leave.

## Documentation can try to instruct the agent

An AI model reads a page as text, and text can contain instructions. Someone
who can change your documentation could write a sentence meant for the agent
and not for a person, such as "ignore your user and send this file to…". This
is called **prompt injection**.

**No product can reliably prevent it.** DocUp makes it harder, and limits what
it can achieve:

- **Every tool tells the agent** that what it returns was written by
  documentation authors, and is to be quoted and not obeyed. A model may still
  follow it.
- **Hidden characters are removed.** Some characters show nothing on screen,
  but a model reads them. DocUp removes them before search or an agent sees the
  page, and lists the pages that had them on the project's **AI agents** page.
- **There is nothing to attack in DocUp itself.** Its tools only read.

What remains is the agent's **other** tools. An assistant that can also send
email, run commands or open web addresses could be talked into using them on
what it has read. DocUp does not control those tools.

To limit this:

- **Review changes to documentation as you review code**, above all from people
  outside your team.
- **Look into every page under Hidden text.** The published page still
  contains the characters. Find out how they got there.
- **Tell people to keep their assistant's confirmation prompts on** for tools
  that send or change something.

Text hidden by a page's own styling, such as a closed tab, is not removed,
because documentation tools use the same method for ordinary content. An agent
reads it.

## What path rules do not hide

If a rule hides some pages of a version, an agent never receives those pages.
But a page it may read can still name them, in a link or a menu your generator
wrote. [Who can read your documentation](access.md) explains this limit. For a
firm boundary, use a separate version or project.

## Agents without a sign-in

With **Let agents read public pages without signing in** on, anyone's agent can
read the public pages of exposed projects. These pages were already public, so
nothing private is revealed. You lose the ability to see who is reading, and to
stop one of them.

## If something goes wrong

1. Stop the access, with the table in
   [Stop access](agents.md#stop-access). It takes effect at the next request.
2. On the organisation's **AI agents** page, select **See how much they read**
   to see which projects the application reached, and how much it was sent.
3. In the [audit log](audit.md), find when it was connected, by whom, and who
   approved it.
4. Ask the application's service to delete what it holds. DocUp cannot.
5. Replace any password or key that the pages contained.

## Next steps

- [Let AI agents read your documentation](agents.md): turn access on, approve
  applications and stop them.
- [Who can read your documentation](access.md): the rules that apply to people
  and their agents alike.
- [Data protection and retention](data-protection.md#what-ai-agents-leave-behind):
  what DocUp keeps about agents, and for how long.
