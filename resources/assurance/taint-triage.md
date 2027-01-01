# Taint analysis triage

Psalm `--taint-analysis`, first run at the release gate (§9.4) and
baselined by CI-05. 61 flows, every one triaged below with its disposition
and the reason, plus one fixed when it was first run. On 2026-12-13, 32 of
them were fixed at their sinks (see *Fixed*), so `psalm-baseline.xml` then
accepted the 29 that remained, and CI fails on any flow that is not in it.
On 2027-01-01 the upgrade to Psalm 7.61 found eight new flows, all fixed at
their source, and stopped reporting two accepted ones, so the baseline now
accepts 27 (RM-842).

**Run:** Psalm 7.33.0 on PHP 8.5.13, `--taint-analysis`. The baseline was set
on 2026-12-10 (81dc312). A re-run in the app container on 2026-12-11
(`--no-cache --threads=4`, 112 s) reported the same 61 flows, rule for rule and
line for line. Since 2027-01-01 (RM-842) the tools are Psalm 7.61.0 with
`psalm/plugin-laravel` 4.39.0, and the baseline was regenerated with them.
Config in `psalm.xml`; the job is `psalm-taint` in
`.github/workflows/scanners.yml`, which runs weekly, on a tag, and on the
release pull request into `main`, whatever it changes. A pull request into
`development` is not scanned (RM-374).

🛑 **Why this file exists.** A scanner's output is not a finding list until
somebody has read it. 61 unexamined entries are worse than none, because the
next person assumes they were looked at. The baseline says which flows are
accepted; this file says why. Each row below says what the flow is, whether it
is reachable, and what was done — and "not a finding" carries its argument, so
a later reader can disagree with the reasoning rather than having to
reconstruct it.

🛑 **What Psalm found that nothing else could.** §9.4 pairs the architecture
tests with Psalm because they see different things: the architecture tests match
shapes in source text, Psalm follows data between functions. Two findings here
could only have come from the second kind, and both led to a change:

- The SPEC 8.3.9 architecture test catches `fopen` only where the URL is a
  **literal** (`/fopen\s*\(\s*['"]https?:/`). A variable walks past it, and
  Psalm followed one into the archive readers' `fopen`.
- Nothing in the repository asserted that an archive reader is constructed only
  by its factory — the factory is where the path is checked. True by
  convention, unenforced. Now `test_an_archive_reader_is_only_constructed_by_its_factory`.

## Summary

| rule | findings | fixed | compensated | not a finding |
|---|---|---|---|---|
| `TaintedHeader` | 29 | 28 | 1 | 0 |
| `TaintedFile` | 11 | 2 | 4 | 5 |
| `TaintedSSRF` | 10 | 2 | 7 | 1 |
| `TaintedTimingComparison` | 7 | 1 | 0 | 6 |
| `TaintedUrlScheme` | 6 | 4 | 2 | 0 |
| `TaintedRedirect` | 2 | 2 | 0 | 0 |
| `TaintedLdap` | 1 | 1 | 0 | 0 |
| `TaintedShell` | 1 | 1 | 0 | 0 |
| `TaintedUrlComponent` | 1 | 0 | 1 | 0 |
| **total** | **68** | **41** | **15** | **12** |

For every rule, compensated plus not a finding is the number of `<code>`
entries `psalm-baseline.xml` holds for it: 29 in all. The fixed flows are no
longer reported, so the baseline does not hold them. Psalm matches an entry by
file, rule and the code it flags, and counts them: four flows into one line are
four entries, and a fifth fails the gate. The `TaintedRedirect` row counts only
the two found on 2027-01-01; the first run's one is no longer reported (see
`AuthStartController:141`). `TaintedHtml` has no row: Psalm 7.61 no longer
reports its two (see `PolicyReachabilityChanged:93`).

"Fixed" means the code changed **and the finding went away**. "Compensated"
means a control outside Psalm's view closes the flow **and** that control is
enforced by a test — not that somebody decided it was fine. "Not a finding"
means no attacker-controlled value reaches the sink, or none that could abuse
it, and its row says why.

