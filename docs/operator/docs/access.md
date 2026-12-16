# Who may read your documentation

DocUp decides every reader request with **one function**. Not one function per
surface, not one per feature — one, for the page proxy, the PDF download, the
search index and the addons payload alike. This page is what that function
decides and in what order, so that when a reader sees a 404 you can say why.

## The access lattice — four values, four columns

Four things carry an access level, and they all draw from the **same** ordered
scale:

| Level | Order | Means |
|---|---|---|
| `public` | 0 (weakest) | any reader, no credential |
| `authenticated` | 1 | any reader who satisfied any identity leaf of any binding in scope |
| `members` | 2 | a reader whose identity maps to a role assignment or group on this organisation |
| `restricted` | 3 (strongest) | only a reader satisfying an explicit allow rule **naming** this component or version |

The four columns are `projects.visibility`, `project_versions.visibility`,
`domain_mounts.mount_exposure` and `components.min_access`. One scale rather
than four means "permits", "stricter" and "narrows" are one relation, so there
is nothing to translate between them and nothing to get backwards.

**All four are authoritative.** None is derived from another at read time, and
the effective requirement is the **strongest** of them. That is what "access is
never widened" means in practice: adding a column can only tighten the answer.

`mount_exposure` additionally has an `inherit` value, which is the default and
means "take the project's". A mount may narrow access for one domain and
**never** widen it — a write that would is refused when you save it, not
ignored later.

### `restricted` is not just "very private"

The fourth level has a specific meaning worth knowing before you pick it: a
reader reaches a `restricted` resource only through a rule that **names the
version or the path**. A rule written with a wildcard version selector will not
admit anybody to a `restricted` version, however strong their identity.

Use it for the one directory that must be listed explicitly. Use `members` for
"our people only".

### Pages that stay locked

A component keeps its own level. An upload creates a component with the level
its project has at that moment, and it does not follow the project afterwards.
So if you publish while a project is private and then make the project and its
version public, readers are still refused.

DocUp tells you when that happens:

- The project's page lists each component that still refuses readers the
  project admits, with a button that opens it.
- `PUT /api/v3/projects/{project}/visibility` and
  `PUT /api/v3/projects/{project}/versions/{version}/visibility` answer with
  `locked_components`, which is empty when there are none. Each entry names the
  component, its level (`min_access`), and the level that would open it
  (`opens_to`). `PUT /api/v3/components/{component}/min-access` makes the change.

🛑 **Opening a component takes down every version it would open up**, in every
project that shows it, until a person publishes that version again. That is
deliberate: pages nobody outside could read should not appear because of a
change made somewhere else.

## The decision, in order

```
DENY unless ALL of:
  1. the project's visibility permits
  2. the first matching reader-policy rule says allow, and the reader
     satisfies its requirement
  3. the version's visibility permits
  4. the domain mount's exposure permits
  5. the component's min_access permits  — re-checked after the mount matched
  6. a share link's or bearer token's scope covers this path, if that is
     what let the reader in
```

The order does not change whether a request is allowed — all six must hold
either way. What it decides is **which refusal is reported**, which is what you
read when you are debugging.

Three things are checked before all of it:

- In **single-origin mode** (`DOCUP_UNSAFE_SINGLE_ORIGIN`), every request is decided as
  the public's: the reader, and any session, credential, share link or break-glass
  window it carries, is set aside. What the public may read is served to everyone;
  anything else is refused as `single_origin`, with the project's usual deny status.
  A degraded binding still reports itself.
- A **degraded identity binding** denies with `503`, naming the binding. It
  never falls back to another provider and never falls back to public. If your
  IdP is down, your private documentation is unavailable — which is the correct
  answer and not a reason to make it public.
- **Search is disabled** while its index generation lags your policy
  generation. A freshly tightened policy is in force for a page request
  immediately and is *not yet* in force for the index, so search returns
  nothing rather than returning documents the new policy refuses.

