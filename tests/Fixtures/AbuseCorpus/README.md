# The abuse corpus

A permanent, append-only library of hostile inputs. Authored in Phase 00 **before** any
production code, so that later phases append cases rather than inventing attacks under
time pressure (§9.4).

## The rules

1. 🛑 **Append only.** A case is never deleted and never weakened. If a case is wrong,
   add the corrected case and mark the original `superseded_by`. The corpus is evidence;
   shrinking it destroys the evidence.
2. **Every case names the requirement it defends.** A case with no `defends` field cannot
   be reviewed, because nobody can tell what a pass means.
3. **Every case states its expected outcome precisely** — a status code, a stable error
   identifier, or `reject`. "Should fail" is not an expected outcome. Where the rule is
   about what a response names, the outcome is the URL the response must not contain,
   written as a path starting with `/` (the `reader` family, `authz-026` and `authz-027`).
4. 🛑 **Security-critical phases must append at least one case** (§9.4). The phases are
   named there: resolver/edge, runner, sandbox, composition, domains, authorisation,
   reader sessions, identity providers, search.
5. **Cases run in CI on every pull request**, in `checks.yml`'s `corpus` job, and again in
   the whole gate on the release pull request (`gate.yml`); they are a release gate at
   Phase 37. Nothing runs them on a push alone. Run the files that call
   `AbuseCorpus::expect` for any change that touches what a case defends.

## Layout

| Path | Contents |
|---|---|
| `corpus.json` | The machine-readable case index. The single source of truth. |
| `saml/build_saml.py` | Emits the malicious SAML assertions from one valid base by named mutation. Generated, not committed, so the mutation *is* the reviewable artefact. |
| `archives/build_archives.py` | Emits the hostile archives (zip-slip, symlink, hardlink, ratio bomb, reserved filenames). Binary, so generated rather than committed. **Reference only** — see below. |
| `../../Support/HostileArchives.php` | The same archives, in PHP. This is the one CI runs. |
| `../../Support/ArchiveWriter.php` | Writes tar and zip headers by hand, because no library will emit a zip-slip entry or a hard link. |
| `../../Support/BrandingHostiles.php` | The hostile SVGs, the GIF/HTML polyglot and the pixel bomb, one method per `builder` name. PHP, for the reason the archive builders are. |

Run `python saml/build_saml.py` to materialise the XML fixtures into `_generated/`, which is
git-ignored.

### 🛑 The archive builders are PHP, not Python

`archives/build_archives.py` was written in Phase 00 and **cannot run where it matters**:
neither the application container nor CI has a Python interpreter, so a corpus that depended
on it would have been a corpus that never ran. `tests/Support/HostileArchives.php` emits the
same fixtures, one method per `builder` name, and `ArtifactIngestorTest` drives every
`archive` case in `corpus.json` through it — failing loudly when the corpus names a builder
that does not exist, because a case without a fixture stops running while the suite still
reports green.

The Python script is kept for inspecting a fixture by hand outside the suite. It is not the
gate. If the two disagree, `corpus.json` and the PHP builders are right.

### The `composition` category was appended after Phase 31

§9.4 names composition among the security-critical phases, and Phase 13 shipped
without a corpus case - which is part of why §8.7.7's read-time half could be
missing for nineteen phases without anything going red. `composition-001` to
`-007` are that debt paid: they are written against the **serving** path, because
the write-time refusals already had tests and it was the read that was never
enforced. One case per reader-facing surface that resolves a path and authorises
a reader - the document proxy, the offline download, the analytics beacon, the
addons payload and §8.12.13's Tier B subrequest endpoint - because the ceiling
was omitted on all five and each omission is observable on its own.
Tier B was withdrawn on 2026-12-16 (RM-279). `composition-007` and `header-009`
stay, because the corpus only grows, and now expect its endpoint to answer 404.

The phase column says `13, 14, 21, 31` and names no phase of its own. The
ceiling is Phase 13's requirement; Phase 14 gave a version more than one mount,
which is what makes a per-mount ceiling mean anything, and deferred the
per-request re-check to Phase 21 in its handover; Phase 21 wrote that re-check
against a reader that had already stopped carrying the field; Phase 31 added the
beacon, which had to honour it too and did not. The cases were written when the
defect was found while reviewing Phase 31. A defect fix does not take a phase
number.

`composition-009` to `-012` follow the same rule. The 2026-12-10 independent
review found the ceiling still optional at the kernel (B-02: the simulator and
the search index asked without it), loosening still able to declassify (B-01)
and organisation-owned components mountable by anybody (B-03), and Phase 40
fixed all three.

## Categories and what they defend