🛑 **Most of the sources Psalm names are not the real ones.** 27 of the 61
flows start at `?domain=` in `HandoffController.php:65` and reach their sink
through `App\Support\Uuid`, whose static helpers Psalm does not specialise per
call site, so one caller's tainted argument taints every caller's result. A
property is tracked per class, not per object, so a value stored in one
`CacheDirectives`, `DomainMountMatch`, `RouteOutcome`, `TranslationNotice` or
`ReaderHandoffState` taints all of them. Triage therefore follows the sink, not
the reported path: each entry below names the input that really reaches it, or
says that none does.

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

🛑 **At the baseline, 56 became 61, and nothing on the dropped path changed.** The
baseline run no longer reported `AuthStartController:141`, and it reported
`NginxAccelHandoff:48` and `CaddyInterceptHandoff:53` four times each rather
than once: 56 − 1 + 6, and against the first run's re-run that is the whole
difference. Anything else that differs from the first run's tables is the
`LogoutController` move and the `DomainLedger` fix above, or a miscount there,
corrected below. No commit since the first run's re-run touched a file on the
dropped flow's path, and Psalm, its plugins and `psalm.xml` are unchanged. What
did change: Laravel 13.45.0 to 13.46.0 and Guzzle 8.6.2 to 8.6.5 (0761a47), and
nine commits across 42 files in `app/`. Psalm identifies a finding by
sink, predecessor, source and taint, lets the first call to reach it report it,
and merges flows where many states converge (`TaintFlowResolution.php:65`,
`:4340`, `:4358–4359`). So a change anywhere can add or drop a flow reported
through a shared node. That is the likely cause. It was not bisected.

## Fixed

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

### `TaintedHeader` ×28, `TaintedUrlScheme` ×4 — guarded at the sink (2026-12-13)

**The flows.** These are the §8.9.8 byte handoff (`NginxAccelHandoff`,
`CaddyInterceptHandoff`, ×8 each) and the serving path's `Location`
(`DocumentController`, ×6). Also here are the cache headers of the 304s,
the analytics beacon, the theme assets, the installation index and the
schema (×7, until now *not a finding*), and the translation notice's
`href`s (`TranslationNotice`, ×4, until now *not a finding*).

**Why they were accepted before.** A resolved path reaching a header is what
the handoff *is*. §4.3/2 keeps documentation bytes off PHP, so PHP names an
internal location and the edge serves the file. The real source is the request
path, read raw by `RejectNonCanonicalPath::rawPath()`. §8.9.6's
`CanonicalPath::reject()` refuses a control byte, raw or percent-encoded, on
every documentation route before its controller. So no CR or LF could reach a
header. That control stays.

**Why they are fixed now.** Merging the CI gate (RM-17) into the next branch
showed 15 *new* flows into the same sinks. One was a new source
(`RequireTokenCapability::throughBuild()`), and the rest were existing sources
reaching them by new paths. Each addition to one of these shared sinks was a
new baseline entry that someone had to judge. A guard at the sink holds for
every path:

- `App\Support\HeaderValue` refuses CR, LF and NUL in a header value. It is
  applied to the handoff's internal location and every header passed through
  it (`NginxAccelHandoff.php`, `CaddyInterceptHandoff.php`), to
  `DocumentController::redirect()`'s `Location`, and to every value
  `CacheDirectives::headers()` returns. That last one is why the cache-header
  flows went too. Its `@psalm-taint-escape header` is backed by
  `HeaderValueTest`, which runs every header-splitting byte through it.
- `App\Support\LocalPath` admits only a same-origin path: one leading
  slash, no second slash or backslash, no whitespace or control byte, and no
  `.` or `..` segment, raw or encoded. It escapes `redirect`, `url_scheme`
  and `url_path`, backed by `LocalPathTest`. `OidcTestLogin` stores and returns
  the return path through it. Its regex used to have no `D` flag, so `"/x\n"`
  passed. `OidcCallbackController` checks the path again at the redirect.
- `App\Support\HttpsUrl` admits an `https` URL to a bare host, with no
  userinfo, whose path passes `LocalPath`. It escapes `url_scheme`, backed
  by `HttpsUrlTest`. `TranslationNotice` links only an `href` that it or
  `LocalPath` admits. Its hrefs are a canonical origin plus a path, or a
  path alone.
