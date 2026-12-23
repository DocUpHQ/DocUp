# Check your access rules

Test your access rules before you rely on them, and find out when they change.
This page covers the policy simulator, which answers "what would this reader get
on this address?", the nightly policy linter, which reports when an edit changed
what a rule can do, and multi-factor sign-in for the people who run DocUp.

You can set access up carefully and still be wrong about it. The first rule
that matches decides, four settings carry an access level, and a rule points at
a sign-in method stored somewhere else. So a policy that reads as a restriction
can admit anybody, and a rule written last March can stop working because of a
rule someone else wrote this week.

Neither tool is a second opinion. The simulator asks the same decision a real
request asks, and the linter reads the rules the same way. A tool that agreed
with DocUp most of the time would be worse than none, because you would believe
it.

## Test a rule with the policy simulator

1. Open the project in the dashboard, and select **Policy simulator**.
2. Enter the **Host** and the **Path** of the page to test.
3. Under **Identity**, choose **Anonymous (nobody)**, **A documentation reader**
   or **A dashboard member**. For a reader or a member, choose **Who**.
4. If an IP allowlist matters, enter a **From address (optional)**.
5. Choose the **Surface**: the pages, a download, search or the reader chrome.
6. Select **Simulate**.

Run it as **Anonymous (nobody)** first, on every project you believe is private.
That catches the mistake that matters most.

The result gives the verdict, the rule that decided, the sign-in method that
met it, and how DocUp understood the address:

```text
Allowed
allow:allowed;rule=1;by=binding;binding=Acme employees

Rule                 rule 1 — employees read the handbook (allow)
Satisfied by         binding — binding "Acme employees"
Reason               allowed
Level                required restricted, established restricted
Resolved to          handbook · en/v1
Policy saw path      guide/index.html
Routed by            version.explicit
```

### Read the path line first

**Policy saw path** catches most mistakes. A reader asks for
`/en/v1/guide/index.html`, but rules are written from where the component is
mounted, so the policy saw `guide/index.html`. A rule written as `/en/v1/guide`
matches nothing, silently, and the section you meant to protect falls to
whatever rule comes next.

**Routed by** names the routing rule that chose the version and language. If the
simulator reports a version you did not expect, the problem is in the project's
versioning scheme, not in your policy.

### What an AI agent would get

**As an agent** answers for an AI agent acting as the same identity through
DocUp's MCP server. It checks agent exposure first, then gives the reader's own
verdict, unchanged:

| Shown | Meaning |
|---|---|
| No agent can ask | The installation has MCP turned off. |
| No agent can act as this identity | A dashboard member is never an agent's identity. Anonymous agents also need the installation's anonymous switch. |
| Not found: not exposed to agents | The organisation's **AI agents** setting, or the project's, keeps agents out. The organisation and project values are shown. |
| Allowed, as for the reader | The project is exposed, and the reader may read the page. |
| Not found, as the reader is refused | Exposure is on, and the reader is refused. Exposure never widens what a reader may read. |

An agent is told "not found" for anything it may not read, never "forbidden",
so it cannot tell a hidden project from one that does not exist.

### What the simulator can and cannot pretend to be

You can simulate:

- **Anonymous**: nobody.
- **A documentation reader**: a real reader your identity provider has vouched
  for, listed by name, with the groups they hold now.
- **A dashboard member**: someone with a role in this organisation, or in the
  whole installation.

The simulator answers about the project you opened it from, and no other. An
address that belongs to another project gets the same answer as one that nobody
uses: it did not resolve.

An address sits beside the identity, not inside it, because being on a network
does not make someone anybody.

You **cannot** simulate someone holding a share link or a reader token, and the
simulator says so rather than guess:

> A rule matching this URL depends on **bearer**, which no simulation can
> establish: those credentials are stored hashed, so there is nothing to
> present. A reader holding one may get a different answer.

That message matters as much as the verdict. Without it, two identical refusals
could mean opposite things: "your policy refuses this reader", or "this reader
was never who that rule is for".

### Results that surprise people

- **"This URL resolves to nothing to authorise."** This is not a refusal. The
  address reached no published version, so the policy was never asked. Check
  the version, the language and the mount, not the policy.