## Reader policy rules

A policy is an **ordered, first-match-wins** list, capped at 50 rules per
project, with a default effect of **deny**.

🛑 **A project with no policy is decided by the other five checks alone.** The
default deny belongs to a policy, so it is in force from the moment the project
has one and not before. Until then check 2 has no rule to consult and is
skipped. The project's and the version's visibility, the mount's exposure, the
component's `min_access` and a credential's scope decide, as they did before
reader policies existed. That is deliberate: a public project stays public
without anybody writing an "allow everyone" rule, and a project created before
policies existed serves exactly as it did. To put the default deny in force,
create the policy. A policy with no rules then refuses as `policy_empty` until
you write one.

🛑 **First-match-wins means evaluation stops at the first rule whose selectors
match.** If that rule is a deny, a later allow does not rescue the request.
This is deliberate — it is what makes a deny rule something you can rely on —
and it is the opposite of how a list of allows reads.

A rule matches on a version selector and an optional list of path prefixes,
expressed **relative to a component mount**. Path matching is on **segment
boundaries and literal prefixes only**: `/internal` covers `/internal` and
`/internal/runbook.html` and does **not** cover `/internal-notes/`.

🛑 **There is no regex path matching, and there will not be.** A regex either
destroys the edge fast path or becomes an enumeration oracle. A pattern
containing regex metacharacters is refused when you save it rather than
silently stored as a literal that matches nothing.

🛑 **Moving a mount asks about the rules that point at it.** A prefix is
relative to where components are mounted, so attaching a component where a
rule points, or detaching one a rule points into, changes what the rule
protects without anybody editing the rule. Such a change is refused with
`composition.path_rules_need_reconfirmation` and the ids of the rules it would
re-scope, until the request names every one of them in `confirm_path_rules`.
A rule over the whole version (`/`), and a rule for another version or
language, are not affected and are not asked about. The audit log records
which rules each change re-confirmed.

### What a path rule hides, and what it cannot

A path rule protects pages, and DocUp names pages in more places than the page
itself. Each of these places decides **link by link**, at the path the link
lands on, with the same rules, the same reader and the same component ceiling
as a request for that page:

- **Search.** A result for a page the reader may not open is left out — its
  title, its excerpt and its URL.
- **`sitemap.xml`, `llms.txt` and `llms-full.txt`.** They are written for an
  anonymous visitor, so a page an anonymous visitor may not open is not listed.
- **The addons payload.** The navigation tree loses every page the reader may
  not open, and a section left empty goes with it. The flyout links "this page,
  in that version" only where the reader may open it there; otherwise it links
  that version's root, as it does for a page the version does not have.

A link is judged where a browser lands, not as it is spelled:
`guide/%2e%2e/internal/` is judged as `internal/`, and a link that leaves the
version is not listed at all.

🛑 **Path rules are best-effort, and this is where the effort stops.** DocUp
filters the lists it builds. It never rewrites your documentation, so whatever
your generator wrote **into the pages themselves** is served to anybody who may
read the page it is in: a cross-reference from a public page to
`/internal/runbook/`, an anchor, a title in a rendered sidebar or a "next page"
link, or the build's own client-side search index (`searchindex.js`,
`search_index.json`). If the existence or the title of a page is itself the
secret, a path rule is the wrong tool. **For a hard boundary, put those pages in
another version or another project.**

Two consequences to expect:

- A search may return **fewer results than it asked for** when some of its
  matches were withheld. Asking for more does not reveal them.
- `sitemap.xml` and the `llms` files are rebuilt when a version publishes and
  whenever who may read the project changes: a rule written, the project's or a
  version's visibility changed. Until that rebuild finishes, the copy built
  before the change is not served — those three files answer 404, and
  `robots.txt` falls back to its default.

### Requirements

Each rule carries a two-level boolean tree over five leaf kinds:

| Leaf | Produced by | Bears an identity? |
|---|---|---|
| `binding` | `portal_session`, `password`, `oidc`, `saml`, `ldap`, `mtls`, `header_trust` | yes |
| `share` | `shared_link` | yes |
| `bearer` | `reader_token` | yes |
| `gate` | `ip_allowlist` | **no** |
| `public` | the public terminal | **no** |

```json
{"all": [
  {"leaf": "gate", "driver": "ip_allowlist"},
  {"any": [
    {"leaf": "binding", "driver": "oidc", "binding_id": "…"},
    {"leaf": "bearer", "driver": "reader_token"}
  ]}
]}
```

🛑 **A requirement that an IP allowlist alone satisfies is refused when you
save it.** An IP address is a network fact, never a principal. The refusal
catches the shape that reads as safe and is not:

```json
{"any": [{"leaf": "gate"}, {"leaf": "binding"}]}
```

"From the office **or** signed in" is "from the office". Write `all`, not
`any`, and the rule means what you intended.

If you genuinely want network-only access, a per-project flag enables it. It is
flagged weak in the interface, it is audited, and it is off by default.

🛑 **An empty group is refused too.** `{"all": []}` reads as the strictest rule
anybody could write and, in logic, an empty conjunction is **true** — so it
would admit everybody. It is refused when you save it and evaluates false
anyway.

🛑 **And a leaf naming a binding must agree with that binding's driver.**
`{"leaf": "binding", "binding_id": "…"}` pointing at an `ip_allowlist` is
refused when you save it, because §8.12.17 classifies the allowlist as a gate.
Without the refusal the rule would read as "signed in through the office
allowlist" and in fact admit nobody — a denial you would discover from readers
reporting a 404.

Which binding produces each leaf, what a reader presents to satisfy it, and
what happens when a provider breaks are all in
[Private without an IdP](providers.md).

### Shadow rules

A rule marked `shadow` is evaluated and recorded and **never enforced**. It
does not consume the first-match slot, so it cannot deny anything behind it.
Use it to see what a rule *would* do before it does it.

## What a refused reader actually receives

**404 is the default**, for everything unauthorised or unresolvable. A refusal
is meant to be indistinguishable from absence.

A per-project `deny_status` of `403` is available — for **authenticated
principals only**. An anonymous reader always gets 404, whatever you configure,
because a 403 to an anonymous request confirms the resource exists.

The reader chrome's payload endpoint, `/_/addons`, answers the same way as a
page. A private project's host, a private version's slug and a private
language look exactly like ones that do not exist.

A `401` challenge happens in exactly two cases:

1. A credential was presented and rejected — expired, revoked, or out of scope.
2. The resource's **existence** is already public, because the project appears
   in the public index, and only its content needs authentication.

In every other case the response is your `deny_status` with **no**
`WWW-Authenticate` header. The header is itself a disclosure: it tells a
crawler there is something here to authenticate for.

## Caching

A private response is never publicly cacheable, on either axis, and carries no
cache tag. A rule may declare itself publicly cacheable only when its
requirement is literally the public terminal — anything else is refused when
you save it, because a rule that demanded a credential and declared itself
publicly cacheable would put a private response into a shared cache.

🛑 **There is no public fast path.** A public project takes exactly the same
decision path as a private one. A cached "this is public" flag read stale in the
unsafe direction would serve private bytes with no decision at all, which is a
worse failure than a stale allow for a reader who was already authorised.

## How a reader signs in

Cookies cannot span registrable domains. That is not a limitation to work
around — it is the thing that makes "any repository may publish here" safe, and
it is why DocUp separates the dashboard from the documentation apex in the first
place. The consequence is that **a reader's session on one documentation origin
is not a session on another**, and never can be.

So each origin establishes its own, by a code exchange against the dashboard:

1. A reader asks for a page they may not read and gets a **401 page with a
   link to sign in** (§8.12.23), not a redirect: a script or a crawler asking
   the same URL gets the same status, and only the representation differs.
   The link goes to `/_/auth/start` on that origin, which stores a one-use
   secret in a cookie **on that origin** and redirects to the dashboard.
2. The dashboard — where they are signed in, or where they sign in now — mints a
   handoff code that lives for **30 seconds**, and sends them back.
3. The origin exchanges the code for a session, using the secret only it holds.

🛑 **The return address comes from the verified domain row, never from the
request.** You can pass any `return` you like to the dashboard's handoff
endpoint; what you get back is a redirect to the host in the `domains` table, or
a 404. That is what keeps the one endpoint in DocUp that crosses registrable
domains from being an open redirect with the dashboard's authority behind it.

🛑 **And the last step is a page, not a redirect.** It sets the cookie and then
navigates, which costs one extra paint per origin per sign-in and buys two
things: a browser that silently discards the cookie — strict tracking
protection, blocked site data, private browsing — produces a page that *says
so* rather than an infinite bounce between two origins, and the retry is
bounded rather than endless.

### Signing out

There is no global reader sign-out, for the same reason there is no shared
cookie: `POST /_/auth/logout` ends the session on **that** origin. Signing out
of one project's documentation leaves another project's signed in. The session
row is revoked server-side, so the credential in the reader's browser stops
working on its next request, not when it expires.

Signing out also expires every cookie that origin sets, the share link's
included. A reader who opened a share link and then signed out on a shared
machine leaves nothing behind for the next person at the keyboard; if they still
hold the link, opening it again sets the cookie again.

## Grants, and why the edge can verify but never mint

Once a reader has a session, every request carries a short-lived **grant**: an
Ed25519 token holding one authorisation decision, audience-bound to one
documentation origin, valid for at most ten minutes. Its public keys are at
`/.well-known/docup-grant-jwks.json`.

The asymmetry is the whole design. A shared secret at the edge would make
**every proxy a minter**, so compromising one would forge access to every
private project on the installation. With a signature, the edge can check a
grant and cannot create one.

A grant carries the project, the version, the surface, the reader's established
level and the combined policy-and-identity epoch. Every one of those is checked,
so a grant minted for one domain is refused on another, and a grant minted for
reading a page is not a grant for searching.

### Key rotation has four states, and all four are necessary

| State | In the JWKS | Signs |
|---|---|---|
| `pending` | yes | no |
| `active` | yes | **yes** — exactly one key, ever |
| `retiring` | yes | no |
| `retired` | no | no |

A key is published *before* it signs, so a verifier holding a cached JWKS has it
before the first grant under it arrives; and it stays published *after* it stops,
so a rotation does not strand grants that are still inside their ten minutes.
Collapse either state and rotation becomes an outage that only happens during a
rotation.

Run `docup:readers:rotate` twice, with a minute between: the first call
publishes, the second promotes. Retirement is automatic — the scheduler's
`docup:readers:maintain` does it, because it is the only thing a clock can do.

🛑 Back up the keypair. It is on the list in **Running it**, and losing it
invalidates every outstanding grant on the installation.

## The three enforcement topologies

Set `DOCUP_ENFORCEMENT_TIER`; `docup:doctor` reports which one you are on.

| Tier | What authorises | When to use it |
|---|---|---|
| `a` | every request, in the application | the default, and the shipped compose file |
| `b` | nginx `auth_request`, cached per reader and directory | scale: one call authorises a page's sixty assets |
| `c` | the edge, from the grant alone | only with the condition below |

🛑 **Tier C has a mandatory condition and `doctor` fails without it.** The edge
must poll `/.well-known/docup-epochs` at least every five seconds and refuse any
grant below the current epoch. Without that feed, a project you flip from public
to private **keeps serving to anonymous readers** until every outstanding grant
expires. That is the largest exposure window any design in this area produces,
and it is why the condition is not advice.