- `LocalPath::withQuery()` sets the test login's `?status=` so that a stored
  path cannot override it, by a second `status`, an encoded name, `status[]`
  or a fragment (`TaintedUrlComponent`, one of the 15).
- `AuthorizationRequests::state()` (§8.24.10, RM-360) confines an OAuth
  `state` to RFC 6749's VSCHAR by rebuilding it from an allowlist, and
  `AuthorizationRequest::redirectTo()` percent-encodes it into the query of a
  redirect taken from the client's registration after an exact match, never
  from the request. No escape annotation was needed, so neither ceiling moved.
  `OAuthAuthorizationCodeTest::test_a_hostile_state_cannot_move_the_redirect`
  is the evidence.
- `ThemeController` redirects to the named route instead of
  `$request->url()`. `DriverRegistry` types its config read `mixed`: the
  plugin had typed it as the shipped empty default (`EmptyArrayAccess`).

**Verified by re-running**, as this file insists. A run with the baseline
reported nothing new. A run without it reported 29 flows where the baseline
held 61. The 32 that went are exactly the entries removed from
`psalm-baseline.xml`, and nothing else changed. The ceiling
`psalm_taint_baseline` went from 61 to 29 in the same change. 🛑 Removing them
is part of the fix, not tidying: Psalm matches a baseline entry by file, rule
and code. Leaving them would have quietly re-accepted these exact flows the
day a guard was removed.

**Enforced:** the private-asset containment self-test (§8.12.22,
`deploy/containment-self-test.sh`) still fetches a known private asset through
the real edge with no credentials and fails on any 200. `HandoffHeaderParityTest`
still holds the two edges to the same handoff.

### Sixteen flows through two bridges — removed at the bridge (2026-12-14)

**The flows.** On 2026-12-14 the run reported sixteen flows the baseline did
not hold: `TaintedFile` and `TaintedSSRF` into the archive readers and writer,
`TaintedFile` into `GeneratedStore` (×3) and `ChromeReingest`, `TaintedHeader`
into `PinnedCurlTransport`, and `TaintedHtml` (×2) into
`PolicyReachabilityChanged`'s mail. None of the sinks had changed. Two edits
merged that day, to `MysqlFulltextEngine` (RM-238) and `SharedOrigin` (RM-229),
gave Psalm new edges into graphs that were already joined in two places.

**The bridges.**

- Fifteen started at `RequireTokenCapability::throughBuild()`'s
  `$request->route('build')`, went into `Uuid::tryToBytes()` and came out of
  `Uuid::v7()`. That is a fresh key, which `v7()` made by handing the
  generator's text to `toBytes()`. Psalm joins a function's return across its
  callers, so every key DocUp mints inherited whatever route parameter
  `toBytes()` was last given, and travelled from there through the database
  into the sinks.
- One started at `DomainRefused::getMessage()`. Psalm treats a thrown message
  as input. `SharedOrigin::mismatch()` returned it to `docup:doctor`, and it
  reached the policy-change mail through `acrossAllOrganisations()`'s joined
  return.

🛑 **Not a finding.** A route parameter that `toBytes()` accepts is a UUID
whose structure has been checked, and no key that `v7()` returns was ever
derived from one. A refusal message is built from a fixed identifier and
DocUp's own detail.

**Changed:** the bridges, not the sinks, and with no annotation, so the
`psalm_suppressions` and `psalm_taint_baseline` ceilings stay where they were.

- `Uuid::v7()` returns `Str::uuid7()->getBytes()`. Asserted by
  `UuidTest::test_a_generated_key_is_the_bytes_of_a_canonical_version_7_uuid`.
- `SharedOrigin::mismatch()` builds its text from the refusal's identifier and
  detail, which is the same string the message holds. Asserted by
  `SharedOriginTest::test_doctor_fails_on_a_shared_hostname_that_mixes_levels`.

The run then reports no flow beyond the baseline. The scanner stack runs on
each release pull request into `main`, weekly and on a tag, and on no other
pull request (RM-374). So a flow that application code opens on a branch into
`development` waits for the weekly run or the next release.

### Eight flows from `validate()` — rebuilt at the source (2027-01-01, RM-842)