- **A member refused by your own identity-provider rule.** The most common
  surprise. A rule that requires your identity provider on a version matches
  **everybody**, so it decides. Your own staff, signed in to the dashboard with
  a `members` role, did not sign in through that provider, so the rule written
  to keep strangers out refuses them too. The simulator names the rule.
- **A shadow rule that would have matched.** Shown below the answer. It is
  recorded and not enforced: it shows what the policy would do if you enforced
  the rule, which is the cheapest way to test a change.

### What the simulator does not do

It creates nothing: no session, no grant, no cookie, and no entry in the
access-decision log. So it is safe to run against a live installation during an
incident. The only trace is one audit log entry saying that you asked, because
"who can read this?" is a question worth having a record of.

### Who can use it

People with the `project.policy.simulate` capability: installation owners,
security administrators and auditors, organisation administrators and auditors,
and project administrators and maintainers. Writers and readers cannot, because
answering the question lists every reader who has ever signed in to your
documentation, with their groups.

## Find rule changes with the nightly linter

`docup:policy:lint` runs every night at 03:20 UTC, with nothing to set up. It
does two things:

1. **Checks every rule again**, against things as they are now.
2. **Compares every rule with the night before**, and reports what changed, and
   in which direction.

### Why a rule that saved cleanly can stop working

When you save a rule, DocUp refuses a malformed requirement, a regular
expression in a path, a requirement that needs no identity, and a sign-in method
named as the wrong kind. Those checks stay true. What can change is what the rule
points at. Delete or disable a sign-in method, or change its type, and the rule
still matches and still decides, but nobody can meet it. Your project then
refuses every reader, and the cause is somewhere else.

| Finding | What happened | What to do |
|---|---|---|
| `binding_missing` | The rule names a sign-in method that is gone, or out of scope. | Point the rule at another, or restore it. |
| `binding_not_active` | The sign-in method exists, but is not `active`. | Finish its verification, or point the rule at another. |
| `binding_misclassified` | The sign-in method's type changed under the rule. | Rewrite the rule's condition for the new type. |
| `requirement_unsatisfiable` | No credential could meet the rule's requirement. | Usually one of the three above. |
| `unreadable` | DocUp cannot read the rule's condition, usually because the sign-in method's package was removed. The rule refuses every address it covers, so the next rule cannot decide for it. | Reinstall the package, or delete the rule and write it again. |
| `expired` | The rule's `not_after` date has passed, so it never matches again. | Delete it, or extend it. |
| `shadowed` | An earlier rule covers every address this one does. | Reorder the rules, or narrow the earlier one. |

The first four, and `expired`, make the command exit with an error, so your
monitoring sees them without anyone reading email. `shadowed` does not. A
shadowed rule is often deliberate, and a nightly job that fails on a choice you
made is one that gets switched off.

### Which way a change goes

When something changes, the project's owners get one email, and it starts with
the changes that widen access:

> **[handbook] 1 access rule now admits more readers**
>
> **More readers can now read more. Check these first:**
>
> • rule 1 (employees read the handbook): widened

A rule narrowed too far brings a complaint within the hour from someone who
cannot read their own documentation. A rule widened too far brings **nothing**,
until someone who was not supposed to finds it.

Four kinds of edit widen access, and three of them change no requirement:

- **A rule covers more**: more versions, more languages, or shorter path
  prefixes.
- **A rule asks for less**: most sharply, a sign-in condition replaced by
  `public`.
- **A shadow rule is enforced.**
- **A deny rule covers less**, which widens access by shrinking a refusal.

The last one reads backwards, and the linter reports it correctly: a deny rule
that covers more **narrows** access, because more addresses are refused.

DocUp changes a rule by deleting it and adding a new one, in the dashboard, the
API and the console alike. So the linter judges those two edits on their own:

- **An allow rule added** widens access, and **a deny rule added** narrows it.
- **A deny rule deleted** widens access, and **an allow rule deleted** narrows
  it.

A rule that cannot decide any request, because an earlier rule covers every
address it does, changes nothing by arriving or going, and is not reported.

When the direction cannot be known, such as when you point a rule at a different
identity provider, so a different group of people can read, the linter says
`changed` rather than guessing.