**Tier B has a five-minute window.** nginx remembers each authorisation for five
minutes and does not ask again in that time. If you sign a reader out, remove
their access or tighten a rule, whatever nginx had already authorised for them
can keep being served until the five minutes are up. The cache cannot be told
sooner. The configuration is in `deploy/nginx.conf`, commented out; it has not
been run in DocUp's own tests, so try it before you rely on it.

Tier A has no window: the decision is made against the current epoch on every
request. If five minutes is too long for you, stay on tier A.

## When a change takes effect

Editing a policy, a rule or a visibility bumps the project's `authz_epoch`;
revoking a session or deprovisioning a reader bumps its `identity_epoch`;
granting or revoking somebody's **dashboard role** bumps its `permission_epoch`.
The grant carries the **sum** of the three, so any one moving refuses every
outstanding grant for that project on its **next request**, and the reader's
level is decided again from their session. Nothing is purged and there is
nothing to fail. At tier B, add the five minutes above.

A role change reaches as far as the role does: a project role bumps that
project, an organisation role every project in the organisation, an
installation role every project you host. Switching a project's inheritance of
organisation roles bumps that project. The person whose role changed is also
issued a new dashboard session identifier on their next request, and so is
anybody added to a team or removed from one.

A policy write also bumps `policy_generation`. A reindex records the policy
generation it started under as `search_policy_generation`, and search stays
disabled while that lags `policy_generation`, so a policy written during a
reindex leaves search off until the next one finishes.

🛑 One gap, stated rather than buried: a role granted **with an expiry** that
then lapses is bounded by the grant's remaining lifetime — at most ten minutes —
rather than by one request, because nothing happens at the moment of expiry to
move an epoch. If you need somebody out *now*, revoke their reader sessions,
which is immediate.

## Proving containment

DocUp ships a check that fetches a known-private asset through your real edge
with no credentials and fails on any 200:

```
deploy/containment-self-test.sh
```