**Why they appeared.** `psalm/plugin-laravel` 4.39 treats what
`Request::validate()` returns as input; 4.25 did not. So administrator input
that was always there became visible to Psalm at once, and the upgrade to
Psalm 7.61 reported eight flows the baseline did not hold. No sink had changed.
Each was checked by hand before anything was changed, and none was reachable:

| flow | source → sink | why it was not reachable |
|---|---|---|
| `TaintedShell` ×1 | a repository URL (`RepositoryController:80`) → `proc_open` (`DockerRunnerDriver:579`) | `proc_open` is given an argv list, so no shell parses it, and the URL has passed §8.3.4's parser: `https` or `ssh` only, no remote helper, no whitespace or control byte (`ExitCriteriaRefusalsTest::test_it_refuses_a_hostile_repository_url`). |
| `TaintedFile` ×2, `TaintedSSRF` ×1 | a repository URL and a source account's host (`RepositoryCredentialController:47`) → `PinnedCurlTransport:63` | The egress chokepoint under *Compensated*: scheme allowlist, resolve-classify-pin, no redirects. |
| `TaintedSSRF` ×1 | a source account's host → `TlsHandshakeProbe:161` | Joined through `HostInspection`'s properties; the prober is only given a custom domain, and checks it with `AddressGuard` first (`TlsHandshakeProbeTest::test_a_private_address_is_refused_unless_it_is_asked_for`). |
| `TaintedRedirect` ×2 | a client's registered `redirect_uris` (`AgentClientsController:34`) → `AuthorizeController:52`, `SignInPages:48` | The redirect is the registered one after an exact match (`OAuthClient::redirect()`), `https` or loopback `http` only, and an error is redirected only once it is proven (`OAuthAuthorizationCodeTest::test_an_unregistered_redirect_or_unknown_client_is_shown_here_and_never_redirected`). That is OAuth working as designed. |
| `TaintedLdap` ×1 | a webhook's signing token (`RepositoryWebhookController:55`) → `ldap_read` (`LdapConnection:260`) | Joined through `SecretString::$value`, which Psalm shared across every instance. The DN read is the reader's own, as the directory returned it at sign-in and sealed (`LdapAuthenticator.php:400`). |

**Changed:** the sources, not the sinks, and with no suppression or escape, so
neither ceiling rose. `App\Support\Alphabet::only()` rebuilds a value one
character at a time from an allowlist and refuses any other character. It is
the rebuild `ClientIdentifier` already used (see *Compensated*), moved where
all three callers share it:

- `RepositoryUrl::parse()` rebuilds the host, account and path, and takes the
  scheme from a literal. The path keeps RFC 3986's characters and any byte
  from 0x80 up, as before; `"`, `<`, `>`, `\`, `^`, `` ` ``, `{`, `|`, `}`,
  `[` and `]`, which no URI path may hold, are now refused.
  `SourceAccounts::hostFor()` returns the parser's host, which it had
  already compared with the one given.
- `MetadataDocuments::redirects()` rebuilds each redirect URI a client
  registers from RFC 3986's characters, `[` and `]` included for `[::1]`.
- `SecretString` is `@psalm-taint-specialize`, so Psalm follows each
  secret on its own. This makes the analysis more exact, never less.
  `SecretRegistry::remember()`, which it calls, declares `write-caches`, which
  Psalm requires of a specialised class's constructor: the registry changes
  nothing a caller computes.

**Evidence:** `AlphabetTest`, `RepositoryUrlCharactersTest` and
`MetadataDocumentsRedirectsTest`. **Verified by re-running:** with the baseline,
no flow outside it; without it, the same 27 flows the baseline holds.

## Compensated

### `TaintedUrlComponent` ×1, `TaintedUrlScheme` ×2 — the reader return path

`LogoutController:88`, `AuthCallbackController:251` (×2). The first run also counted
`AuthStartController:141` here; Psalm no longer reports it (*Not a finding*).

A reader's `?return=` parameter reaches a `RedirectResponse` and, in the
callback, an interstitial document that puts it in a
`<meta http-equiv="refresh">`, an `href` and a `location.replace()`. 🛑 All
three would follow a `javascript:` URL, and the escaping around them does not
help: `htmlspecialchars` protects an attribute's syntax, not its scheme.