The email goes to the project's owners unless someone subscribes to
`policy.reachability_changed`, as [Notifications](notifications.md) describes.
The audit log records every finding, whoever is emailed.

### Moving a rule is an edit

The first rule that matches decides, so a rule's position is part of its
meaning. Swap two rules and you change which one decides, without changing
either, and the linter reports `moved` for both.

### The first night says nothing

A project's first night records where its rules stand, and reports none of it.
After that, a rule added to the project is an edit, and is reported.
Otherwise you would get one email listing every rule once, and learn to filter
the linter, whose value is the one night its email is different.

### Run it yourself

```bash
docker compose exec app php artisan docup:policy:lint --project=<project-id>
docker compose exec app php artisan docup:policy:lint --json
docker compose exec app php artisan docup:policy:lint --quiet-alerts
```

`--quiet-alerts` checks and records without emailing anyone. Use it after a
planned change: it moves the comparison point forward, so the next email is
about the next edit.

## Multi-factor authentication

You can require two-step sign-in in two places, and they work together.

**For the whole installation**, in `.env`:

```dotenv
DOCUP_MFA_REQUIRED=true
```

**For one organisation**, by its administrator, through the API. There is no
dashboard page for it. Send it to your dashboard host (`DOCUP_APP_HOST`, here
`docs-admin.example.com`): the API answers nowhere else, and a token sent to a
documentation host has been sent to the wrong place.

```bash
curl -X PATCH https://docs-admin.example.com/api/v3/organisation \
  -H "Authorization: Bearer $DOCUP_TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"mfa_required": true}'
```

The installation's setting wins: an organisation cannot opt out of what the
installation requires. Otherwise an organisation's administrator could leave
your security policy.

Both are off by default. An upgrade that turned them on would lock out every
administrator, including the one who would have to turn it off again.

### Who it applies to

Everyone with a role above `project_writer`: every installation and
organisation role, and `project_admin` and `project_maintainer`. Writers and
readers are not affected.

Organisation members are included, which surprises people. A member can create
projects, and whoever creates a project administers it, so the role can create
administrative reach however modest it looks.

The requirement follows the person's roles, not the page. Someone who
administers one organisation and only reads another is an administrator
everywhere.

### What a blocked person sees

The dashboard sends them to set up two-step sign-in, naming the role that
requires it. They are allowed in, but have not finished setting up, so DocUp
sends them to the page that fixes it rather than refusing them. The setup page,
the two-step sign-in steps, the password confirmation and signing out all keep
working while they are blocked. A script gets `403` with
`"code": "mfa_enrolment_required"` instead.

[Dashboard sign-in](authentication.md#turn-on-two-step-sign-in) has the steps.

Scanning the QR code does not finish the setup: the person must enter one code,
so that DocUp knows their app works. Recovery codes are shown **once**, when the
setup is confirmed.

## What is not here

- **Passkeys.** Not shipped. They wait for an assessment of the library they
  depend on, so the authenticator app is the only second factor.
- **A way to exempt one person.** There is none, deliberately: the requirement
  applies to a whole installation or a whole organisation. Emergency read access
  is not an exemption either: it needs a second factor itself, and opens a short
  read-only window, not a way round the requirement.
- **Simulating a share link or a reader token.** Their secrets are stored hashed,
  so the simulator reports what it cannot establish instead.

## How DocUp measures itself against a security standard

This page helps you prove that your own configuration does what you meant. How
DocUp itself measures against a published security standard is a separate
question, for a different reader.

[The ASVS 5.0.0 self-assessment](asvs.md) takes the 269 requirements DocUp uses
as its checklist, and gives each one a named test that CI runs, a compensating
control that states plainly what is not covered, or the words "not met". DocUp
claims no ASVS level: nobody independent has reviewed the assessment, and no
independent penetration test has been done. Its compensating controls are the
maintainer's own statement, not an independent review.

## Next steps

- [Who can read your documentation](access.md): the rules the simulator and the
  linter check.
- [Dashboard sign-in](authentication.md): set up two-step sign-in.
- [Notifications](notifications.md): choose who hears about rule changes.