| Category | Defends | Phase that must not regress |
|---|---|---|
| `path` | §8.9.6 byte-canonical path rejection, before any cache lookup | 04 |
| `cache_deception` | §9.3.2, and the two real Read the Docs advisories (§3.3) | 04 |
| `host` | §8.9.3 host resolution order, §8.10.7 confusable rejection | 04, 18 |
| `domain` | §8.12.8 a domain mount's exposure override refused at write time, on the one write path every caller shares; §8.10.20 one privacy level on a shared hostname, compared on what a reader with no credential gets, on every path that adds a mount, with a refused mount leaving nothing behind; §8.1.5's single-origin refusal on the same paths | 18, 40 |
| `archive` | §8.8.2 the single `ArtifactIngestor`, §8.4.5 the output contract | 03 |
| `redirect` | §8.11.3 cycle detection, §8.11.4 regex containment, §8.11.2 all six kinds being creatable — a derived target is not a literal edge | 20 |
| `config` | §8.4.9 out-of-sandbox parsing under hard caps | 09 |
| `saml` | §8.12.18 framework-enforced protocol validation | 25 |
| `git_url` | §8.3.4 protocol and SSRF rejection | 05 |
| `egress` | §8.3.4 and §8.3.9 the one outbound HTTP client: a host libcurl would rewrite after the pin, refused before any lookup | Medium review (RM-579) |
| `header` | §8.9.5 inbound header stripping, §8.9.4 no trusted resolver | 04 |
| `runner` | §8.5.13 the typed run specification and fixed argv template, §8.5.7 credential separation, §8.5.21 log caps | 06, 07 |
| `provider` | §8.12.4 the installation-scope narrowing, §8.12.18 framework-enforced protocol validation, §8.12.19 the binding lifecycle, §8.12.23 the disclosure boundary | 23, 26b |
| `branding` | §8.14.2 the token grammar, §8.14.3 structured chrome content, §8.14.8 no tenant code below installation, §8.14.11 the asset pipeline, §8.14.13 email slots, §8.14.16 frame-ancestors | 27 |
| `preview` | §8.20.1 containment by construction and the `no-store`/`noindex` guarantee, §8.20.2 and §8.5.10 credential and egress withholding for fork **and pull-request** builds, §8.7.7 the component ceiling surviving a clone | 32 |
| `composition` | §8.7.7 the component ceiling re-evaluated after mount matching, and a loosening that unpublishes the versions it would declassify, §8.7.8 an organisation-owned component mountable only with a grant, §8.7.19 the primary mount's claim on offline formats, §8.15.2 derived surfaces authorised identically to the HTML, §8.12.13 the Tier B subrequest that gates the files, §8.12.25 the policy simulator asking with the ceiling serving asks with, §8.16.6 the search index taking the ceiling from the published manifest, §8.7.21 the composition document naming only what the reader may read, through the mount that serves it | 13, 14, 21, 31 |
| `portability` | §8.21.1 the import that must not invent a recipient for an invitation, §8.21.2 the subproject alias Read the Docs allows and §8.2.6 refuses, §8.21.3 the bundle's collision policy and its traversal and digest refusals, §8.21.4 the exit path that enforces no access control at all, §8.10.4 the domain claim that travels without its proof and cannot choose a kind that skips it, §12.3 the one access decision an exporter must not restate | 34 |
| `api` | §8.2.3 team membership as an input to a mount decision, §8.5.12 a component variable that would reconfigure the sandbox, §8.5.25 a secret declassified by a flag, §8.7.8 the owning team a deletion would erase, §8.10.22 a per-domain header that would split a response or override a serving decision, §8.11.2 a redirect target the organisation has not proven, §8.13.6 the token scope compared on every request, §8.18.1 the catalogue event nobody produces and the one fact under two names, §8.18.2 the subject-addressed event that must not widen to owners, §8.18.3 the channels an event may not leave over and the chat integration that would have been a second egress path, §8.18.4 the four senders that each chose their own recipients and the digest that outran an unsubscribe, §8.18.5 the SMTP refusal that could fail a build or vanish, §8.19.1 the resource floor's 404 and 422 contracts, the undeclared response field a subset check would publish and the second presenter that drifts in silence and the capability reachable only by clicking, the first-run wizard that granted no role so nobody could create the first organisation and hashed with the wrong driver so it could not create an account at all, §8.19.2 scoped bearer authentication with its documented limits and the mint and rotation clamps against the acting credential rather than its holder, §8.19.4 the signed outgoing webhook with its rotating secret and its queue payload, §8.19.7 the five read commands with no machine-readable output and the inventory that goes stale in the direction nobody tests, §8.20.2 a preview version named in a domain mount's version scope | 33 |
| `data_protection` | §8.22.1 the daily anchor that is worthless unless the second store is somewhere the database cannot reach, §8.22.6 the recovery window the operator may not disable, §8.22.7 the column classification an export is verified against rather than asserted from, §8.22.8 the one retention table and the permanent suppression a sweep must not resurrect, §8.22.9 the erasure that must survive being run twice, §8.22.10 the security flag that may not default open, §8.22.11 the three different .env grammars one registry replaced, §8.22.12 the telemetry payload whose key set is closed, §8.5.14 the image-pinning promise that had no reader | 35 |
| `account` | §8.13.4 an invitation grants no more than its inviter may, §8.13.5 an e-mail change that waits for the new address and a fresh step-up, §8.13.3 a password-reset answer that is the same whether or not the address has an account, §12.1 the organisation's last administrator kept on every surface | 42, 48 |
| `sandbox` | §8.5.9 trust zones, §8.5.12 the build network's isolation, §8.5.13 the typed run specification, §8.5.14 image pinning, §8.5.18 the quotas a build may not raise | 07, 41 |
| `buildlog` | §8.5.17 and §8.5.21 the build log's redaction and caps, §8.5.22 its retention, §8.13.6 who may read it | 06, 08 |
| `authz` | §12.2 and §12.3 the one access decision, §8.12.7, §8.12.20 and §8.12.23 what it is asked and what it may disclose, §8.2.2 the 404 for everything a reader may not see | 21, 40 |
| `reader` | §8.12.9 to §8.12.15 reader sessions, grants and the cross-domain hand-off, §8.12.21 the reader's view of search, §12.4 the decision's cache | 22, 43 |
| `oidc` | §8.12.1, §8.12.5 and §8.12.6 the OpenID Connect binding, §8.12.18 protocol validation by the library, §8.13.7 the session it starts | 24 |
| `policy` | §8.12.22 containment, §8.12.25 the policy simulator, §8.13.4 MFA enforcement, §8.12.6 and §8.12.19 what a binding may grant | 26a |
| `addons` | §8.15.1 to §8.15.5 the addons payload and the flyout, §8.9.4 and §8.9.6 the serving path they share, §9.3.5 their cache directives | 28 |
| `search` | §8.16.3 to §8.16.12 the index and the query surfaces, §8.12.21 what a reader's search may name, §9.3.5 its cache directives | 29, 30 |
| `logging` | §8.5.21 log caps, §8.12.16 the credentials a log must not carry, §15.1 the operator's logs | 05, 36 |
| `gc` | §8.8.9 garbage collection of artifacts still referenced, §20.3 the retention table | 03, 35 |
| `index` | §8.2.7 and §8.9.1 the reserved names and the URL grammar, §8.11.6 the generated indexes, §8.12.23 what an index discloses | 04, 20 |
| `firstrun` | §8.1.3, §8.1.9 and §15.2 the first install, §8.22.1 its audit anchor, §20.4 the unsafe flags it must refuse | 44 |
| `provenance` | §15.6 the release's attestation, verified for the type it claims | 36 |
| `webhook` | §8.19.3 the signed incoming webhook | 33 |
| `mcp` | §8.24.2 to §8.24.10 agent access over MCP, §8.16.6 the search ceiling it shares | 50 |
| `oauth` | §8.24.8 to §8.24.12 the OAuth sign-in agents use | 50 |

### Phase 05 restated the `git_url` expectations

`git_url-001` to `-008` were authored in Phase 00 and say only `reject`, which rule 3
asks us to improve on: an expected outcome is a status code or a **stable error
identifier**. Phase 05's exit criteria require five named vectors — `ext::sh -c id`,
`file:///etc/passwd`, a `169.254.169.254` host, a TTL-0 rebind target and a redirect into
private space — to be refused **with distinct errors**, and `reject` cannot tell five
controls apart. One surviving control would keep all five cases green while four had
regressed.

`git_url-009` to `-017` therefore restate those vectors against the exact
`App\Source\SourceRejection` identifier each must produce, and add the encodings a deny
list written in dotted quads does not recognise (IPv4-mapped, NAT64). The originals are
kept, per rule 1: they are coarse, not wrong, and they still pass.

One note in the corpus points at the wrong case: `provider-013`'s note says "compare
`git_url-016`", but the IPv4-mapped address against the egress deny list is
`git_url-014`; `-016` is credentials in a URL. The corpus is append-only, so the
correction is recorded here rather than made there.

### Phase 06 added the `runner` category

Six cases covering the build pipeline's own attack surface: a `build.os` value
carrying extra `docker run` flags, a command argument spelled like a flag, control
characters in argv, a run specification asking for a credential in the build stage, the
`post_checkout` credential probe that is Phase 06's own exit criterion, and the §8.5.21
log caps.

🛑 Two of them are **not** "reject" cases, and the distinction is the interesting part.
`runner-002` asserts a flag-shaped argument is accepted *as an argument* and lands after
the image, where Docker does not read it — refusing every argument that starts with a
dash would break legitimate build commands. `runner-006` asserts a 12 MB log is **capped
rather than failed**: a chatty generator has not done anything wrong, and turning
verbosity into a build failure would be worse than a truncated log.

`runner-005` runs in the `runner` container rather than the application one, because
§8.5.13 keeps the Docker client out of every other image — a test that could drive
containers from the application container would itself be evidence the separation had
been lost.

### Phase 25 restated the `saml` expectations, and the corpus became a gate

`saml-001` to `-014` were authored in Phase 00 and say only `reject` — the same
shortcoming Phase 05 found in `git_url`, and here it matters more, because §17 makes
this category a **release gate**: "adding a case that passes incorrectly fails CI."

`reject` cannot tell fourteen controls apart. One surviving control would keep every
case green while thirteen had regressed, which is exactly what "passes incorrectly"
means. So `saml-015` to `-035` restate each vector against the exact
`App\Auth\Providers\Saml\SamlRejection` identifier it must produce, and
`tests/Feature/Saml/SamlCorpusTest.php` enforces four things a review cannot:

1. every `expect` is an identifier the enum really has, so a rename breaks the build
   rather than orphaning a case;
2. **a case numbered above the originals may not say `reject`** — "do not weaken a
   case" is not "may stay coarse for ever", and the boundary is where Phase 00 ends;
3. every case names a proof that exists, and every proof a case;
4. §17's seven named failures are each proved **at the route**, because an audit event
   is something an HTTP request raises — a controller that swallowed the reason or
   recorded one shared action would keep an exception-level test green.

