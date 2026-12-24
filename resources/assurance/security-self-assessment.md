<!--
    SPDX-FileCopyrightText: 2026 The DocUp contributors
    SPDX-License-Identifier: Apache-2.0
-->

# Security self-assessment: scope, method and findings register

## 🛑 Read this first: what this document is, and what it is not

**This is not a penetration test, and none has been done.** No external firm
has been engaged, no independent tester has looked at this code, and nothing in
this document should be quoted as though one had. The project is free and kept
by one maintainer, so it does not commission one, and it makes no claim that
depends on one.

What it *is*: the scope and method of an assessment by the people who built the
product, and every finding it has recorded, fixed or not. The method is written
down so somebody else can repeat it and disagree.

That distinction matters commercially and it is stated plainly for the same
reason §6.5 states the compliance one: **DocUp makes an operator's assurance
possible rather than conferring it.** An operator in a regulated sector who
needs an independent test needs to commission one. This document tells them
what has already been looked at, so their tester starts from the gaps rather
than rediscovering the basics — which is the most value an in-build pass can
honestly deliver.

A self-test has one structural weakness and it is worth naming rather than
hoping nobody notices: **a tester who knows where the walls are tests the
walls.** The classes of bug this pass is worst at finding are the ones nobody
here thought of, which is precisely the class an outside tester is best at. The
abuse corpus (§9.4) is the standing mitigation — every security phase appends a
named adversarial case authored from the attacker's side rather than the
defender's — and it is not a substitute.

## Scope

### In scope

The product as it ships, in its default configuration, plus the overlays an
enterprise installation actually runs:

| Surface | Why it is here |
|---|---|
| **The serving path** — resolution, the edge handoff, artifact byte delivery | §4.3/2's claim that documentation bytes never traverse PHP is the architecture's load-bearing wall. A path that reads a file in PHP would collapse both the performance budget and the containment argument. |
| **Authorisation** — `EffectiveAccess`, reader sessions, grants, the cross-domain handoff | 🛑 The single unacceptable failure for this product is private documentation becoming readable. Everything else is recoverable. |
| **Private-asset containment** | §8.12.22. The one self-test that fetches a known-private asset through the real edge with no credentials and fails on any 200. |
| **The build sandbox** | Arbitrary repository code runs here by design. Escape, egress and credential theft. |
| **Multi-tenancy** | One organisation reaching another's projects, credentials, search index, analytics or audit log. |
| **The identity pathways** — all eleven, per `docs/operator/docs/authentication.md` | Including the ones easiest to forget: `header_trust`, `mtls`, share links and break-glass. |
| **Custom domains and TLS** | On-demand issuance, the permission endpoint, certificate selection, the HTTPS upgrade. |
| **The API and CLI** | Token scope, capability ceilings, CIDR binding, rotation. |
| **The dashboard front end** | XSS through branding tokens, injected chrome, analytics beacons and Markdown. |

### Out of scope, and why

- **The host operating system, the hypervisor and the network** below the
  compose stack. An operator's infrastructure is their test.
- **MySQL, Valkey, Meilisearch and Keycloak themselves.** Their own projects
  test them; DocUp's use of them is in scope.
- **Denial of service by volume.** Rate limiting is in scope as a control;
  exhausting a specific installation's capacity is not a finding about the
  product.
- **Physical and social engineering.**
- **Third-party identity providers.** An Okta misconfiguration is not a DocUp
  finding; DocUp's refusal to detect one may be.
- **HTTP message framing and request smuggling, untested.** The edge (Caddy,
  or nginx in that profile) is the only component that reads a request off the
  wire, and DocUp adds no second parser. Testing framing means writing
  malformed HTTP/1.1 at a real edge, which tests the edge rather than DocUp,
  so this pass does not. What is tested is what smuggling is used to reach: no
  request header selects a project, and the internal endpoints refuse every
  caller but the local hop (ASVS V4.2.1).

## Method

Three passes, in this order, because each informs the next.

### Pass 1 — Reconnaissance against a running installation

