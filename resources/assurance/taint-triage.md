# Taint analysis triage

Psalm `--taint-analysis`, run at the Phase 37 release gate (§9.4). 57 findings,
every one triaged below with its disposition and the reason.

**Run:** Psalm 7, `--taint-analysis`, 96.6 s, 1.14 GB, 99.4833% of the codebase
type-inferred. Config in `psalm.xml`; the job is `psalm-taint` in
`.github/workflows/scanners.yml`.

🛑 **Why this file exists.** A scanner's output is not a finding list until
somebody has read it. 57 unexamined entries are worse than none, because the
next person assumes they were looked at. Each row below says what the flow is,
whether it is reachable, and what was done — and "not a finding" carries its
argument, so a later reader can disagree with the reasoning rather than having
to reconstruct it.

🛑 **What Psalm found that nothing else could.** §9.4 pairs the architecture
tests with Psalm because they see different things: the architecture tests match
shapes in source text, Psalm follows data between functions. Two findings here
could only have come from the second kind, and both led to a change:

- The SPEC 8.3.9 architecture test catches `fopen` only where the URL is a
  **literal** (`/fopen\s*\(\s*['"]https?:/`). A variable carrying a URL walks
  past it. Psalm followed one into the archive readers.
- Nothing in the repository asserted that an archive reader is constructed only
  by its factory — the factory is where the path is checked. True by
  convention, unenforced. Now `test_an_archive_reader_is_only_constructed_by_its_factory`.

## Summary

| rule | findings | fixed | compensated | not a finding |
|---|---|---|---|---|
| `TaintedHeader` | 23 | 0 | 23 | 0 |
| `TaintedFile` | 9 | 0 | 9 | 0 |
| `TaintedSSRF` | 8 | 0 | 8 | 0 |
| `TaintedTimingComparison` | 7 | 1 | 0 | 6 |
| `TaintedUrlScheme` | 6 | 0 | 2 | 4 |
| `TaintedRedirect` | 2 | 0 | 2 | 0 |
| `TaintedHtml` | 2 | 0 | 0 | 2 |
| **total** | **57** | **1** | **44** | **12** |

"Fixed" means the code changed **and the finding went away**. "Compensated"
means a control outside Psalm's view closes the flow **and** that control is
enforced by a test — not that somebody decided it was fine.

🛑 **Verified by re-running, and the first version of this table was wrong.**

It claimed seven fixed, six of them the return-path findings closed by a
`@psalm-taint-escape` annotation. Re-running Psalm after the change gave **56
findings, not 51**: the annotation closed none. One moved — `LogoutController`
from `TaintedRedirect` to `TaintedUrlComponent`, reclassified rather than
cleared — and `AuthStartController` and `AuthCallbackController` reported
exactly as before. The single real reduction, 57 to 56, is the `hash_equals`
change in `DomainLedger`.

The lesson is the one this phase keeps relearning: **a control is not verified
until it has been measured.** An annotation that asserts a value is safe reads
exactly like one that works.

## Fixed

### `TaintedRedirect` ×2, `TaintedUrlScheme` ×2 — the reader return path

*(Compensated, not fixed — see the note under the summary. Kept in this section
because the analysis is what matters and the guard is real; Psalm still reports
them.)*

`AuthStartController:141`, `LogoutController:88`,
`AuthCallbackController:251` (×4 flows).

A reader's `?return=` parameter reaches a `RedirectResponse` and, in the
callback, an interstitial document that puts it in a
`<meta http-equiv="refresh">`, an `href` and a `location.replace()`. 🛑 All
three would follow a `javascript:` URL, and the escaping around them does not
help: `htmlspecialchars` protects an attribute's syntax, not its scheme.

**The flows are real and the sinks are reachable.** What closes them is
`ReaderHandoff::safeReturnPath()`, which every entry point calls
(`AuthStartController`, `HandoffController`, `LdapSignInController`,
`LogoutController`, `OidcStartController`, `SamlStartController`) and whose
first test is a leading single `/` — so the value cannot carry a scheme or an
origin.

🛑 **Both paths in are sanitised, which is the point worth checking.** The
`?return=` query parameter is obvious. The state cookie is not: a cookie is
client-held and therefore attacker-settable, so a value sanitised when the
cookie was *written* would prove nothing about what comes back.
`ReaderHandoffState::fromCookie()` passes the decoded path back through
`safeReturnPath()` rather than trusting it — verified, because if it did not,
`AuthCallbackController`'s interstitial would be reflected XSS.

**Changed:** five scheme cases (`javascript:`, `JavaScript:`,
`java\tscript:`, `data:`, `vbscript:`) added to the hostile corpus in
`HandoffSafetyTest`, bringing it to seventeen inputs, and `safeReturnPath()`
documents the flows and carries `@psalm-taint-escape`.

🛑 **The annotation does not work, and that is recorded rather than
discovered later.** Re-running Psalm gave 56 findings, not 51. It is kept for
what it documents, not as a suppression; `psalm.xml` was the alternative and
would have been worse, because suppressing `TaintedRedirect` there would also
hide the next redirect that never came through this method. The scheme cases
were added first regardless — an annotation telling a scanner a value is safe,
with no test behind it, is only a way of turning the scanner off.

### `TaintedTimingComparison` ×1 — the domain ledger's hash chain

`DomainLedger:144`.

`verify()` recomputes a SHA-256 chain and compared both halves of each link with
`!==`.