The originals are kept, per rule 1: they are coarse, not wrong, and they still pass.
Each original and its restatement share one proof, because they are one vector asserted
at two precisions.

🛑 Five of the twenty-one are **new vectors**, not restatements, and each came out of
building Phase 25 rather than out of a list:

- `saml-018` is the second signature-wrapping variant. `saml-003` hides the real
  assertion and leaves the read element unsigned, so it is correctly a
  `signature_missing` — the *wrapped* report needs an attack that keeps the signature
  valid and misdirects its reference. Two variants, two outcomes; reporting either as
  the other would tell an operator they were being attacked in a way they were not.
- `saml-027` is entity expansion with **no external entity**, which a network-level
  defence does not see at all.
- `saml-031` and `-032` are a multi-tenant identity provider signing for several entity
  ids with one key: the certificate then proves "this provider" and not "this tenant",
  so `<Issuer>` is checked on the Response *and* the Assertion. The two elements are
  separately signed and therefore separately forgeable.
- `saml-033` to `-035` are the exchange rather than the document: a forged `RelayState`,
  the same response POSTed twice, and one exchange's assertion presented with another's
  `RelayState`.

### Phase 26b added ten `provider` cases, and two of them are not attacks

🛑 **Eight are.** Four come from the two authentication bypasses this phase
closed, and both are bypasses of a *default configuration* rather than of code:

- `provider-014` — nginx's `ssl_verify_client optional` forwards
  `$ssl_client_escaped_cert` **even when verification failed**, and the issuer DN
  is a field in a document the attacker wrote. The verdict header is mandatory
  because of this, not as hardening.
- `provider-015` — a terminator that sets its identity header only for an
  *authenticated* reader passes an unauthenticated reader's own header straight
  through. oauth2-proxy's default, and a one-curl bypass.
- `provider-016` — `header_up +X-Foo` **appends**, so a conditional terminator
  lets a client's value through beside the operator's. Taking the first of two is
  choosing between them on an ordering nothing guarantees.
- `provider-017` — the disclosure boundary in the *other* direction: an
  unparseable certificate must be `unsatisfied`, never `rejected`, because a
  terminator forwards headers on every request and one wrong `rejected()` turns
  every private 404 into a 401.

Three more are the directory's: `provider-018`, `provider-019` and
`provider-020` — the username oracle, the empty-password anonymous bind, and the
ambiguous `uid`. `provider-021` is the mixed-case attribute name that made every
group arrive empty.

🛑 **And two are not attacks at all**, which is a deliberate widening of what
this corpus holds. `provider-022` is an installation-scoped binding that could
not provision a reader, and `provider-023` is a CSRF exemption that named the
wrong class and exempted nothing. Neither is something an attacker does; both are
a control written at one end with nothing at the other honouring it — the shape
this phase found six times. A corpus that only held attacks would have no room
for the defect class that produced most of them.

Rule 3 still holds for all ten: each names a status code or a stable identifier.
Two vocabularies were **declared** rather than described in prose for this
— `LdapRejection` and `MtlsRejection` — so a case naming an outcome that no
longer exists fails CI instead of reading as plausible.

### Phase 27 added forty `branding` cases, and nine of them are not rejections

🛑 **Those nine are the interesting part**, and they are why this category needed
two declared non-rejection outcomes rather than one coarse `reject`:

- `branding-019` — an announcement carrying a `<script>` and an `onerror` image
  is **sanitised**, not refused. §8.14.3 gives the announcement "a tiny
  inline-tag allowlist", so the emphasis survives and the script does not.
  Refusing the whole announcement would be easier to implement and would mean
  every tenant whose rich-text editor emitted a stray tag got an error they
  could not act on.
- `branding-023`, `-024`, `-027` to `-030` — an SVG logo carrying script, an
  event handler, a `foreignObject`, an external `<use>`, a SMIL `animate`
  writing `href`, or a `style` attribute with a remote `url()` is
  **sanitised**. §17's own criterion is "sanitised **and renders**", so a case
  asserting a refusal would assert the opposite of the requirement.
- `branding-032` — a GIF whose bytes continue into an HTML document with a
  script is **accepted**. §8.14.11 re-encodes rather than inspects, so the
  stored bytes are a PNG DocUp wrote from pixels and the attacker's bytes are
  simply not in it. The test asserts that of the **stored** file, which is what
  the claim actually is; asserting only that the upload succeeded would pass for
  a pipeline that stored the polyglot verbatim.
- `branding-039` — an email slot carrying raw HTML is **accepted** and inert.
  §8.14.13 is "Markdown with HTML **disabled**", and disabled means the text is
  escaped before any construct is matched, so by the time a pattern runs every
  `<` is already `&lt;`.

🛑 **And three are refusals where the rest of the pipeline sanitises**, which is
the one asymmetry worth understanding. `branding-025` (a DOCTYPE declaring an
external entity), `branding-026` (entity expansion with no external entity) and
`branding-031` (an HTML root element) are refused outright, because a DOCTYPE
acts on the **parser** — upstream of any allowlist — and a document whose
meaning depends on a declaration DocUp refuses to expand is better refused than
silently reinterpreted.

Rule 3 holds for all forty: each names an exact `App\Branding\TokenRejection`
value or one of the two declared outcomes, `sanitised` and `accepted`.
`BrandingCorpusTest` enforces four things a review cannot — every `expect` is an
outcome that exists, every case names a `subject` the test has a driver for,
every `builder` a case names exists, and every case produces what it claims.

🛑 One case records a mistake rather than an attack. `branding-040`'s first draft
used `scheme.default` at mount scope and was **wrong**: §8.14.1 gives that token
*version* depth, and a version is deeper than a mount, so the write is correctly
allowed. The case now uses `security.frame-ancestors`, which §8.14.16 makes per
project — and the note keeps the error, because a depth check has two directions
and it is easy to test only one.

## Adding a case

Append to `corpus.json`. Give it the next free `id` in its category, name the requirement
in `defends`, and state `expect` as a status code or a stable error identifier. If the case
needs a binary or XML artefact, add the named mutation to the relevant builder rather than
committing the artefact.

### Phase 32 added twenty-four `preview` cases, and nine of them record defects that shipped

§9.4 names *composition*, *domains* and *resolver/edge* among the security-critical
phases, and Phase 32 touches all three.

Seven cases describe controls that were designed in: containment by omission from the
routing snapshot (`preview-001`), `no-store` decided from the version rather than the
host (`-002`), the preview apex refusing a hand-mounted project (`-003`), a slug taken
from the pull-request number so a contributor-chosen branch name cannot move
`HostMatcher`'s `--` boundary (`-004`), the component access ceiling copied verbatim
through the clone (`-005`), and "unknown means fork" on both the provider adapters
(`-006`) and DocUp's own generic contract (`-007`).

🛑 **Five record defects that existed in committed code**, which is what makes them
worth keeping rather than embarrassing:

- `preview-008` — §8.5.10 says "Fork **and pull-request** builds MUST receive no
  secrets at all" and the implementation tested `from_fork` alone, so a pull request
  from a branch of the repository itself — the common case — ran with the
  organisation's git credential and every component variable.
- `preview-009` — §8.5.10's "egress force-downgraded to the allowlist" was implemented
  for neither forks nor pull requests, so an installation declaring `open` gave
  unreviewed code the whole internet. Reachable without a single secret.
- `preview-010` — re-pointing a preview past a widened base left the previous, narrower
  manifest as the published pointer, serving it at the new access level until a
  replacement build published and indefinitely if that build failed.
- `preview-011` — the affected mount was pinned by **ref**, and a ref name is namespaced
  to a repository. A fork pull request from a branch called `develop` resolved the base
  repository's own `develop`: a preview that built, looked right, and showed a reviewer
  content the contributor never wrote. The contributor chooses the branch name, so the
  collision is theirs to arrange.
