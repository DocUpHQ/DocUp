# Who can read your documentation

DocUp decides every request with one set of rules: a page, a PDF download, a
search and the reader chrome are all decided the same way. This page explains
the access levels, where each one is set, reader policy rules, and what a
refused reader sees. It ends with the reference material you need when a
reader is refused and you want to know why.

To let readers sign in, see [Private documentation without an identity
provider](providers.md), [Connect an OpenID Connect provider](oidc.md) or
[Connect a SAML provider](saml.md).

## Access levels

Every access setting in DocUp uses the same four levels, from the weakest to
the strongest:

| Level | Who can read |
|---|---|
| `public` | Anyone, without a credential. |
| `authenticated` | Any reader who has signed in, through any sign-in method the project offers. |
| `members` | A reader who holds a role, or is in a group, in this organisation. |
| `restricted` | Only a reader that a policy rule names, for this version or path. |

### `restricted` is more than "very private"

A reader reaches a `restricted` version only through an allow rule that
**names that version or path**. A rule that matches every version does not let
anybody into a `restricted` one, however strong their sign-in. Neither does a rule that
asks for no sign-in: `public` and an IP allowlist say nothing about who the
reader is, so a rule built only from those opens nothing above `public`. Use
`restricted` for the one area that must be granted by name. Use `members` for
"our people only".

## Where access is set

Four settings carry an access level, and the strongest of them applies:

| Setting | Where to change it |
|---|---|
| **The project's visibility** | Chosen when you create the project. To change it later, use **Change visibility** on the project's **Overview** page, or `PUT /api/v3/projects/{project}/visibility`. |
| **Each version's visibility** | The project's **Versions** page: select **⋯**, then **Change who can read it**. |
| **A domain's exposure** | A mount on one domain can narrow access for that domain. Its default, `inherit`, takes the project's level. |
| **A component's minimum access** | The least access a reader needs to see one component's pages, for projects built from several repositories. |

None of the four is worked out from another, and the strongest wins, so a
setting can only tighten what a reader gets. A domain's exposure can narrow
access and never widen it: DocUp refuses a change that would widen it when you
save it.

A version you create starts at `restricted`, whatever the project's visibility,
so nothing is public before someone has checked it. A version DocUp finds in a
repository, such as a new branch, starts at the project's own level.

🛑 **On a project that was ever private, a new branch starts at `restricted`**,
even after you make the project public. The same holds once the project has had
a private version, or a rule that keeps anybody out. Open each new version when
you have checked it: on the **Versions** page, select **⋯**, then **Change who
can read it**.

### Pages that stay locked

A component keeps its own level. An upload creates its component at the level
the project has at that moment, and the component does not follow the project
afterwards. So if you publish while a project is private, then make the project
and its version public, readers are still refused.

DocUp tells you when that happens:

- **The project's Overview page** lists each component that still refuses
  readers the project admits, with a button that opens it.
- **The API** answers `PUT /api/v3/projects/{project}/visibility` and
  `PUT /api/v3/projects/{project}/versions/{version}/visibility` with
  `locked_components`, which is empty when there are none. Each entry names the
  component, its level (`min_access`) and the level that would open it
  (`opens_to`). `PUT /api/v3/components/{component}/min-access` makes the
  change.

🛑 **Opening a component takes down every version it would open**, in every
project that shows it, until someone publishes that version again. That is
deliberate: pages nobody outside could read must not appear because of a
change made somewhere else.

Tightening a component works at once, everywhere. Its pages are held to its
level now or its level when they were published, whichever is stricter, so
opening a project, or rolling back to an older publish, never brings back a
page the component's owner has since closed.

## How DocUp decides

DocUp refuses a request unless all six of these allow it:

1. The project's visibility.
2. The first reader-policy rule that matches, which must allow the request,
   and whose requirement the reader must meet.
3. The version's visibility.
4. The domain's exposure.
5. The component's `min_access`, checked again after the mount is matched.
6. The scope of a share link or reader token, if that is what let the reader
   in.

All six must allow the request, so their order does not change the answer. It
decides which refusal is reported, which is what you read when you look for
the cause.

Three things are checked before any of the six:

- **Single-origin mode.** With `DOCUP_UNSAFE_SINGLE_ORIGIN` set, every request
  is decided as the public's. The reader's session, credentials, share links
  and emergency access are all set aside. What the public can read is served
  to everyone, and everything else is refused as `single_origin`.