**The flows are real and the sinks are reachable.** What closes them is
§8.12.10's `ReaderHandoff::safeReturnPath()`, which every entry point calls
(`AuthStartController`, `HandoffController`, `LdapSignInController`,
`LogoutController`, `OidcStartController`, `SamlStartController`) and whose
first test is a leading single `/` — so the value cannot carry a scheme or an
origin.

🛑 **Both paths in are sanitised, which is the point worth checking.** The
`?return=` query parameter is obvious. The state cookie is not: a cookie is
client-held and therefore attacker-settable, so a value sanitised when the
cookie was *written* would prove nothing about what comes back.
`ReaderHandoffState::fromCookie()` passes the decoded path back through
`safeReturnPath()` (`ReaderHandoffState.php:112`) rather than trusting it —
verified, because if it did not, `AuthCallbackController`'s interstitial would
be reflected XSS.

**Changed:** five scheme cases (`javascript:`, `JavaScript:`,
`java\tscript:`, `data:`, `vbscript:`) added to the hostile corpus in
`HandoffSafetyTest::test_a_return_path_can_never_carry_an_origin`, bringing it
to seventeen inputs, and `safeReturnPath()` documents the flows and carries
`@psalm-taint-escape`.

🛑 **The annotation does not work, and that is recorded rather than
discovered later.** Re-running Psalm gave 56 findings, not 51. It is kept for
what it documents, not as a suppression; `psalm.xml` was the alternative and
would have been worse, because suppressing `TaintedRedirect` there would also
hide the next redirect that never came through this method. The scheme cases
were added first regardless — an annotation telling a scanner a value is safe,
with no test behind it, is only a way of turning the scanner off.

### `TaintedSSRF` ×3, `TaintedFile` ×4 — the archive readers

`ArchiveReaderFactory:36`, `TarArchiveReader:255`, `TarArchiveReader:291`, and
`ZipArchiveReader:132` (`TaintedFile` only).

`fopen($path)`, `fopen('compress.zlib://'.$path)` and `ZipArchive::open($path)`.
🛑 Psalm is right to call the first two SSRF: PHP resolves a stream wrapper in
`fopen`, so the call is a URL fetch whenever the path is attacker-influenced,
and `compress.zlib://http://host/` is the published way to chain the two.

**The control:** `ArchiveReaderFactory::open()` calls `is_file()` and
`is_readable()` before anything opens the path (`ArchiveReaderFactory.php:32`),
and `is_file()` is false for an `http://` URL — so a remote path cannot reach a
reader through the factory. The zip reader is constructed after that check
(`:48`).

**The control was a convention.** Every construction happened to go through the
factory; nothing said it had to.
`ArchitectureTest::test_an_archive_reader_is_only_constructed_by_its_factory()`
now says it for both readers, allowlisted by path so the exemption cannot be
claimed by writing the right words elsewhere.

Every source Psalm reports for these four is the `?domain=` artefact. The paths
that really arrive are the server's own: an upload's temporary file
(`VersionUploadController.php:79`), the runner's spool (`Spool.php:90`) and a
re-ingest archive (`ChromeReingest.php:154`). The control is what makes a
future caller that passes input harmless.

### `TaintedSSRF` ×4, `TaintedHeader` ×1 — the egress chokepoint and the TLS prober

`PinnedCurlTransport:58` (`TaintedSSRF` ×2, `TaintedHeader`),
`TlsHandshakeProbe:97` (`TaintedSSRF` ×2).

**The control:** §8.3.9's `HardenedEgressClient` — parse and refuse an embedded
credential, apply the allowlist, resolve and classify **every** address, detect
rebinding, pin, fetch, and refuse a 3xx rather than following it. The transport
receives a URL that step 3 has already pinned; `CURLOPT_RESOLVE` sends the
connection to the address `AddressGuard` cleared, with `FOLLOWLOCATION` off,
`MAXREDIRS` 0, `FRESH_CONNECT` on and `FORBID_REUSE` on.