- `preview-012` — Gitea's `deleted` action was unmapped, leaving a deleted pull
  request's preview with no possible terminal event and therefore no retention clock.
  Repeat to accumulate artifacts nothing will ever reclaim.

Two more defend the delivery path rather than the lifecycle: §8.20.3's fan-out cap
(`preview-013`), which an outside contributor reaches by opening one pull request
against a widely mounted component, and the repository cross-check on the
pull-request path (`preview-014`) — a verified signature proves the sender holds the
integration's secret, not that the payload describes that integration's repository.

`preview-015` is §8.20.4's retention, which a redelivered `closed` would otherwise
extend for ever — a rolling seven days that the sender controls with no privilege
beyond the webhook the integration already trusts.

§8.20.5 added seven more, and they are a different kind: **the requirement itself
makes their failures invisible.** "Degrading gracefully — never failing a build —
when a provider's API rate limit is hit" means every error on this path is
swallowed by design, so a wrong string, a wrong path or a wrong classification
produces no symptom anywhere except an audit row nobody is reading.

- `preview-016` — **a shipped defect.** The first implementation tested for 429
  alone. GitHub's primary and secondary limits arrive as **403** with
  `x-ratelimit-remaining: 0`, so a rate-limited installation was told its
  credential had been rejected — and the operator's response to that is to
  rotate a token that was working.
- `preview-017` — the bound on that fix, and the reason it is not simply "any
  403". A revoked token is a 403 too, with quota remaining; classifying it as a
  rate limit means a genuinely broken credential never reaches anybody, which is
  the worse of the two mistakes because a rate limit clears itself.
- `preview-018` — an unreachable provider API must not fail the delivery. A
  self-hosted provider behind a VPN the application container cannot see is an
  ordinary operator mistake whose cost here would be that no preview is ever
  built.
- `preview-019` — five providers, five status vocabularies. GitHub's `failure`
  sent to GitLab, which wants `failed`, is a 400 the requirement obliges us to
  swallow: the feature then does not work for that provider, silently, with every
  test green.
- `preview-020` — one comment edited, not one per push. GitHub's edit path has no
  issue number in it and the plausible alternative is a 404, which degrades
  silently; thirty pushes would leave thirty comments and no error.

Two defend §8.20.1's host, which round one contained without ever provisioning:

- `preview-021` — project slugs are unique **per organisation**, so two tenants
  want one `docs--pr-41` hostname. The trap is the `domains` row's state:
  `canServe()` lets an installation-owned host serve while `pending`, and
  §8.10.5's unique index is carried by `claimed_host`, which is NULL exactly
  while a row is unproven — so the consistent-looking choice would have left two
  tenants servable on one hostname with the loader picking by row order.
- `preview-022` — **a shipped defect.** The containment runs one way only:
  previews are filtered out of documentation hosts, and nothing filters
  documentation out of a preview host. Round one created no mount at all, so this
  was unreachable until the provisioning existed; with a mount and no
  `version_scope` the pull request's domain also serves the project's production
  version.

And one defends §8.5.10's trust boundary, which §8.7.9's build reuse crossed:

- `preview-023` — **a shipped defect, and the worst of the phase.** The content
  key covered component, commit, configuration digest, environment digest,
  pipeline version and mount path, and not the trust level. An untrusted build
  receives *no* component variables (§8.5.25, "regardless of the `public`
  flag"), so it emits different bytes — while the key asserted the bytes were
  identical and `reusableBuildFor()` acted on that assertion. A preview of a
  branch reaching `published` first meant the production documentation served
  the variable-free build. The inverse is a disclosure rather than a
  defacement: a trusted build with a variable's value in its HTML, reused for a
  preview of a fork, hands that value to whoever opened the pull request. It
  was widened by the very commit that fixed §8.5.10's pull-request half — until
  then only a fork reached the untrusted branch, which is a narrower population
  than *every pull request*. Found by review, not by a test, which is the
  honest record: the fix has four tests now and had none then.

And one defends §8.20.5's own signal, which the first implementation posted once and never updated:

- `preview-024` — **a shipped defect.** The announcement happened at
  *delivery* only, when the build had merely been enqueued, so `pending` was
  the honest state then and nothing ever said otherwise. The check sat at
  `pending` until the contributor pushed again. A signal that only ever says
  "working" is worse than no signal, because it looks like information.
  Invisible to the suite because every test called the announcer directly, so
  all of them passed with nothing calling it on completion — the same shape as
  `preview-022`'s unreachable mount and `wantsBuild()`'s missing caller, which
  makes three in one phase. The fix must also decline to announce for
  `superseded` and `skipped`, or a late-settling older build writes `pending`
  over a newer build's `success` and the check goes backwards.

Each of the twenty-four maps to a named test in `PreviewCorpusTest`, which fails when a case has
no proof and when a proof names a method that no longer exists. That is the device
`PolicyCorpusTest` established in Phase 26a, and §18.23's applied consequence requires
it of every phase §9.4 calls security-critical.

### Phase 33 opened the `api` category, and its first three cases all record one defect

§9.4 names *authorisation* among the security-critical phases, and the API surface is
where authorisation is reached with a credential rather than a session.

`api-001`, `-002` and `-003` are three faces of a single omission: `api_tokens.scope_type`
and `scope_id` were written at mint in Phase 02, recorded in the audit payload, shown to
the operator, and read by **nothing** on any request path for thirty-one phases. That is
the exact state Phase 26b found `cidr_allowlist` in — same table, same consequence, same
shape of fix — and the pattern is worth naming: *a column written by the thing that
creates a credential and read by nothing that uses one is not a control, however
carefully it is validated at the write.*

What hid it is the part worth keeping. `RequireTokenCapability` re-resolves the
**holder's** roles against the addressed project, and a `project_admin`'s role rows are
project-scoped — so a project admin's token really was confined to their own project, and
any test written with that fixture passes. The hole was open only for a holder whose
authority is wider than the token they minted: an `org_admin` narrowing a credential for
one project's CI, which is precisely what least privilege asks them to do. The careful
operator got nothing for being careful, and `ApiTokens::mint()` carried a comment
asserting otherwise.

The three cases are separate because each needs its own gate:

- `api-001` — the capability-gated path, refused 403 `out_of_scope` rather than the
  capability refusal's `forbidden`, because an operator told only "forbidden" widens the
  capability list and is still refused.
- `api-002` — the build state and log pair, which carry no capability middleware at all
  (§8.5.22 makes anonymous access a per-project setting, so the route must be reachable
  without a credential). The scope check lives in `BuildAccess` instead, and answers 404
  so a narrowed token cannot distinguish "in a project you cannot read" from "absent".
- `api-003` — actions **broader** than the scope, which have no project to compare at
  all. 🛑 `project.create` is the trap: it sits in the `project.` namespace while its
  subject is the organisation, because the project does not exist yet.

Round two added three more, and the first of them is a **debt**, not a discovery.
`api-004` is the 422 Phase 32 recorded as owed to this phase, with the risk written down:
*"the risk is that Phase 33 builds the endpoint without the check."* It would have. The
endpoint is the first write path where §10.5's `version_scope` can be set at all, and the
check went into `Domains::mount()` rather than into the controller's validation rules —
because a rule on the endpoint guards one door while the dashboard, the Read the Docs
importer and §8.19.7's CLI stand open, which is this phase's recurring failure shape for
the fourth time.

`api-005` and `api-006` are the two **contracts** the resource floor rests on, and they are
corpus cases rather than ordinary tests because both fail silently in the direction that
leaks:

- `api-005` — absent row, other tenant's row and malformed identifier answer the same
  **bytes**, not merely the same status. §8.2.2 wants "forbidden" and "no such thing"
  indistinguishable, and two 404s with different bodies are distinguishable. The API
  routes carry no `SubstituteBindings` (see `bootstrap/app.php` for why: hoisting the
  API's middleware into the priority list once put `throttle:api` ahead of
  authentication and silently degraded §8.19.2's per-token limit to the anonymous
  per-IP one), so this contract is one trait's to keep rather than the framework's.
- `api-006` — every service refusal is 422 with its stable identifier and **never** the
  exception message, from one renderer keyed on the `Refusal` interface. Sixty `catch`
  blocks is sixty chances to answer 500 instead, and a 500 is what a provisioning script
  retries — so a deterministic refusal would be retried for ever. The interface arrived
  in this phase and the identifiers did not: twenty-odd services had published one since
  the phase that built them, each from an unrelated `\RuntimeException` subclass with no
  common ancestor. An architecture test now requires any throwable in `app/` with an
  `identifier()` method to declare it, and that test immediately found one the author had
  mis-filed as a value object — which is the argument for the rule being mechanical.

Round three added `api-007` and `api-008`, and round three's lesson is that a column with
one writer is still a control with no caller. §8.19.1's floor needed an endpoint for
`project_versions.visibility`; the search for one found that `AutomationEngine` held the
**only** writer and that it did not bump §10.8's `authz_epoch` — so a version made
private went on being readable out of the decision caches for a request at Tier A/B and
for a grant's whole TTL at Tier C. §8.6.3 is written in the exposure direction ("making a
project public must never retroactively expose a version"); read in the **disclosure**
direction it is `api-007`, and that direction had no invalidation at all.

Round four is §8.19.4's outgoing webhooks, and three of its four cases are properties of
the signature rather than of DocUp:

- `api-009` — the body is signed **raw**, so a third-party receiver's whole
  implementation is one `hash_hmac` call. Signing `timestamp.body` the way GitHub and
  Stripe do is a signing string to assemble, and an assembly error fails verification in
  a way that looks like a wrong secret — which is how operators end up disabling
  verification. Replay protection moves inside the signed body as a result, because
  §8.19.4's exponential backoff means a legitimate attempt can arrive eight hours late
  and a receiver enforcing a freshness window would reject exactly those retries. The
  proof is a listener written from the specification sentence that shares no code with
  the application: a test that verified by calling DocUp's own signer would pass for any
  self-consistent scheme, including one nobody else could implement.
- `api-011` — the rotation overlap must **end**. Without one, rotating breaks every
  receiver until a human updates it, so the honest operator never rotates; with one that
  does not expire, a compromised secret signs for ever. It closes by the clock rather
  than by a cleanup job having run.
- `api-012` — two entries in §8.18.1's catalogue carry bearer credentials (an invitation
  token, a reset token), and a webhook destination is a URL an operator typed. The rule
  is asked of the event rather than checked against a list at the fan-out, so a case
  added in a later phase is covered the moment it exists.