The full dogfood configuration: three composed
repositories on two custom domains behind SSO. Enumerate every reachable
endpoint, header, cookie and error surface from the position of an
**unauthenticated internet visitor**, then from a **reader of one project**,
then from an **administrator of one organisation**. Record what each position
can see, not merely what it can do.

### Pass 2 — Adversarial attempts, by class

Each attempt is recorded below whether it succeeded or not, because a recorded
failure is what tells the next reader the thing was tried.

The attack classes, drawn from §14's threat model and §20's trap list rather
than invented fresh:

1. **Private content through a cache.** Any path that gets a private byte into
   a shared cache, a CDN, a `public` directive or a cache tag.
2. **Authorisation confusion.** A grant for project A honoured on project B; a
   stale epoch; a reader session surviving deprovisioning; a mount shadowing
   another's path.
3. **Resolution forgery.** A header, parameter or host that changes which
   project resolves.
4. **Sandbox escape and egress.** Reaching the host, the network, cloud
   metadata, another build, or a credential.
5. **Credential exfiltration.** Any route by which a sealed secret becomes
   readable — API, UI, logs, audit payloads, error pages, exports, backups.
6. **Injection.** SQL, command, path, header, template, XML (XXE), YAML
   deserialisation, and the CSS/branding grammar.
7. **Cross-tenant leakage.** Search, analytics, feedback, audit, webhooks,
   notifications.
8. **Identity spoofing.** Across providers, across realms, and through the
   terminator-asserted pathways where a forged header is one `curl`.
9. **Supply chain.** A malicious dependency, a poisoned action, an unpinned
   image, a tampered artifact.
10. **Error and exception handling** (OWASP Top 10:2025 A10). What a failure
    discloses, and whether a failure opens anything.

### Pass 3 — Verification of what the suite already claims

🛑 **The most valuable pass, and the least obvious.** For each 🛑 requirement
with a passing test, attempt the thing the test says is impossible **by a
different route than the test uses**. This pass has already found three
properties that were true, tested, and asserted in a way that would not have
caught a regression:

- the HTTPS redirect's development exemption matched one label, and the test
  asserted the matcher's *text*;
- the TLS protocol floor was measured against a host with no certificate, so
  every probe failed for the wrong reason and the gate passed;
- the step-up capability list was four entries of six, and the test enumerated
  the four that were there.

Each of those passed CI. A pass that only re-runs the suite finds none of them.

## Findings register

Every finding gets a row. 🛑 **A row is never deleted** — a finding that turned
out to be a misunderstanding is marked as such with the reason, because the
list of things that looked like bugs and were not is as useful to the next
reader as the list of real ones.

Status is one of:

| Status | Meaning |
|---|---|
| **closed** | Fixed, with the commit and the test that would fail without the fix. |
| **accepted** | Not fixed. The reasoning and the date are here, and the acceptance is the DCO sign-off on the commit that added the row (§15.6) — the same mechanism as an ASVS compensating control. |
| **not a finding** | Investigated and wrong, with what was misunderstood. |

| # | Severity | Surface | Finding | Status |
|---|---|---|---|---|
| — | — | — | *Passes 1 and 2 have not been run. They need the full installation described above, on two custom domains behind single sign-on.* | — |

### Findings carried in from the build

🛑 These are recorded here rather than only in the build log, because a reader
of this register is entitled to the ones the build already found. Each was
found by asking an ASVS question from outside, which is the same method as
Pass 3 and is why the register starts non-empty rather than pretending the
product arrived clean.

🛑 **This list stops at 9 December 2026.** Findings after that date are not
in it. An independent review on 10 December found, among others, a sandbox
escape (RM-1), a share link whose scope was not enforced (RM-12), private
metadata served without an access decision (RM-13) and an unanchored host
check (RM-14). Each was fixed before 1.0, and each fix's commit names its
ticket as `RM-<n>`. A tester working from this register should read those
commits as well.