🛑 **Not a vulnerability, and the file says so.** Both values are computed
server-side, and an attacker who could alter a stored `digest` already has the
database write access that makes the chain meaningless. It changed for two other
reasons: the rest of this codebase compares digests with `hash_equals`
(`CredentialScope`, `ApiTokens`, `PolicyLinter`, and `Invitations` on an email
address with a comment explaining why), so an integrity check using `!==` is the
one that looks deliberate and is not; and leaving the class open means the next
reader must re-derive that argument before dismissing it.

**Changed:** both comparisons use `hash_equals`.

## Compensated

### `TaintedSSRF` ×5, `TaintedFile` ×5 — the archive readers

`ArchiveReaderFactory:36`, `TarArchiveReader:255`, `TarArchiveReader:291`,
`TarArchiveWriter:51`, `ChromeReingest:171`.

`fopen($path)` and `fopen('compress.zlib://'.$path)`. 🛑 Psalm is right to call
these SSRF: PHP resolves a stream wrapper in `fopen`, so the call is a URL fetch
whenever the path is attacker-influenced, and `compress.zlib://http://host/` is
the published way to chain the two.

**The control:** `ArchiveReaderFactory::open()` calls `is_file()` and
`is_readable()` before anything opens the path, and `is_file()` is false for an
`http://` URL — so a remote path cannot reach a reader through the factory.

**The control was a convention.** Every construction happened to go through the
factory; nothing said it had to.
`ArchitectureTest::test_an_archive_reader_is_only_constructed_by_its_factory()`
now says it, allowlisted by path so the exemption cannot be claimed by writing
the right words elsewhere.

### `TaintedSSRF` ×3, `TaintedHeader` ×3, `TaintedFile` ×4 — the egress chokepoint

`PinnedCurlTransport:58` and the options reaching it.

**The control:** §8.3.9's `HardenedEgressClient` — parse and refuse an embedded
credential, apply the allowlist, resolve and classify **every** address, detect
rebinding, pin, fetch, and refuse a 3xx rather than following it. The transport
receives a URL that step 3 has already pinned; `CURLOPT_RESOLVE` sends the
connection to the address `AddressGuard` cleared, with `FOLLOWLOCATION` off,
`MAXREDIRS` 0, `FRESH_CONNECT` on and `FORBID_REUSE` on.

**Enforced:**
`ArchitectureTest::test_only_the_egress_namespace_makes_outbound_requests()`
forbids `curl_init`, `curl_exec`, Guzzle, the `Http` facade, `fsockopen`,
`stream_context_create`, and constructing the transport, a second client or its
own `EgressOptions` anywhere outside `app/Egress`. So there is no second
outbound path to reach the sink by.

### `TaintedHeader` ×20 — the §8.9.8 byte handoff and the asset controllers

`NginxAccelHandoff`, `CaddyInterceptHandoff`, `DocumentController`,
`ThemeFontController:72`, `ThemeStylesheetController:68`, `IndexController:85`,
`SchemaController:47`.

A resolved path reaches a response header, which is what the handoff **is**:
§4.3/2 keeps documentation bytes off the PHP path, so PHP emits a header naming
an internal location and the edge serves the file. The value is a path the
resolver produced, not a request header — §8.9.4 forbids a trusted
project-resolution request header in any environment, and an architecture test
asserts no such header exists.

**Enforced:** the private-asset containment self-test (§8.12.22) fetches a known
private asset through the real edge with no credentials and fails on any 200. It
is one of the three suites that run on every change however narrow.

## Not a finding

| finding | why not |
|---|---|
| `TaintedTimingComparison` `CredentialVault:135` | Compares a KEK **fingerprint** to decide whether to re-wrap. A fingerprint names which key encrypted a row; it is not a secret, and learning it grants nothing. |
| `TaintedTimingComparison` `ReaderSubject:84` | `in_array` while **de-duplicating** digests the server just computed. No remote party supplies either side and nothing branches on a secret. |
| `TaintedTimingComparison` `Restore:157` | Compares two schema snapshots to report drift. Neither side is a secret. |
| `TaintedTimingComparison` `VersionSlug:167`, `:182` | Slug collision check. Slugs are public — they are in the URL. |
| `TaintedTimingComparison` `ReaderProvisioning:335` | Compares a display label and a timestamp to detect directory drift. Not secrets. |
| `TaintedUrlScheme` `TranslationNotice:107` ×2 | `href` values are language URLs this class builds from the resolved snapshot, and each is passed through `escape()`. No request data reaches the scheme. |
| `TaintedHtml` `PolicyReachabilityChanged:93`, `:108` | `MailMessage::line()` renders through Laravel's Markdown mailer, which escapes. The content is a policy-rule label set by a project administrator, delivered to project administrators. |

## Owed

- 🛑 **No taint gate.** `psalm-taint` runs weekly and on a tag, and uploads
  SARIF; it does not fail a build on a new finding. A baseline would need to be
  committed and compared, which is the right next step and is not done. Until
  then this file is the baseline, and a new finding is caught by somebody
  reading the run.
- The three `TaintedFile` findings in `TarArchiveWriter` and `ChromeReingest`
  are compensated by the same factory argument, but those two classes write
  rather than read and were not separately traced to an attacker-influenced
  path. They are listed as compensated on the strength of the containment test,
  not on a flow analysis of their own.
- Psalm's `errorLevel` is 8 with 70 individually listed suppressed handlers
  (`psalm.xml`). The suppressions are type-inference noise, not taint rules — no
  taint rule is suppressed anywhere — but the list has never been re-derived
  since it was built from a real run.