`api-010` is the round's shipped defect, and the oldest one this phase has found. A queued
job carrying a UUIDv7 as raw `BINARY(16)` bytes cannot be enqueued **at all** on a driver
that serialises: Laravel `json_encode`s the serialised payload and the bytes are not valid
UTF-8. It shipped in Phase 11 and nothing caught it, because every test of every build
trigger used `Queue::fake()` or the `sync` driver and neither serialises. The
generalisable rule is §18.23's shape once more: **a fake that stands in for a
serialisation boundary cannot witness a serialisation bug.** The suite was green while no
webhook-triggered or scheduled build could be enqueued on the configured `database`
queue.

### Phase 34 opened the `portability` category, and the two defects it found are filed under `redirect`

Eight `portability` cases, and the division between them is worth reading before the
next phase touches either side of it. The export half defends §8.21.4 and §12.3: a
static tree enforces no access control whatsoever, so the only thing standing between
§12.3 and a folder anybody with the archive can read is the exporter's decision about
which versions go in it — and `portability-002` records that the first draft of that
decision read the two `visibility` columns directly instead of asking
`EffectiveAccess`. That expression is right for a project with no reader policy and
wrong from the moment there is one, which is to say it is right on exactly the projects
nobody configures and wrong on the ones somebody did. §4.3/7's sole-call-site test
refused it; `App\Access\PublicReadability` is where the question went instead.

The import half defends §8.21.1 to §8.21.3 and §8.10.4, and three of its four cases are
about what a bundle is: a file somebody can mail. `portability-003` is the sharpest —
carrying `verified_at` or a verification token across an export would turn "I have a
copy of your bundle" into "I may serve your hostname", at precisely the moment it
matters most, because during a migration the host is still pointed at the old provider.
`portability-004` is the same shape one level up: Read the Docs API v3 publishes a
username and no email address anywhere, so an importer that derived an address would be
inventing a recipient for an access grant.

🛑 The two cases that record defects in committed code are `redirect-007` and
`redirect-008`, filed under `redirect` against §8.11.2 because that is the requirement
that must not regress — Phase 34 is where they were found, and, as with the
`composition` cases above, a defect fix does not take a phase number. Two of §8.11.2's
six redirect kinds had never been creatable since Phase 20: `clean_url` and
`html_extension` derive their target from the matched path at serve time, so the stored
`to` is a scope rather than a destination, but the cycle detector was fed every stored
rule as a literal edge and a root-scoped rule is therefore a self-loop. Fourteen phases
passed without noticing because the Read the Docs importer was the first caller that
ever asked for a derived-target rule; every earlier test created `exact`, `prefix` or
`version_agnostic` rules, which do have literal edges and were therefore answered
correctly. **A kind nothing constructs is a kind nothing tests** — which is the same
lesson as §18.23's, arriving from the write side rather than the read side.

`redirect-008` is why the fix is not simply "stop checking derived rules".
`/guide/page.html` → `/guide/page/` → `/guide/page.html` is a real loop that burns the
hop cap on every request under the scope, and the literal cycle graph structurally
cannot see it, because neither rule stores the path it will produce. So the refusal
compares the two scopes rather than the two targets, in both directions, since a prefix
overlap is not symmetric as written — and a disjoint pair stays allowed, because a site
that serves one subtree with extensions and another without is a configuration, not a
mistake.

### Phase 35 opened the `data_protection` category, and three of its twelve cases record committed defects

§9.4 does not name data protection among the security-critical areas. That is an
omission rather than a judgement, and Phase 35 appended cases anyway: this is the code
that decides what personal data leaves an installation, what is destroyed, what cannot
be destroyed without being noticed, and what is sent to a third party at all. Four of
those are irreversible and the fifth is irreversible from the subject's side.

🛑 `data_protection-001` is the only Phase 35 finding that was actively unsafe rather
than merely unfinished, and it is three characters long. `DOCUP_ALLOW_RAW_HTML_BRANDING`
was read as `(bool) config(...)`; Laravel's `env()` casts `true` and `false` but not
`no`, so the value arrived as the string `no`, and `(bool) 'no'` is **true** in PHP. An
operator writing the plainest available spelling of "off" turned **on** the one hatch
that permits unescaped HTML in installation chrome (§8.14.3) — silently, with no banner,
no audit event and no `doctor` finding, because the hatch believed itself closed.
That flag was withdrawn in RM-660 with the raw head HTML it opened, which no page
rendered; the defect belongs to every flag, so the case is now held on
`DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES`.
`data_protection-002` is the same defect pointing the other way: two other readers
compared with `=== true`, which the string `1` is not, so the commonest affirmative in
any `.env` file read as closed. That one failed safe, which is exactly why nothing
noticed it for eleven phases. **Three readers, three grammars, and only one of them
wrong in the direction that opens something** — which is the argument for §8.22.11's one
registry, made by the codebase rather than by the specification.