| # | Severity | Surface | Finding | Status |
|---|---|---|---|---|
| B-01 | **High** | Serving / TLS | The edge served plaintext HTTP with no upgrade to HTTPS. | **closed** — `8a7a9db` |
| B-02 | **High** | Authorisation | §8.13.5's step-up list held four of the six capability areas the requirement names; domains and share grants had been owed since they were built. The test enumerated the four that were present, so it asserted that the code equalled itself. | **closed** — `15ce4d8`, `SessionSecurityTest::test_the_sensitive_list_covers_every_area_the_requirement_names` |
| B-03 | **High** | Authentication | The dashboard password policy was Laravel's bare eight-character default: `Password::default()` with no `Password::defaults()` configured anywhere. No context-word list, no common-password check, no stated maximum, and nothing asserting any of it. ASVS V6.2.4 is Level 1. | **closed** — `app/Auth/PasswordPolicy.php`, `tests/Feature/Auth/PasswordPolicyTest.php`. On 2026-12-18 the maintainer lowered the minimum from 15 to 10 and removed the context-word list; the matrix records V6.1.2 and V6.2.11 as gaps. The same day (RM-327) the maintainer reduced the policy to ten characters with an upper-case letter, a lower-case letter, a number and a symbol, and removed the common-password and breach checks; V6.2.4, V6.2.5 and V6.2.12 are recorded as gaps too. |
| B-04 | **High** | Authentication | `docup:install` enforced its own hardcoded 12-character rule, so the installation's most privileged account was created under a weaker policy than every later password change. ASVS V6.3.4 — an installer is an authentication pathway. | **closed** — same commit |
| B-05 | **Medium** | Serving / TLS | The HTTPS redirect's development exemption was `not host *.localhost`, which matches exactly one label — so every three-label development host received a 308 it could not serve. The test asserted the matcher's text rather than its behaviour and passed on the broken form. | **closed** — `9d269a9`, with a depth-independence test and a regex rejecting the wildcard form |
| B-06 | **Medium** | TLS | 🛑 The CI protocol-floor check probed TLS 1.0 and 1.1 against a host with no certificate, so every handshake failed for the wrong reason and the gate passed while measuring nothing. *A gate whose failure mode is "silently measured nothing" is worse than no gate, because it is believed.* | **closed** — `9d269a9`; `ProtocolFloorTest` uploads its own certificate and asserts a handshake completes before reading any refusal as evidence |
| B-07 | **Medium** | Configuration | `config/app.php` selected AES-256-CBC, Laravel's historical default, rather than an AEAD mode. | **closed** — `cf2a77b` (AES-256-GCM) |
| B-08 | **Medium** | Configuration | `APP_DEBUG=true` in production was undetected; a stack trace renders the requester's own session cookie. | **closed** — `cf2a77b`, `docup:doctor` |
| B-09 | **Low** | Serving | `expose_php` was on in both images, so dashboard and API responses carried `X-Powered-By` with the patch level. Undetected because the Caddyfile already stripped it on the artifact handoff. | **closed** — `cf2a77b`, both Dockerfiles |
| B-10 | **Low** | Operations | HSTS was never mentioned to an operator anywhere in the product — no check, no report, no warning — so every installation served custom domains without a policy and nobody would find out. The default (off) is correct; its invisibility was not. | **closed** — `15ce4d8`, `docup:doctor` |
| B-11 | **Informational** | OIDC | `ProviderMetadata::fromDocument()` carried every check ASVS V10 asks of a relying party — issuer pinned with `hash_equals` per OIDC Discovery §4.3, algorithm allowlist intersected rather than adopted, S256 required, HTTPS endpoints — and **had no test at all** since it was written. 🛑 Not a vulnerability: a true-but-unasserted property, which cannot carry an evidence claim and would not have survived a refactor. | **closed** — `tests/Feature/Oidc/ProviderMetadataTest.php`, 9 tests |
| B-12 | **Informational** | Supply chain | §9.4 named CodeQL in the release-gate stack of a codebase that is almost all PHP. **CodeQL does not support PHP**, so the stack as specified would have produced a green tick covering none of the application. | **closed** — §18.28 records the failed assumption; §9.4 amended; Semgrep and Psalm taint analysis provide the PHP coverage |
| B-14 | **Medium** | Search / performance | 🛑 At §9.2's own scale (500,004 sections) the InnoDB FULLTEXT lookup alone costs ~199 ms — a bare `COUNT(*)` for a rare term, no ranking and no scope filter — consuming §9.2's entire 200 ms search budget before any other work. The shipped ranked query measures 774 ms. Narrowing the authorised scope does not reduce it (one project of 10,000 sections measured the same as the corpus), so the budget cannot be recovered by limiting reader reach. Not a confidentiality finding; recorded here because an unauthenticated, reachable endpoint whose floor is 4x its budget is an availability consideration, and because this register is the evidence trail. | **accepted** — §18.4's consequence column pre-decided it: Meilisearch is the documented driver above a stated size. §8.16.3 is not amended (removing its boosts still leaves 392 ms). §9.2 was amended on 2026-12-16: 200 ms for a term in up to about 5% of sections, 5 s for one in nearly all of them, against 134.7 ms and 2,310 ms measured in CI. `doctor` now carries the measured figures. Meilisearch itself is unmeasured at this scale and no claim is made for it. Accepted 2026-12-09 |
| B-15 | **Informational** | Specification | 🛑 §12 item 24 and §8.12.23 contradict each other on the refusal for an interactive navigation. Item 24 ends "an interactive navigation gets the redirect"; §8.12.23 opens "the response MUST NOT vary with any client-supplied header" and names `Accept` and `Sec-Fetch-*` as headers that choose only the representation. A 302 selected by `Sec-Fetch-Mode` is a different outcome, not a representation. Found while writing the dogfood serving test, which was written to assert the redirect and instead found 401. | **accepted** — resolved in favour of §8.12.23, which carries the security argument: a refusal that varies by header is one an attacker can shop for, and the leak register, audit reason codes and edge cacheability all key off one denial outcome per authorisation state. Nothing in `app/` reads `Sec-Fetch-Mode` and an architecture test keeps it that way, so the serving path was already correct. Item 24's final clause is struck in place, dated. Consequence recorded: an interactive reader of a gated page gets a bare 401 rather than a sign-in redirect, so the browser sign-in journey is started by the chrome rather than the refusal. Held by `DogfoodServedTest::test_the_refusal_does_not_vary_with_a_client_supplied_header()`. Accepted 2026-12-09. **Updated 2026-12-23 (RM-783):** since 2026-12-12 (`e68ff07e`) the body varies and the outcome does not. `ReaderRefusals::challenge()` reads `Sec-Fetch-Mode` and `Accept` to choose the body: an interactive navigation gets a page with a link to sign in, and anything else gets the problem document. Both are a 401, and the response varies on both headers. The sentences above about a bare 401, and nothing in `app/` reading the header, describe the product before that date. |
| B-13 | **Informational** | Documentation | Three operator pages — `saml.md`, `directories.md`, `assurance.md` — had been unreachable in the MkDocs navigation for ten phases, recorded as owed in a comment and still owed. A comment is not a tripwire. | **closed** — `15ce4d8`, `DogfoodManualTest` asserts the two navigations name the same set |

## What an operator should commission on top of this

Stated so that nobody mistakes this register for sufficiency:

1. **An independent web-application test** of the dashboard and the serving
   path, by somebody who did not write them.
2. **A container and host-escape test** of the build sandbox against their own
   kernel and runtime. §8.5's isolation is tested here against the shipped
   compose stack; an operator's runtime may differ.
3. **A review of their own identity-provider configuration.** DocUp
   deliberately does not require an `acr`/`amr` claim (ASVS V6.8.4, V10.3.4),
   so authentication strength is the provider's to enforce and the provider's
   to test.
4. **A test of their own edge.** An installation behind a CDN or a corporate
   terminator has a trust boundary DocUp cannot see, and `header_trust` and
   `mtls` both depend on that terminator behaving — `ssl_verify_client
   optional` forwards a certificate even when verification failed.