**The flows.** A DNS answer (`SystemDnsResolver.php:28`) reaches
`CURLOPT_RESOLVE`, and it is what `AddressGuard` classifies before anything is
pinned. The TLS permission check's `?domain=` (`TlsPermissionController.php:34`)
reaches `CURLOPT_URL` only as a `rawurlencode`d query value sent to the
configured DoH endpoint (`DohRecords.php:155`). The header flow Psalm reports is
the `?domain=` artefact, by way of `X-DocUp-Delivery`
(`OutgoingWebhooks.php:232`). The real one is a tenant's forge token in
`Authorization` (`GitHubDialect.php:90`), and `formatHeaders()` throws on a CR
or LF in any name or value (`PinnedCurlTransport.php:263–264`):
`HardenedEgressClientTest::test_it_refuses_an_injected_header`.

**Re-baselined, 2026-12-13 (RM-177).** The baselined snippet is the whole
`curl_setopt_array` call. RM-177 added `CURLOPT_PROXY => ''` to it, which only
narrows where the request can go. The sources and the sink are as triaged
above, so the three entries were re-pinned to the new text, not re-triaged.

**Re-baselined, 2026-12-23 (RM-580).** The scheme allowlist was spread into
that call, which renumbered its two options into `CURLOPT_TLSAUTH_*`, so libcurl
restricted nothing. It is now a separate, checked `curl_setopt_array`, and the
call's answer is checked too. The change only narrows what the request may
speak. The sources and the sink are as triaged above, so the three entries were
re-pinned to the new text, not re-triaged:
`HardenedEgressClientTest::test_libcurl_refuses_a_scheme_the_transport_was_not_given`.

**A client's metadata URL (RM-362, §8.24.11)** reaches the same line from an
anonymous visitor's `client_id`, by design: DocUp fetches the document that says
who the client is. Psalm reported it as `TaintedFile`, because curl would follow
a `file:` URL. `ClientIdentifier::metadataUrl()` rebuilds the URL from a literal
`https://` and RFC 3986's own characters and refuses it when the result differs,
so no other scheme reaches curl. Psalm no longer follows the value past that
point. The SSRF half of the flow is still real, and the control for it is the
one above: `ClientIdMetadataDocumentTest` holds private, loopback and link-local
addresses, redirects and the operator's internal hosts to no fetch at all.

**The TLS prober** opens its own socket, inside `app/Egress`, to a custom
domain's host, which a tenant chose (`TlsProber.php:74`). It asks
`AddressGuard::inspect()` first (`TlsHandshakeProbe.php:51`), returns on a
refusal (`:53–55`) and connects only to the pinned address (`:57`, `:97`): the
same resolve, classify and pin. `AddressGuardTest` covers the guard; nothing
covers its use here (*Owed*).

**Enforced:**
`ArchitectureTest::test_only_the_egress_namespace_makes_outbound_requests()`
forbids `curl_init`, `curl_exec`, Guzzle, the `Http` facade, `fsockopen`,
`stream_context_create`, and constructing the transport, a second client or its
own `EgressOptions` anywhere outside `app/Egress`. So there is no second
outbound path by any of those. `stream_socket_client` is not on the list
(*Owed*).

## Not a finding

| finding | why not |
|---|---|
| `TaintedTimingComparison` `CredentialVault:135` | Compares a KEK **fingerprint** to decide whether to re-wrap. A fingerprint names which key encrypted a row; it is not a secret, and learning it grants nothing. |
| `TaintedTimingComparison` `ReaderSubject:84` | `in_array` while **de-duplicating** digests the server just computed. No remote party supplies either side and nothing branches on a secret. |
| `TaintedTimingComparison` `Restore:158` | Compares the key fingerprints a backup's manifest recorded with the running environment's (`keyFindings()`, `Restore.php:141–158`). A fingerprint is a truncated HMAC of a fixed context string (`KeyFingerprint.php:49`): it names a key without revealing it, and the comparison runs in an operator's CLI. |
| `TaintedTimingComparison` `VersionSlug:167`, `:182` | Slug collision check. Slugs are public — they are in the URL. |
| `TaintedTimingComparison` `ReaderProvisioning:335` | Compares a display label and a timestamp to detect directory drift. Not secrets. |
| `TaintedFile` `TarArchiveWriter:51`, `ChromeReingest:171`; `TaintedSSRF` `TarArchiveWriter:51` | The writer's path is always built by the server: the spool's `<build hex>-build.tar` (`BuildPipeline.php:1888`, `:1913`) or `sys_get_temp_dir()` plus `/reingest-<build uuid>.tar` (`ReingestChromeCommand.php:113`, `ChromeReingest.php:154`), which `:171` unlinks. The first run listed these as compensated without a trace; this is the trace. |
| `TaintedFile` `GeneratedStore:95`, `:104`, `:123` | §8.11.6's keys are `generated/<mount uuid>/<int revision>/<file>` (`GeneratedStore.php:72–81`, `:120`). `put()` is given literal names. `get()` is reached only for a name every route to it admits (`routes/docs.php:343`, `:349`, `:553`, `:558`) and the controller re-checks against `GeneratedStore::FILES` (`GeneratedFileController.php:81`), so input selects one of four constants and supplies nothing. |