`data_protection-004` is the third, and it is a different shape: `config/builds.php` had
stated since Phase 06 that `doctor` reports an unpinned build image and that §20.4's
`DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES` is what a production installation needs in order
to boot that way. Neither half existed. Nothing reported pinning, nothing refused to
boot, and the flag had **no reader anywhere in the codebase** until the registry went
looking for the five readers it expected to find. A §20.4 entry that permits something
nothing forbids is the same defect as a §20.3 retention period nothing enforces, and this
phase found that shape twice.

The nine anticipated cases divide into two halves worth keeping apart. Five are about
promises that must survive being tested rather than read: an export verified by walking
the classification (`-007`), an erasure that works the second time because the
replacement value is derived per subject rather than constant (`-008`), a security flag
declared open and refused as a **rule** rather than by a list of today's flags (`-009`),
a telemetry payload whose key set is asserted **closed** so a later phase adding a field
has to change the test (`-010`), and a recovery window that purges with every
operator-facing switch turned off (`-011`).

Four are about the audit anchor, and `data_protection-006` is the sharpest case in the
category. §8.22.1 requires daily signed anchors, and a signed anchor stored only in the
database proves nothing whatsoever against an adversary who holds the database: they
rewrite the events, re-chain them, and re-sign the anchor. The entire value of anchoring
is the second store being somewhere the database cannot reach — so `audit:verify`
compares the two stores in both directions, and reports the four disagreements it can
see (a broken digest chain, an anchor absent from the digest, two heads that differ, an
anchor absent from the database) as four distinct failures rather than one, because they
are four different incidents and the operator's next step differs for each.
`data_protection-005` is the cheapest attack on an append-only file — delete a line —
and the reason the digest carries its own per-line `prev` hash.

`data_protection-012` is the one case here that defends a user against the product's own
tidiness. A retention sweep that deletes a permanent unsubscribe re-subscribes somebody
who asked never to be mailed again: data minimisation undoing consent. The rule "delete
old rows" is correct for every other class in §20.3 and the one place it is wrong looks
identical from the purge job's side, which is why the exception lives in the table with
its reason beside it rather than in the job.
### Phase 36 opened two categories, and neither one has an attacker in it

`logging` and `gc` are both about the product harming its own operator, and
they divide cleanly by direction.

The two `logging` cases are the only ones here where a **log line is the
weapon** rather than the record. `logging-001` is an exfiltration: PHP records
every stack frame's argument values when `zend.exception_ignore_args` is off,
which it is on this image, so an exception thrown one frame away from the
credential vault carries the token in `getTrace()[n]['args']` — and
`getTraceAsString()` truncates it to fifteen characters, which is still enough
to confirm a guess. The remedy is structural rather than a pattern match: the
redactor rebuilds the trace from file, line, class and function and never reads
`args` at all. Writing that case is what found the defect it records. Phase 05's
original remedy had replaced the whole exception with its message, which was
safe, correct about the leak, and discarded **every stack trace DocUp wrote for
thirty-one phases** without anything ever failing. `logging-002` runs the other
way: a newline in an attacker-controlled `X-Request-Id` writes forged records
into the operator's aggregator, and the value is refused outright rather than
sanitised — a cleaned value matches nothing in the caller's own search, which
is the only thing that field is for.

The four `gc` cases are a different and rarer shape: **a collector that is
wrong quietly**. None of them involves an adversary at all, none produces an
error anywhere, and that is the whole reason they are in a corpus. Three delete
bytes somebody still needs while reporting a healthy run; the fourth deletes
nothing for ever while reporting a healthy run.

`gc-002` is the case that justifies the design. Liveness is a property of
pointers that **move while you are looking**, so a build unreferenced at the
instant the collector reads the table can be the published build a millisecond
later. The failure is the worst available — a successful publish that 404s —
and it is not reproducible on demand, so it would be filed as an intermittent
edge bug rather than as data loss. `gc-001` is the reference that bypasses
manifests entirely, and it carries a second trap underneath the first: a
`pinned_build` selector is UUID **text**, because it is operator-facing YAML,
while every liveness set is keyed by raw `BINARY(16)`. Comparing the two without
converting finds no pins at all and looks exactly like a collector that checked.

`gc-003` defends data against a configuration change: lowering the quarantine
grace must not shorten a grace already granted, because whoever lowers it has
no idea what is currently in quarantine. `gc-004` is the cheapest to get wrong
and the hardest to notice — `firstOrCreate` rather than `updateOrCreate`, one
method name. Refreshing `marked_at` on a repeat observation restarts the dwell
every night, so nothing is ever swept, for ever, while the nightly report shows
a healthy mark count. The symptom is a disk that fills up over months.

### `index` — four cases, and one of them was live in production for thirty-five phases

§8.2.7's project index is the installation's statement of **what exists
publicly**, which is a stranger-facing claim and therefore a corpus category.

`index-001` and `index-002` are the two ways the filter is got wrong, and
neither is a leaked name. The first is a **count**: a listing that filters
correctly and then prints "showing 1 of 4" has told a stranger there are three
things here they cannot see, which is the fact the filter existed to withhold.
§8.2.7 says the absence must be "indistinguishable from non-existence", so the
page is built without ever being given the second number — there is nowhere to
put it. The same case covers the lattice, because a filter written as
`!= 'members'` passes a test that only checks `members`, and the bug it leaves
is a project at `authenticated` published to the world: the one level whose
name suggests to its owner that a reader has to sign in for something.

`index-002` is the subtler one, and it is the case a product request will
eventually argue with. "Show me my projects on the landing page" is reasonable;
it is also forbidden here, because §8.12.23 makes this index decide whether a
private resource answers 401 or 404 — "the resource's existence is already
public, because the project appears in the visibility-filtered index of
§8.2.7". An index that grew when a member signed in would make that choice vary
by principal, which §8.9.4 and §8.12.24 each spent a phase establishing it must
never do. So `PublicProjectIndex::entries()` takes **no principal**: not a flag
defaulting to false, no parameter at all.

🛑 `index-003` is not a hypothetical, and it is the most useful case in this
file. Laravel ships `public/robots.txt` containing `User-agent: *` and a bare
`Disallow:` — "crawl everything" — and FrankenPHP's `php_server` serves an
existing file from the document root **before PHP is reached**. That single
static file answered every `robots.txt` request on every host of the
installation and shadowed §8.11.6 completely: the preview hosts and serving
aliases that are *required* to say `Disallow: /` were saying the opposite, from
Phase 01 until Phase 36 fetched one through the real web server and read the
`Last-Modified` header.

No test caught it, and no test of that kind could: Laravel's test client goes
straight to the router, so every per-mount `robots.txt` test passed, on the
correct body, while production served the file from disk. It is the same lesson
§8.12.22's containment self-test is built on — some properties are only true of
the deployed stack and have to be fetched to be known — and the guard that
exists now is a filesystem assertion rather than a fetch, because the *cause*
is one file in a directory and that is cheap to check on every run.

`index-005` is `index-003` again, with a name nobody listed. Laravel also
ships an empty `public/favicon.ico`, and the same `php_server` rule meant every
documentation site's own `/favicon.ico` was answered with zero bytes, until
RM-313. Listing a fifth name would only wait for a sixth, so the case holds the
whole document root to an allowlist: `index.php`, `.htaccess` and the
generated `build/`. Anything else is a path
some documentation site will one day need, answered by a file instead of the
resolver (§8.9.1). DocUp's own logo reaches its pages as `data:` URIs for the
same reason. `security.txt` was the last file to go. It answered every
documentation domain, customers' own included, with the installation's
security contact, so RM-314 made it a route on the dashboard and the bare apex.

`index-004` is a maintenance-window case with a security argument rather than
an operational one. A 503 in place of `robots.txt` does not say `Disallow: /`
more weakly: a crawler that cannot read the file may assume nothing is
disallowed. So answering 503 there would invite a crawl of the dashboard — all
credential pages and things behind them — for the length of every window.
`DashboardMaintenance` exempts the route by name alongside the health endpoints
and §15.1's metrics, for a different reason than theirs: those three are exempt
so an operator and an orchestrator can see in, this one because the permissive
failure is a disclosure.