The stack runs it on every start: `compose.yaml`'s one-shot `containment`
service waits for the edge (up to `DOCUP_CONTAINMENT_WAIT` seconds, 180 by
default), probes it once and exits. A failure is loud three ways: the
container exits non-zero (`docker compose ps -a containment`, and
`docker compose logs containment` for the probe's lines), `/_/health/self-test`
reports the verdict as `private_asset_containment` with a 503, and
`docup:doctor` fails. `docker compose up containment` runs it again. Run the
script in your pipeline too, against your real edge. `docup:doctor` also
**fails** when an installation that publishes private documentation has never
run it — a control nobody has exercised is indistinguishable from one that
fails.

🛑 An edge that does not answer is a failure, not a pass. No response at all,
or a `502` or `504` from an edge with nothing behind it yet, never reached the
application's decision, so it proves nothing about containment and is recorded
as failed. A `503` is different: it is the refusal a degraded reader binding
sends on purpose.

🛑 It has two halves and the second is the one that matters. A refusal alone
proves nothing: an installation whose documentation host is misconfigured
refuses *everything*, and a one-sided check passes on it for ever. So the CI
version also fetches the same asset **with** a reader session and requires a
200. That is what makes the refusal evidence of a decision rather than of an
outage.

## The decision table

The test suite drives every combination of the decision's inputs through the
decision function and checks each answer against what the six checks above
require. The tables below are generated from the same source the test reads,
so they cannot drift from what the code does.

Some inputs are held constant, because none of them is one of the six checks.
Single-origin mode, a degraded identity binding and a lagging search index are
each decided before the checks begin. The project's deny status, and whether
its existence is public, shape a refusal only after it has been made. Each has
tests of its own. The time, the language and the path decide which policy rule
matches, so the policy axis holds one policy for each outcome of matching
instead.

<!-- BEGIN GENERATED: decision-table -->

The suite drives **307,200** cases through the decision function: every combination of these eight axes.

| Axis | Values |
|---|---|
| project visibility | `public`, `authenticated`, `members`, `restricted` |
| reader policy | no policy row; a policy row with no rules; no rule matches; the first match denies; the first match allows `{public}`; the first match allows any identity; an identity rule naming the version; a network-only rule allowing `{gate}` |
| mount exposure | `inherit`, `public`, `authenticated`, `members`, `restricted` |
| component ceiling | `none`, `public`, `authenticated`, `members`, `restricted` |
| version visibility | `public`, `authenticated`, `members`, `restricted` |
| listed | active, hidden |
| reader | no credential; an IP allowlist match and nothing else; signed in, with no role here; signed in, with a role here; a share link whose scope covers the page; a share link whose scope does not cover the page; a reader token whose scope covers the page; a reader token whose scope does not cover the page; a member holding a share link that does not cover the page; a share link that does not cover the page and a reader token that does; an expired or revoked credential; a signed-in operator with an open break-glass window |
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
| 49 | public | hidden | anonymous | `proxy` | **allow** | `200` | yes | — | `allowed` |
| 50 | public | hidden | anonymous | `download` | **allow** | `200` | yes | — | `allowed` |
| 51 | public | hidden | anonymous | `search` | **allow** | `200` | yes | — | `allowed` |
| 52 | public | hidden | anonymous | `addons` | **allow** | `200` | yes | — | `allowed` |
| 57 | public | hidden | non-member | `proxy` | **allow** | `200` | yes | — | `allowed` |
| 58 | public | hidden | non-member | `download` | **allow** | `200` | yes | — | `allowed` |
| 59 | public | hidden | non-member | `search` | **allow** | `200` | yes | — | `allowed` |
| 60 | public | hidden | non-member | `addons` | **allow** | `200` | yes | — | `allowed` |
| 61 | public | hidden | member | `proxy` | **allow** | `200` | yes | — | `allowed` |
| 62 | public | hidden | member | `download` | **allow** | `200` | yes | — | `allowed` |
| 63 | public | hidden | member | `search` | **allow** | `200` | yes | — | `allowed` |
| 64 | public | hidden | member | `addons` | **allow** | `200` | yes | — | `allowed` |
| 193 | private | active | anonymous | `proxy` | **deny** | `404` | no | — | `version_visibility` |
| 194 | private | active | anonymous | `download` | **deny** | `404` | no | — | `version_visibility` |
| 195 | private | active | anonymous | `search` | **deny** | `404` | no | — | `version_visibility` |
| 196 | private | active | anonymous | `addons` | **deny** | `404` | no | — | `version_visibility` |
| 201 | private | active | non-member | `proxy` | **deny** | `404` | no | — | `version_visibility` |
| 202 | private | active | non-member | `download` | **deny** | `404` | no | — | `version_visibility` |
| 203 | private | active | non-member | `search` | **deny** | `404` | no | — | `version_visibility` |
| 204 | private | active | non-member | `addons` | **deny** | `404` | no | — | `version_visibility` |
| 205 | private | active | member | `proxy` | **allow** | `200` | no | — | `allowed` |
| 206 | private | active | member | `download` | **allow** | `200` | no | — | `allowed` |
| 207 | private | active | member | `search` | **allow** | `200` | no | — | `allowed` |
| 208 | private | active | member | `addons` | **allow** | `200` | no | — | `allowed` |
| 241 | private | hidden | anonymous | `proxy` | **deny** | `404` | no | — | `version_visibility` |
| 242 | private | hidden | anonymous | `download` | **deny** | `404` | no | — | `version_visibility` |
| 243 | private | hidden | anonymous | `search` | **deny** | `404` | no | — | `version_visibility` |
| 244 | private | hidden | anonymous | `addons` | **deny** | `404` | no | — | `version_visibility` |
| 249 | private | hidden | non-member | `proxy` | **deny** | `404` | no | — | `version_visibility` |
| 250 | private | hidden | non-member | `download` | **deny** | `404` | no | — | `version_visibility` |
| 251 | private | hidden | non-member | `search` | **deny** | `404` | no | — | `version_visibility` |
| 252 | private | hidden | non-member | `addons` | **deny** | `404` | no | — | `version_visibility` |
| 253 | private | hidden | member | `proxy` | **allow** | `200` | no | — | `allowed` |
| 254 | private | hidden | member | `download` | **allow** | `200` | no | — | `allowed` |
| 255 | private | hidden | member | `search` | **allow** | `200` | no | — | `allowed` |
| 256 | private | hidden | member | `addons` | **allow** | `200` | no | — | `allowed` |

<!-- END GENERATED: decision-table -->

## Reading the decision from outside

Documentation responses carry `X-DocUp-Decision`, naming the outcome, the
reason code, the rule position that decided it and the leaf that satisfied it:

```
X-DocUp-Decision: allow:allowed;rule=3;by=binding
X-DocUp-Decision: deny:version_visibility
X-DocUp-Decision: challenge:credential_rejected
```

The reason codes are a fixed vocabulary, one per conjunct of the decision. They
name **which check refused** and never what exists — `project_visibility` is
true of every path on a guarded project, including the thousands that do not
exist.

Whether the header is *sent* is another matter, so **an anonymous 404 carries no
decision header at all.** An unknown hostname, an unknown version or language,
and a refusal of a private project or version all get one identical 404 — same
headers, same cache class (`private, no-store`), same body — with
`X-DocUp-Resolver: notfound`. If the refusal said `deny:project_visibility`
where an unknown hostname says nothing, the difference would tell anyone which
hostnames and version slugs exist. To find out why such a request was refused,
use the policy simulator, read the access-decision log, or raise the log level
to `debug` and look for `docup.serving.concealed` under the response's
`X-Request-Id`. A 401 challenge and a 403 still carry the header, and a refusal
inside a public version still names its reason in `X-DocUp-Resolver`.

### The whole vocabulary

There are 16 codes, and this is all of them. If you read one that is not here, the
page is out of date and that is a bug — the list is asserted against the
enumeration the application decides with, so it cannot drift silently.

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

Two inputs are not codes of their own, because they are part of the reader's
identity rather than a separate check, and both are worth knowing about when a
refusal surprises you:

- **The reader IP allowlist.** A requirement can name a network, and it is
  evaluated per request against the IP the edge reports — so a session that
  worked this morning is refused from a different network this afternoon, with
  `requirement_unsatisfied`. 🛑 A requirement that an IP allowlist *alone*
  satisfies is refused when you save it: an address is not an identity.
- **Time.** A grant, a share link and a break-glass window all expire, and the
  decision reads the clock at request time rather than at sign-in. An expired
  share link is `scope_mismatch`; an expired grant removes the leaf that
  satisfied the requirement.

Denials and challenges are also recorded individually in `access_decisions`,
kept for 90 days. Allows are aggregated to one row per session, version, hour
and surface, because a reader opening a page with sixty assets authorises sixty
times and sixty rows per page view is the shape that makes an access log
unaffordable and then switched off.

Each denial and challenge row names the reason, the rule, the policy generation
it was evaluated under and the identity provider binding the reader came
through. It also keeps the `X-Request-Id` the reader was shown, so a reader who
quotes it can be matched to the decision. The client is recorded as a browser
family (`chrome`, `script`, `crawler` and so on) and as its address keyed with
the day's salt, never as the address itself. The query is in the operations
guide, under "Following one request through three processes".

## Then check that you were right

Everything on this page is what DocUp decides. Whether it decides what you
*meant* is a different question, and [Proving who may read
it](assurance.md) is how you answer it: the policy simulator asks this same
function "as this identity, on this URL" and reports the rule that decided, and
the nightly linter tells you when an edit changed what a rule can do.

Read it before you trust a policy. First-match-wins is not what anybody writes
by accident, and a rule that reads as a restriction can admit anybody.