### `AuthStartController:141` — no longer reported

The first run counted it as `TaintedRedirect`, compensated by the return-path guard.
Psalm no longer reports it, so it is in neither the baseline nor the table, and
it was not fixed: `git log -L` shows the redirect last changed in 7aa252c
(§8.12). The flow the first run saw was not the `?return=` one. It ran 65 steps
from `?domain=` (`HandoffController.php:65`) through `Uuid` and seven unrelated
classes, from `AnalyticsRecorder` to `DogfoodProvisioner`, and back into
`ReaderHandoff::startUrl()`. The redirect cannot leave DocUp anyway:
`startUrl()` fixes the origin to the configured dashboard
(`ReaderHandoff.php:466`), and the `return` it carries has been through
`safeReturnPath()` and `http_build_query()`. Why Psalm dropped it is under the
summary.

### `PolicyReachabilityChanged:93`, `:108` — no longer reported (2027-01-01)

Both were `TaintedHtml`, accepted as not a finding: `MailMessage::line()`
renders through Laravel's Markdown mailer, which escapes, and the content is a
policy-rule label a project administrator set, mailed to project
administrators. Psalm 7.61 with `psalm/plugin-laravel` 4.39 no longer reports
them, and the mail did not change, so their two baseline entries were removed
with the upgrade (RM-842) and the ceiling went from 29 to 27. Removing them is
the rule under *Fixed*: an entry left behind would quietly accept the same
flow if it came back.

## Owed

- ~~🛑 **The TLS prober's guard is untested where it is used.**~~ **Closed
  2026-12-23 (RM-783).** The guard is tested where it is used:
  `TlsHandshakeProbeTest::test_a_private_address_is_refused_unless_it_is_asked_for`
  fails if `TlsHandshakeProbe::probe()` stops calling `inspect()` or ignores
  its refusal. And `test_only_the_egress_namespace_makes_outbound_requests`
  now refuses `stream_socket_client(` outside `app/Egress` for anything but a
  literal `unix://` address, which is the runner's credential channel.
- 27 of the 61 flows baselined on 2026-12-10 were the `Uuid` artefact; how
  many of the 29 left still are has not been counted. Marking `App\Support\Uuid`'s
  helpers `@psalm-taint-specialize` should let Psalm follow them per call site,
  so those entries would become real flows or disappear. It is a code change
  and a re-baseline, so it is not done here.
- Psalm's `errorLevel` is 8 with individually listed suppressed handlers,
  never re-derived since the list was built from a real run. **Measured on
  2026-12-13:** with every handler removed, the tree reported only
  `MissingOverrideAttribute` and `NoValue` besides the taint flows, so 68 of
  the 70 suppressed nothing. Six were removed. That is exactly the room the
  six `@psalm-taint-escape` annotations on the sink guards above needed, since
  `psalm_suppressions` (74) counts both. **Proposed, for the maintainer:**
  remove the other 62 and lower the ceiling to 12. That needs
  `ScannerStackTest`'s "more than 20 handlers" evidence replaced, because
  `errorLevel="8"`, which the same test already asserts, is what keeps the
  type-checking half off. It was not changed here, because a gate test is
  not loosened inside the change it would let through.