- **A degraded sign-in method.** If the identity provider a project uses is
  degraded, DocUp refuses with `503` and names it. It never falls back to
  another provider, and never to public. If your identity provider is down,
  your private documentation is unavailable, which is the correct answer.
- **A search index behind the policy.** When you tighten a policy, the next
  page request obeys it at once, but the search index takes longer to catch
  up. Until its generation catches up with the policy's, search returns
  nothing, rather than results the new policy refuses.

## Reader policy rules

A **reader policy** is an ordered list of rules for one project, up to 50
rules long, that decides who can read what. The first rule that matches a
request decides it, and a request no rule matches is refused.

A project with no policy is decided by the other five checks alone. The
policy's "refuse by default" starts only when the project has a policy. So a
public project stays public without anyone writing an "allow everyone" rule.
Once you create a policy, it refuses everyone as `policy_empty` until you add a
rule.

### Add a rule

You need to be able to change the project's visibility.

1. Open the project in the dashboard, and select **Access**.
2. Under **Reader policy**, select **Create a policy** if the project has
   none. It refuses every reader until you add a rule.
3. Under the rule form, enter a **Label** that says what the rule is for, and
   choose its **Effect**: **Allow** or **Deny**.
4. Under **Who**, choose **Everyone (public)**, or one of the project's sign-in
   methods. **Requirement (JSON)** fills in to match. Edit it only to combine
   conditions, as [Requirements](#requirements) describes.
5. To limit the rule, enter **Versions** and **Paths**, separated by commas.
   Leave both empty to cover the whole project.
6. Select **Add rule**. The dashboard shows **Rule added.**

New rules go to the end of the list, so check where an allow rule sits before
you rely on it.

### How rules match

🛑 **The first rule whose versions and paths match decides.** If that rule
denies, a later allow does not help. That is what makes a deny rule something
you can rely on, and it is the opposite of how a list of allows reads.

- **Paths match whole segments, as literal prefixes.** A path is written from
  where the component is mounted. `/internal` covers `/internal` and
  `/internal/runbook.html`, and not `/internal-notes/`.
- **Write a path as it reads.** `/café` and `/caf%C3%A9` are the same path, and
  `/internal docs` needs no escaping.
- **There is no regular-expression matching, and there will not be.** A
  pattern with regular-expression characters is refused when you save it,
  rather than stored as a literal that matches nothing.
- **Moving a mount asks about the rules it affects.** A path is written from
  where components are mounted, so mounting a component where a rule points,
  or removing one, changes what the rule protects. DocUp refuses such a change
  with `composition.path_rules_need_reconfirmation`, naming the rules, until
  the request names each of them in `confirm_path_rules`. The audit log
  records which rules each change confirmed.

### When you rename a version

Rules, share links and reader tokens name versions by slug, and they follow the
version when its slug changes. A version that needed a sign-in as `partners`
still needs one as `partners-2026`, and a link to `v2` still opens the same
version. The audit log records each rule that changed, as
`reader_policy_rule.version_renamed`.

A rename is refused with `version.slug_named_by_rule` when it would change who
can read something: when a rule already names the new slug, or when a rule for
this version would start to cover another language's version. Choose another
slug. Somebody who can change the project's visibility can make that rename.

### What a path rule hides, and what it cannot

A path rule protects pages, and DocUp names pages in more places than the page
itself. Each of these places checks every link against the same rules, for the
same reader, as a request for that page would:

- **Search.** A result for a page the reader cannot open is left out, with its
  title, its excerpt and its address.
- **`sitemap.xml`, `llms.txt` and `llms-full.txt`.** They are written for an
  anonymous visitor, so they leave out every page an anonymous visitor cannot
  open. Where that is every page, the files do not exist.
- **The reader chrome.** The navigation tree loses every page the reader
  cannot open, and a section left empty goes too. The flyout version menu
  links to "this page, in that version" only where the reader can open it, and
  to that version's front page otherwise.

DocUp judges a link where a browser would land:
`guide/%2e%2e/internal/` is judged as `internal/`.

🛑 **Path rules are best-effort, and this is where the effort stops.** DocUp
filters the lists it builds. It never changes your documentation. So whatever
your generator wrote into the pages themselves reaches anyone who can read that
page. That includes a cross-reference from a public page to
`/internal/runbook/`, a title in a rendered sidebar, a "next page" link, and the
build's own search index, such as `searchindex.js`. If a page's existence or title is itself the
secret, a path rule is the wrong tool. **For a hard boundary, put those pages
in another version or another project.**

The same holds for AI agents reading through DocUp's MCP server. Each search
hit, fetched page, outline entry and resource is checked against these rules,
for the agent's reader, before results are counted. A page a path rule
withholds is in no search snippet, no outline and no fetch. But an agent that
fetches a page it may read gets that page's text as your generator wrote it,
cross-references included. **Path rules are best-effort for agents exactly as
they are for readers.**

Expect two side effects:

- **A search can return fewer results than it asked for**, when some matches
  were withheld. Asking for more does not reveal them.
- **The crawler files are rewritten after a change**, as [Redirects, 404 pages
  and crawlers](redirects.md#files-for-crawlers-and-agents) describes.

### Requirements

A rule's requirement says what a reader must present. It is a tree of up to two
levels, built from five kinds of condition:

| Condition | Met by | Proves who the reader is? |
|---|---|---|
| `binding` | Signing in: `portal_session`, `password`, `oidc`, `saml`, `ldap`, `mtls` or `header_trust` | Yes |
| `share` | A share link | Yes |
| `bearer` | A reader token | Yes |
| `gate` | An IP allowlist | **No** |
| `public` | Nothing: anyone | **No** |

This requirement admits a reader from the office network who has also signed
in, or who holds a reader token:

```json
{"all": [
  {"leaf": "gate", "driver": "ip_allowlist"},
  {"any": [
    {"leaf": "binding", "driver": "oidc", "binding_id": "…"},
    {"leaf": "bearer", "driver": "reader_token"}
  ]}
]}
```

DocUp refuses three shapes when you save them:

- **🛑 A requirement that an IP allowlist alone meets.** An IP address is a
  fact about a network, never about a person. `{"any": [{"leaf": "gate"},
  {"leaf": "binding"}]}` reads as "from the office or signed in", which means
  "from the office". Write `all`, not `any`. If you really want access by
  network alone, a project setting allows it (`allow_network_only_access` on the
  reader policy), marked as weak on the project's **Access** page, recorded in
  the audit log, and off by default.
- **🛑 An empty group.** `{"all": []}` reads as the strictest possible rule,
  but in logic an empty "all" is true, so it would admit everybody.
- **🛑 A `binding` condition that names an IP allowlist.** An IP allowlist is a
  gate, not a sign-in. Without the refusal, the rule would read as "signed in
  through the office allowlist" and admit nobody.

[Private documentation without an identity provider](providers.md) explains
each sign-in method, and what happens when one breaks.

### Shadow rules

A rule marked `shadow` is checked and recorded, and never enforced. It does not
take the first-match place, so it cannot refuse anything behind it. Use one to
see what a rule would do before you enforce it.

## What a refused reader sees

**A 404 page is the default** for every request a reader cannot read, so that
a refusal looks the same as a page that does not exist.

A project can answer `403` instead, but only to a reader who has signed in. An
anonymous reader always gets a 404 page, whatever the setting, because a
`403` would tell them the page exists.

Everything else on the host answers the same way: `robots.txt`, `sitemap.xml`,
`llms.txt`, `llms-full.txt`, downloads, and the reader chrome's own endpoints
under `/_/`. A private project's host, a private version and a private
language look exactly like ones that do not exist.

There is one exception, and it has to be one. `/_/auth/start` starts a
sign-in, before DocUp knows who is asking. So it answers on a private
project's host and not on a host that nothing uses. It gives away that the
address is in use, and never the project's name.

So that a reader who has access is never stuck, every 404 page has a **Sign
in** link to `/_/auth/start`. It is the same link on every 404 page, a host
that nothing uses included, so the page gives nothing away; only following the
link tells the two apart, as above. On a private project the reader signs in
and returns to the page they were on, which their browser names in the
`Referer` it sends with the click. A browser that sends no `Referer` signs
them in for the address's root, `/`, instead.

DocUp asks a reader to sign in, with a `401`, in exactly two cases:

1. **A credential was presented and rejected**, because it expired, was
   revoked, or does not cover this page.
2. **The project is already public knowledge**, because it is in the public
   project index, and only its content needs a credential.

A refusal that no sign-in could lift is never a `401`, even on a public
project: a rule that denies, a policy with no rules yet, and a policy none of
whose rules matched. Those use the project's refusal status, and the decision
log keeps their own reason.

Every other refusal uses the project's refusal status, with no
`WWW-Authenticate` header. That header would itself tell a crawler there is
something here to sign in for.

## How readers sign in

A browser cookie cannot cover two registrable domains. That is what makes it
safe to let any repository publish, and it is why the dashboard and the
documentation are on separate domains. So a reader's session on one
documentation domain is never a session on another.

Each documentation domain signs its readers in through the dashboard:

1. A reader asks for a page they cannot read, and gets a **401 page with a
   link to sign in**, not a redirect. A script or a crawler asking for the same
   address gets the same status, with a different page body.
2. The link goes to `/_/auth/start` on that domain. It stores a one-use secret
   in a cookie on that domain, and sends the reader to the dashboard.
3. The dashboard, where the reader is signed in or signs in now, creates a
   code that lasts **30 seconds**, and sends the reader back.
4. The documentation domain exchanges the code for a session, using the secret
   only it holds.

🛑 **The address the reader returns to comes from the verified domain, never
from the request.** Whatever `return` address a link asks for, the dashboard
sends the reader only to a domain DocUp has verified, or answers with a 404
page. That stops the one endpoint that crosses domains from being an open
redirect with the dashboard's authority.

The last step is a page, not a redirect: it sets the cookie, then moves on. If
the browser silently refuses the cookie, because of strict tracking protection,
blocked site data or private browsing, the page says so, rather than bouncing
between two domains for ever.

### Signing out

There is no sign-out for every domain at once, for the same reason there is no
shared cookie. `POST /_/auth/logout` ends the session on that domain only.
DocUp revokes the session on the server, so the reader's cookie stops working
on its next request, not when it would have expired.

Signing out also clears every cookie that domain sets, including a share
link's. A reader who opened a share link on a shared computer, then signed out,
leaves nothing behind for the next person.

## Emergency read access

An installation owner can give themselves 15 minutes of access to one
project's documentation, to investigate an incident. It is a named, audited
override, not a change of role. The dashboard calls it **Emergency read
access**, and the audit log calls it break-glass access.

To open it, an owner needs all of these:

- **Installation ownership.**
- **A second factor used in this session**: the code given at sign-in, a
  recovery code, or the code that confirmed enrolment. An owner who did not use
  one this session is refused with `break_glass.second_factor_not_proven`, even
  when enrolled: sign out and sign in again with the second factor.
- **Their password confirmed in the last five minutes.**
- **A reason** of at least 40 characters and four words.

Open it from the project's **Overview** page, under **Emergency read access**,
which only installation owners see. The same section lists open windows, and
closes them.

- **At most three in an hour** for each person, counted so that two requests at
  once cannot open a fourth.
- **Every installation owner is told** when one opens.
- **Only its holder, or another installation owner, can close it early.**
  Anyone else is refused with `break_glass.not_the_holder`, and the attempt is
  recorded. Otherwise it ends after 15 minutes.

Emergency access sees past the project's visibility, and every other access
setting, because that is what an investigation needs. It cannot see past an
outage: a degraded sign-in method still answers `503`, and a search index behind
its policy still returns nothing. It is never publicly cached, and the decision
header reports it as `allow:break_glass`.

## How enforcement works

This section describes the machinery behind the rules. You need it to plan a
key rotation or a deployment with an edge proxy in front of DocUp.

### Grants

Each request from a signed-in reader carries a short-lived **grant**: a token,
signed with Ed25519, that holds one access decision for one documentation
domain and lasts at most ten minutes. The public keys are at
`/.well-known/docup-grant-jwks.json`.

The edge can check a grant but cannot create one. With a shared secret instead,
every proxy could create grants, and taking over one proxy would give access to
every private project on the installation. A grant names its project, version,
surface, the reader's level and the current change counter, so a grant for one
domain is refused on another, and a grant for reading a page does not allow a
search.

The level in a grant is the reader's own: `public`, `authenticated` or
`members`. It is never `restricted`. A rule that names a version or a path
opens only what it names, and DocUp checks that rule again on every request.

A read under [break-glass](#emergency-read-access) carries no grant.

### Rotate the grant keys

A grant key moves through four states:

| State | Published | Signs grants |
|---|---|---|
| `pending` | Yes | No |
| `active` | Yes | **Yes**: exactly one key at a time |
| `retiring` | Yes | No |
| `retired` | No | No |

A key is published before it signs, so a verifier with a cached key list has it
before the first grant arrives. It stays published after it stops signing, so
grants that are still within their ten minutes keep working.

To rotate, run `docup:readers:rotate` twice, a minute apart. The first run
publishes the new key, and the second makes it the active one. The scheduler's
`docup:readers:maintain` job retires the old key when its time is up.

🛑 Back up the key pair. It is in the database, sealed with `APP_KEY`, so a
backup of both covers it. Losing it invalidates every grant on the
installation, so every reader signs in again.

### Where access is enforced

Set `DOCUP_ENFORCEMENT_TIER`. `docup:doctor` reports which one is in use.

| Tier | What decides each request | When to use it |
|---|---|---|
| `a` | DocUp itself | The default, and the one the shipped Compose file uses |
| `c` | An edge verifier you provide, from the grant alone | Only with the conditions below |

🛑 **DocUp ships no edge that enforces tier `c`.** Setting
`DOCUP_ENFORCEMENT_TIER=c` changes nothing about who decides: DocUp still
decides every request until an edge verifier you write and run checks grants
itself. Use tier `a` unless you have one.

🛑 **Tier `c` has a condition, and `docup:doctor` fails without it.** Your
verifier must read `/.well-known/docup-epochs` at least every five seconds and
refuse any grant below the current counter, and you declare how often it reads
in `DOCUP_EDGE_EPOCH_FEED_SECONDS` (from 1 to 5). The feed answers only on the
loopback address, so the verifier runs on the same host as DocUp. Without the
poll, a project you change from public to private keeps serving anonymous
readers until every grant expires.

Tier `a` has no such delay, because DocUp decides every request against the
current state.

### When a change takes effect

Each project has three change counters. Editing a policy, a rule or a
visibility moves one. Revoking a session or removing a reader moves another.
Granting or removing a dashboard role moves the third. A grant carries their
sum, so any change refuses every outstanding grant for that project on its next
request, and DocUp decides the reader's level again.

A role change reaches as far as the role: a project role affects that project,
an organisation role every project in the organisation, and an installation role
every project. The person whose role changed also gets a new dashboard session
on their next request.

A policy change also moves the policy generation, and search stays off until a
reindex catches up with it.

🛑 One gap, stated rather than hidden: a role granted with an expiry date that
then lapses keeps working until the reader's grant expires, at most ten
minutes, because nothing happens at the moment of expiry to move a counter. To
remove someone at once, make any change to the project's policy or visibility,
which moves its change counter and refuses every outstanding grant.

### Caching

DocUp never sends a private response as cacheable. A rule can declare itself
publicly cacheable only when its requirement is the `public` condition, and
DocUp refuses any other rule that tries.

🛑 **A page that was public may still be in a CDN.** DocUp lets a CDN keep a
public page for 60 seconds, the same as a browser, and purges nothing itself.
If you raise that with `DOCUP_CDN_MAX_AGE`, then when you make a project
private, or find something confidential in a public page, purge the project
from your CDN straight away: every page of a project carries the tag
`p-<project id>` in `Cache-Tag`. Until you do, the CDN goes on serving what
it holds.

🛑 **There is no fast path for public projects.** A public project goes through
exactly the same decision as a private one. A cached "this project is public"
flag read out of date would serve private pages with no decision at all.

## Check that private pages stay private

DocUp ships a check that fetches a known-private file through your real edge,
with no credentials, and fails if it gets a `200`:

```bash
deploy/containment-self-test.sh
```

The stack runs it every time it starts. The one-shot `containment` service
waits for the edge, for up to `DOCUP_CONTAINMENT_WAIT` seconds (180 by
default), checks once and exits. A failure shows in three places:

- **The container exits with an error.** `docker compose ps -a containment`
  shows it, and `docker compose logs containment` shows the check's output.
- **`/_/health/self-test`** reports `private_asset_containment` with a `503`.
  It says what failed only to a request carrying the metrics token,
  `Authorization: Bearer $DOCUP_METRICS_TOKEN`, because the detail names the
  private path that answered.
- **`docup:doctor`** fails. It also fails when an installation that publishes
  private documentation has never run the check.

`docker compose up containment` runs the check again. Run the script in your
deployment pipeline too, against your real edge.

The check probes the first private version that DocUp actually serves: on a
domain that is proved, from an active version, on a mount that is not a
redirect and whose version list includes it. If you have private documentation
but none of it is served yet, for example while every one of its domains waits
for DNS, the check passes and `docup:doctor` warns that nothing could be
probed. Nothing private is exposed then, and nothing has been proved either.

🛑 An edge that does not answer is a failure, not a pass. No response, or a
`502` or `504` from an edge with nothing behind it, never reached DocUp's
decision, so it proves nothing. A `503` counts as a refusal, because it is what
a degraded sign-in method sends on purpose.

🛑 The check has two halves, and the second one matters. An installation whose
documentation host is broken refuses everything, so a check that only looks
for a refusal would always pass on it. DocUp's own CI fetches the same file
**with** a reader session as well, and requires a `200`.

## Find out why a reader was refused

Documentation responses carry an `X-DocUp-Decision` header that names the
outcome, the reason code, the position of the rule that decided, and the
condition that let the reader in:

```text
X-DocUp-Decision: allow:allowed;rule=3;by=binding
X-DocUp-Decision: deny:version_visibility
X-DocUp-Decision: challenge:credential_rejected
```

Reason codes name **which check refused**, never what exists:
`project_visibility` is true of every path on a protected project,
including the thousands that do not exist.

🛑 **An anonymous 404 carries no decision header at all.** An unknown hostname,
an unknown version, and a refused private project all get the same 404 page,
with the same headers, the same caching and `X-DocUp-Resolver: notfound`. If
the refusal named a reason where an unknown hostname names none, the
difference would tell anyone which hostnames and versions exist.

To find out why such a request was refused, use one of these:

- **The policy simulator**, on the project's **Policy simulator** page, which
  asks the same rules on a reader's behalf. [Check your access
  rules](assurance.md) explains it.
- **The access-decision log**, which [Monitoring](monitoring.md#follow-one-request-through-docup)
  shows how to query by request identifier.
- **The application log at `debug` level**, where the entry is
  `docup.serving.concealed`, with the response's `X-Request-Id`.

A `401` and a `403` still carry the decision header, and a refusal inside a
public version still names its reason in `X-DocUp-Resolver`.

### Reason codes

There are 16 codes, and this is all of them. A test checks the list against the
codes DocUp uses, so a code missing from this table is a fault in this page.

| Code | What refused, and what to do about it |
|---|---|
| `allowed` | Nothing refused. The header also names the rule position and the leaf that satisfied it. |
| `break_glass` | The read override admitted this request and **no policy rule did**. Its own code on purpose: every use of the override is distinguishable afterwards, and a response admitted this way can never be publicly cached. |
| `project_visibility` | The project's own visibility refused it, before any rule was consulted. A project at `members` serves nothing publicly however permissive a version or a rule is. |
| `policy_empty` | Reader authentication is on and **nobody has written a rule yet**. Denies loudly rather than falling back to the project's visibility. Write a rule. |
| `policy_default_deny` | Rules exist and **none matched**. Different from the above because the fix is different: your selectors are wrong, not missing. |
| `rule_denied` | The first matching rule's effect was `deny`. First-match-wins, so a later allow rule cannot rescue it — check the order. |
| `requirement_unsatisfied` | A matching allow rule, but the reader did not satisfy its requirement tree. The simulator will tell you which leaf was missing. |
| `version_visibility` | The version's visibility refused it. A private version on a public project is the common case. |
| `mount_exposure` | The domain mount's exposure refused it. Exposure narrows and never widens, so this cannot be the code that let somebody in. |
| `component_min_access` | A composed component's `min_access` ceiling refused it, re-checked after the mount matched. |
| `scope_mismatch` | A share link or bearer token got the reader in, and its scope does not cover this project, version or path. |
| `credential_rejected` | A credential was presented and rejected. One of exactly two cases where DocUp answers `401`. |
| `authentication_required` | The resource's **existence is already public** and only its content needs a credential, so a challenge discloses nothing. The other `401` case. |
| `binding_degraded` | The identity binding is degraded: `503`, naming the binding, never falling back to another provider and never to public. If your IdP is down, private documentation is unavailable. |
| `search_generation_stale` | Search is disabled while its index generation lags your policy generation. Transient; it clears when the index catches up. |
| `single_origin` | `DOCUP_UNSAFE_SINGLE_ORIGIN` is set, so the request was decided as the public's, and the public may not read this. A member is refused their own private project too: on a shared origin no reader credential can be trusted. Never a `401`, because signing in cannot help. Turn the flag off and give documentation its own domain, or make the content public. |

Two more things decide a refusal without having codes of their own, because
they are part of who the reader is:

- **The IP allowlist.** A requirement can name a network, and DocUp checks it
  per request against the address the edge reports. So a session that worked
  this morning is refused from another network this afternoon, with
  `requirement_unsatisfied`. 🛑 DocUp refuses a requirement that an IP
  allowlist alone meets, because an address is not an identity.
- **Time.** Grants, share links and emergency access all expire, and DocUp
  reads the clock at request time, not at sign-in. An expired share link counts
  as no link at all, so the refusal is the one an anonymous reader would get:
  usually `requirement_unsatisfied`, or the visibility that refused them. An
  expired grant removes the condition the reader met.

DocUp records every refusal and challenge separately in the access-decision
log, for 90 days. It counts allowed requests instead, as one row per session,
version, hour and surface, because a page with 60 files is 60 decisions.

Each refusal row names the reason, the rule, the policy generation and the
sign-in method the reader came through. It keeps the `X-Request-Id` the reader
was shown, so a reader who quotes it can be matched to the decision. It
records the client as a browser family, such as `chrome`, `script` or
`crawler`, and its address only as a hash keyed with the day's salt, never as
the address itself.

## The decision table

DocUp's tests run every combination of the decision's inputs through the
decision, and check each answer. This table is generated from the same cases.

Some inputs are fixed in the table, because they are not among the six checks.
Single-origin mode, a degraded sign-in method and a search index behind the
policy are each decided before the checks start. The project's refusal status,
and whether its existence is public, change only how a refusal is reported.
Each has tests of its own. The time, the language and the path decide which
policy rule matches, so the table has one policy for each way matching can
turn out instead.

<!-- BEGIN GENERATED: decision-table -->

The suite drives **457,600** cases through the decision function: every combination of these eight axes.

| Axis | Values |
|---|---|
| project visibility | `public`, `authenticated`, `members`, `restricted` |
| reader policy | no policy row; a policy row with no rules; no rule matches; the first match denies; the first match allows `{public}`; the first match allows any identity; an identity rule naming the version; a network-only rule allowing `{gate}`; a `{public}` rule naming the version; a network-only `{gate}` rule naming the version; signed in on the network, or a share link |
| mount exposure | `inherit`, `public`, `authenticated`, `members`, `restricted` |
| component ceiling | `none`, `public`, `authenticated`, `members`, `restricted` |
| version visibility | `public`, `authenticated`, `members`, `restricted` |
| listed | active, hidden |
| reader | no credential; an IP allowlist match and nothing else; signed in, with no role here; signed in, with a role here; signed in, with no role here, from an allowlisted address; a share link whose scope covers the page; a share link whose scope does not cover the page; a reader token whose scope covers the page; a reader token whose scope does not cover the page; a member holding a share link that does not cover the page; a share link that does not cover the page and a reader token that does; an expired or revoked credential; a signed-in operator with an open break-glass window |
| surface | `proxy`, `download`, `search`, `addons` |

The 48 cases below are a public project with no reader policy, no mount override and no component. "private" means the version is at `members`.

| # | version | listed | reader | surface | result | status | publicly cacheable | rule | reason |
|---|---|---|---|---|---|---|---|---|---|
| 1 | public | active | anonymous | `proxy` | **allow** | `200` | yes | — | `allowed` |
| 2 | public | active | anonymous | `download` | **allow** | `200` | yes | — | `allowed` |
| 3 | public | active | anonymous | `search` | **allow** | `200` | yes | — | `allowed` |
| 4 | public | active | anonymous | `addons` | **allow** | `200` | yes | — | `allowed` |
| 9 | public | active | non-member | `proxy` | **allow** | `200` | yes | — | `allowed` |
| 10 | public | active | non-member | `download` | **allow** | `200` | yes | — | `allowed` |
| 11 | public | active | non-member | `search` | **allow** | `200` | yes | — | `allowed` |
| 12 | public | active | non-member | `addons` | **allow** | `200` | yes | — | `allowed` |
| 13 | public | active | member | `proxy` | **allow** | `200` | yes | — | `allowed` |
| 14 | public | active | member | `download` | **allow** | `200` | yes | — | `allowed` |
| 15 | public | active | member | `search` | **allow** | `200` | yes | — | `allowed` |
| 16 | public | active | member | `addons` | **allow** | `200` | yes | — | `allowed` |
| 53 | public | hidden | anonymous | `proxy` | **allow** | `200` | yes | — | `allowed` |
| 54 | public | hidden | anonymous | `download` | **allow** | `200` | yes | — | `allowed` |
| 55 | public | hidden | anonymous | `search` | **allow** | `200` | yes | — | `allowed` |
| 56 | public | hidden | anonymous | `addons` | **allow** | `200` | yes | — | `allowed` |
| 61 | public | hidden | non-member | `proxy` | **allow** | `200` | yes | — | `allowed` |
| 62 | public | hidden | non-member | `download` | **allow** | `200` | yes | — | `allowed` |
| 63 | public | hidden | non-member | `search` | **allow** | `200` | yes | — | `allowed` |
| 64 | public | hidden | non-member | `addons` | **allow** | `200` | yes | — | `allowed` |
| 65 | public | hidden | member | `proxy` | **allow** | `200` | yes | — | `allowed` |
| 66 | public | hidden | member | `download` | **allow** | `200` | yes | — | `allowed` |
| 67 | public | hidden | member | `search` | **allow** | `200` | yes | — | `allowed` |
| 68 | public | hidden | member | `addons` | **allow** | `200` | yes | — | `allowed` |
| 209 | private | active | anonymous | `proxy` | **deny** | `404` | no | — | `version_visibility` |
| 210 | private | active | anonymous | `download` | **deny** | `404` | no | — | `version_visibility` |
| 211 | private | active | anonymous | `search` | **deny** | `404` | no | — | `version_visibility` |
| 212 | private | active | anonymous | `addons` | **deny** | `404` | no | — | `version_visibility` |
| 217 | private | active | non-member | `proxy` | **deny** | `404` | no | — | `version_visibility` |
| 218 | private | active | non-member | `download` | **deny** | `404` | no | — | `version_visibility` |
| 219 | private | active | non-member | `search` | **deny** | `404` | no | — | `version_visibility` |
| 220 | private | active | non-member | `addons` | **deny** | `404` | no | — | `version_visibility` |
| 221 | private | active | member | `proxy` | **allow** | `200` | no | — | `allowed` |
| 222 | private | active | member | `download` | **allow** | `200` | no | — | `allowed` |
| 223 | private | active | member | `search` | **allow** | `200` | no | — | `allowed` |
| 224 | private | active | member | `addons` | **allow** | `200` | no | — | `allowed` |
| 261 | private | hidden | anonymous | `proxy` | **deny** | `404` | no | — | `version_visibility` |
| 262 | private | hidden | anonymous | `download` | **deny** | `404` | no | — | `version_visibility` |
| 263 | private | hidden | anonymous | `search` | **deny** | `404` | no | — | `version_visibility` |
| 264 | private | hidden | anonymous | `addons` | **deny** | `404` | no | — | `version_visibility` |
| 269 | private | hidden | non-member | `proxy` | **deny** | `404` | no | — | `version_visibility` |
| 270 | private | hidden | non-member | `download` | **deny** | `404` | no | — | `version_visibility` |
| 271 | private | hidden | non-member | `search` | **deny** | `404` | no | — | `version_visibility` |
| 272 | private | hidden | non-member | `addons` | **deny** | `404` | no | — | `version_visibility` |
| 273 | private | hidden | member | `proxy` | **allow** | `200` | no | — | `allowed` |
| 274 | private | hidden | member | `download` | **allow** | `200` | no | — | `allowed` |
| 275 | private | hidden | member | `search` | **allow** | `200` | no | — | `allowed` |
| 276 | private | hidden | member | `addons` | **allow** | `200` | no | — | `allowed` |

<!-- END GENERATED: decision-table -->

## Next steps

- [Check your access rules](assurance.md): test a policy against a reader
  before you rely on it.
- [Private documentation without an identity provider](providers.md):
  passwords, share links, reader tokens and IP allowlists.
- [Connect an OpenID Connect provider](oidc.md): let readers sign in with your
  organisation's accounts.