### `firstrun` — three cases, and the shipped stack could not be installed

Phase 36's first exit criterion is "a clean host goes from `git clone` to a
served project in under 15 minutes following the README **verbatim**". The word
verbatim earned its place: walking it found that the shipped stack could not be
installed at all.

`vendor/` and `public/build/` are both gitignored, `deploy/Dockerfile` runs no
`composer install`, and `compose.yaml` bind-mounts the source tree over the
image's `/app` — so a fresh clone has neither, and nothing in any document said
to build them. `php artisan` died on line 10 of `artisan`, before Laravel
existed, at the third documented step. Every maintainer's machine has both
directories from the day they first ran the gates, which is exactly why nobody
had met it.

`firstrun-002` is the half that would have survived a careless fix. The
documentation serving path does not touch Vite, so an installation with no
compiled assets passes every other check, serves documentation perfectly, and
leaves its operator unable to sign in and administer any of it. A blank body is
the worst possible first-run failure because it reads as a broken product
rather than an unbuilt one — so `docup:doctor` now fails on it by name and the
detail carries the command, not the symptom. There is deliberately no
equivalent check for `vendor/`: without the autoloader the command cannot run,
so a check for it could never report, and the README's ordering is the only
thing that can prevent that one.

`firstrun-003` is smaller and the same species. The documented append-only
audit command read the root password from `$DB_ROOT_PASSWORD` in the operator's
own shell, and that variable was not in `.env.example` at all — only a default
inside `compose.yaml`. On a clean host it expanded to the empty string, and
MySQL rejected the connection with an authentication error indistinguishable
from a broken database, at the one step §8.22.1 says cannot be skipped. It now
reads the password from inside the container's own environment, so the operator
never needs to know it and nothing of theirs has to hold it.

None of the three was visible from a working tree. That is the same shape as
§8.12.22's containment self-test and as `index-003` above: some properties are
only true of a **deployed** stack, and a suite that runs inside a built
checkout cannot see any of them. The guards that exist now assert that the
README still *tells you* to do the things that make a clone work — they cannot
prove the install succeeds, which only a clean host can do, and that walk is
recorded in the build log.

### `provenance` — one case about a rule that matches nothing

A signature over an SBOM proves origin and integrity and says nothing about
what the file is for. §15.6 asks for provenance, and provenance is an
attestation: an in-toto envelope with a predicate type that a policy engine can
match on.

`provenance-001` is about the way that goes wrong quietly. `cosign
verify-blob-attestation` without `--type` verifies the envelope's signature and
ignores what the envelope *claims*, so a CycloneDX SBOM attested as SPDX passes
the release gate. The consequence arrives months later, somewhere else: a
policy rule asking "does this release carry a CycloneDX attestation?" matches
nothing — and a rule that matches nothing looks identical, on a dashboard, to a
rule that is satisfied. The release workflow therefore derives the type from
the filename rather than attesting both documents under one type, and passes
`--type` on the verify side as well. One type for two documents is the mistake
that reads as working.

### Phase 37 made the corpus a gate, and found 40 cases nothing ran

The corpus had 397 cases and no one had ever asked whether a case was
*driven*. Phase 37 measured it: **40 cases across seven families — `sandbox`,
`buildlog`, `redirect`, `config`, `runner`, `header`, `host` — were claimed by
no test at all.**

The behaviour was almost entirely covered. `SandboxRefusalsTest` had been
firing a fork bomb at a real sandbox since Phase 07; `ConfigContractTest` had
been refusing the alias bomb since Phase 09. What did not exist was any
connection between a test and the case it defended, and that has two costs.

The first is the obvious one: a case can be appended and never driven, and the
suite still reports green — an attack written down and filed as though it were
defended.

The second had already happened. 🛑 **Four of the six `config` cases expected
identifiers the application cannot produce**: `config.max_depth_exceeded`
against a shipped `config.too_deep`, `config.alias_expansion_forbidden`
against `config.aliases_forbidden`, and both `unknown_property` cases against
what the parser actually answers for a project-scoped key,
`config.project_scoped_key`. They had been wrong since Phase 00. The family
with no driver was the family with the wrong expectations — not a coincidence
but the mechanism, because an expectation nothing reads is a note rather than
evidence.

The six are amended in place per §1.1, each carrying the identifier it was
authored with in its `note`. Nothing was weakened: the attacks are unchanged
and the names they assert are now names that exist.

`CorpusCoverageTest` is the gate. A case is claimed when its identifier
appears literally in a test file, or when a test file enumerates its whole
family — mechanical on purpose, because a gate that needs judgement is a gate
that gets argued with. It also holds the floor under the case count
(`docup.gates.security_critical.corpus_min_cases`, wired into the
`thresholds` CI job that fails when a committed number decreases), refuses a
numbering gap where a case used to be, and generalises to all 30 families the
"expectation names a real identifier" check that had existed for `archive` and
`git_url` alone.

The `corpus` CI job runs every test that defends a case, so a corpus failure
is its own red X rather than one line in a 3,000-test run.

### Phase 38 appended fifteen cases, every one a defect the 2026-12-10 review found in committed code

Phase 38 ("Contain the exposures") is the first phase whose cases are not
anticipated attacks. Each records something an independent review found
**shipped**, so each is the kind of case the Phase 35 section calls the
valuable one. The floor moved from 397 to 412.

| Case | Finding | What it holds |
|---|---|---|
| `runner-007` | S2-01, Critical | A hook that swaps `.docup/build.sh` for a symbolic link out of the workspace is refused. The root runner no longer writes through it. |
| `authz-007` | S1-01 | A share or bearer scope must cover the path even when no policy rule names the leaf that satisfied it (§12.3's last conjunct). |
| `authz-008` | A-01 | `DOCUP_UNSAFE_SINGLE_ORIGIN=true` stops private documentation being served behind reader credentials, as its banner said it did. |
| `reader-009`, `reader-010`, `reader-011` | S1-11, S1-12, L-10 | The cross-reference namespace, provenance and generated files (`sitemap.xml`, `llms-full.txt`) make the reader decision before handing anything over. |
| `composition-008` | S1-11 | The cross-reference namespace honours a restricted component's ceiling. |
| `provider-024` | L-08 | The three installation-only drivers are refused at organisation scope as well as project scope. |
| `host-007` | S2-02 | A subdomain of the dashboard's host is not the dashboard. |
| `firstrun-005` | S2-03 | A verbatim copy of `.env.example` is a production installation, not a debug one. |
| `header-006`, `header-007` | D1-02, D1-11 | The dashboard cannot be framed, and no path grants a cross-origin read. |
| `data_protection-013` | D2-03 | As the application's database account, `UPDATE`, `DELETE`, `ALTER`, `DROP`, `TRUNCATE` and `DROP TRIGGER` on the audit tables fail with MySQL's permission error. Phase 38's exit criterion. |
| `data_protection-014`, `-015` | D2-03 | The 400-day audit retention: a prefix dropped without its chained checkpoint is still deleted history, and a checkpoint forged without `k_audit` excuses nothing. |

🛑 **`data_protection-013` is proven on a second account, on purpose.** The
suite's own account keeps `ALL` on the test schema, because the suite migrates
and re-lays out partitions. So `tests/Support/HardenedPrincipal.php` builds a
probe account the way the MySQL image builds the application's (`ALL` on the
schema) and hardens it with the very file an operator applies,
`deploy/mysql/init/30-application-principal.sql`. The test then checks the
probe holds no definition-changing privilege **before** it tries a single
destructive statement. Without that ordering, a hardening that silently did
nothing would let `DROP TABLE audit_events` succeed, and the case would fail by
destroying the table every later test needs.

The three `data_protection` cases joined that family rather than opening a new
one: they defend §8.22.1, which `DataProtectionCorpusTest` already permits, and
its live-proof map now names them.

### Phase 42 opened the `account` category and appended two `provider` cases

Phase 42 ("An operator dashboard: sign-in, accounts, access API and CLI") is the
second phase whose cases come from the 2026-12-10 review. Five cases; the floor
moves from 455 to 460.

| Case | Finding | What it holds |
|---|---|---|
| `account-001` | RM-189 | An inviter who may not grant a role cannot invite someone into it, and a role is invited only at its own scope. Nothing is written. |
| `account-002` | RM-66 | An e-mail change with no fresh step-up is refused; with one, the address stays unchanged until the new address confirms. |
| `account-003` | RM-67 | A reset request answers identically for a registered and an unregistered address. |
| `provider-026` | RM-172 | A full credential-wide bucket does not lock out a reader the credential admitted before. |
| `provider-027` | RM-2, RM-26 | The share-credential API cannot mint a credential against another tenant's binding. |

The three `account` cases opened a family rather than joining `authz`, whose
cases name a refusal of the access kernel (`SatisfiabilityTest` holds them to
that vocabulary). An account rule's outcome is what was not written, or what a
response does not distinguish, so the family's expectations are prose, as
`data_protection`'s are, and each case is claimed by the test that names it.
They were filed as `authz-028` to `-030` and `reader-019` until CI's corpus job
refused them; none had reached `main`, so the renumbering leaves no gap.

### `composition-015` and `-016`: the composition document is decided by the kernel

`/_/composition` answers an auditor's question, "which commit of which
repository produced this URL?", and its answer names each component's key,
mount path, ref, commit and build. It decided who could read that answer by
testing the visibility columns, project and version both `public`, which is
two of the kernel's conjuncts. RM-254 (P45-F9) found it while rewriting the
controller's own comment, which admitted the real decision was still owed.

| Case | What it holds |
|---|---|
| `composition-015` | A restricted component inside a public version is left out of the anonymous answer, and out of a member's; a member is shown the `members` component. |
| `composition-016` | A mount whose exposure narrows a public version answers an anonymous reader with the version root's own refusal, 401 here, and names no component. |

Each component is decided at its own root through `ReaderGate::mayReadEach()`,
under its own ceiling, which is how the cross-reference map decides its
entries. A reader who may read nothing on the host gets the refusal the default
version's root gives, so the endpoint answers a private project as its pages
do. The floor moves from 460 to 467: the five cases appended since it last
moved, and these two.

### `portability-009`: a bundle row cannot choose a kind that skips proof

§8.10.4 asks proof of control before a certificate or a byte for a custom
hostname, and the domain's kind decides whether proof is asked at all: a
`default_subdomain` or `preview` host is under this installation's own apex, so
it needs none. The bundle importer passed each `domains.json` row's kind to
`Domains::add()`, so a row edited to say `default_subdomain` made any hostname
certificate-eligible on import. RM-258 (P45-F13) found it while RM-253 was
reading every writer of a default subdomain.

| Case | What it holds |
|---|---|
| `portability-009` | A row naming `default_subdomain` or `preview` is claimed as `custom`, pending, absent from `PermittedHosts`, and named in the import report. |

No export writes either kind, so a row that does was edited after export. The
floor moves from 467 to 468.

### `authz-028`: the composition endpoint's absence is an unknown host's

S2-08's rule is that a refusal of a name whose existence is private answers as
a name that does not exist. It held on the document path and on `/_/addons`,
but not on `/_/composition`. RM-254 gave the endpoint the default version's own
refusal, decided by the reader gate, and answered with the decision's status
and `X-DocUp-Resolver: access.version_visibility` over an empty body. An
unknown host gets the endpoint's JSON `not_found`. So the two answers told an
anonymous caller which private project slugs exist under the documentation
apex. RM-260 (P45-F14) found it while asserting the refusal's headers.

| Case | What it holds |
|---|---|
| `authz-028` | `/_/composition` on a members-only project's host answers an anonymous caller exactly as it answers an unknown host: the status, every header and the body. This holds with `deny_status` 404 and with 403. |

The endpoint now asks the document path's question, `PublicExistence::of()`,
before it answers a 404 as a refusal. The floor moves from 468 to 469.

### `authz-029`, `authz-030` and `account-004`: the role and invitation API (RM-320)

API v3 gained `/role-assignments` and `/invitations` so the
dashboard's members page has an API behind it (§8.19.1). Three cases hold
what the new surface must not do.

| Case | What it holds |
|---|---|
| `authz-029` | No installation role through a token, even for a holder who owns the installation: `RoleGrants` would allow it, and §8.13.6 forbids any token from handing out the installation. Refused by validation, 422. |
| `authz-030` | A role only for somebody already in the organisation. Another organisation's person, an identifier that is nobody and a string that is no identifier all answer the same 404, so the endpoint confirms nothing about who exists elsewhere. |
| `account-004` | The organisation's last administrator is kept: revoking the role is refused as `role.last_organisation_administrator` on every surface, as the installation's last owner already was. |

`account-004` is a role refusal, not an access decision, so it sits with the
other administration cases rather than in `authz`, whose identifiers are the
access enums'. The floor moves from 469 to 472.

### `api-036`: a webhook's address and body, read by somebody who may not manage webhooks (RM-326)

API v3's webhook reads take `organisation.view`, which every member holds.
They published each endpoint's whole address, and a Slack or Teams
incoming-hook address is the credential that posts to its channel. They also
published every delivery's body, which the presenter already said was for a
manager.

| Case | What it holds |
|---|---|
| `api-036` | A token without `organisation.webhook.manage`, or whose holder no longer holds it, is given the host alone as `url` and `null` as `body`, on all four reads. A manager's token is given both, as before. |

The floor moves from 472 to 473.

### `reader-023`, `authz-031` and `authz-032`: a private project's host, on every surface (RM-390)

S2-08's rule reached the document path first, then `/_/addons` (RM-240) and
`/_/composition` (RM-260). A trial installation found the four generated files
outside it, and comparing every address on the two hosts found the rest.

| Case | What it holds |
|---|---|
| `reader-023` | `/robots.txt`, `/sitemap.xml`, `/llms.txt` and `/llms-full.txt` answer a private project's host exactly as an unknown host. The two `llms` files used to carry the project's name. |
| `authz-031` | So do `/_/x/`, `/_/provenance/` and `/_/downloads/`, which named the reason they refused. |
| `authz-032` | So does `/_/search`, from the other side: a reader who may read nothing gets an empty list, so an unknown host gives the same list. |

`reader-011` expected DocUp's own copy of a private project's sitemap, and now
expects the absence. `/_/auth/start` still tells the two apart, and has to: it
is how a reader who has been told the address signs in (§8.12.23, as amended).

The floor moves from 473 to 476.

### `composition-018`: one build of several components is not a build of one

§8.7.9 lets a build made for one project serve another. §8.7.12's composed
build holds every contributor's pages, so it may serve the same composition and
nothing else. It was looked up under the key for the whole set and stored under
the key of the first component alone.

| Case | What it holds |
|---|---|
| `composition-018` | A composed build is not offered to a project that mounts one of its components, and is offered to one that composes the same set. |

The floor moves from 476 to 477.

### `cache_deception-006`: the self-test probes a page that exists (RM-407)

The containment self-test passes when it is refused, so it must ask for an
address that is served to those who may read it. It asked for
`/{lang}/{version}/` whatever the project's URL versioning scheme, and under
the other two that address is a 404 for everybody.

| Case | What it holds |
|---|---|
| `cache_deception-006` | Under each scheme and each mount override, the probed address answers 200 once the version is public. |

The floor moves from 477 to 478.
