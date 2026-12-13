# Taint analysis triage

Psalm `--taint-analysis`, first run at the release gate (§9.4) and
baselined by CI-05. 61 flows, every one triaged below with its disposition
and the reason, plus one fixed when it was first run. `psalm-baseline.xml` accepts
exactly those 61, and CI fails on any flow that is not in it.

**Run:** Psalm 7.33.0 on PHP 8.5.13, `--taint-analysis`. The baseline was set
on 2026-12-10 (81dc312). A re-run in the app container on 2026-12-11
(`--no-cache --threads=4`, 112 s) reported the same 61 flows, rule for rule and
line for line. Config in `psalm.xml`; the job is `psalm-taint` in
`.github/workflows/scanners.yml`, which runs weekly, on a tag, and on a pull
request that changes the scanner stack.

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
| `TaintedHeader` | 29 | 0 | 22 | 7 |
| `TaintedFile` | 9 | 0 | 4 | 5 |
| `TaintedSSRF` | 8 | 0 | 7 | 1 |
| `TaintedTimingComparison` | 7 | 1 | 0 | 6 |
| `TaintedUrlScheme` | 6 | 0 | 2 | 4 |
| `TaintedHtml` | 2 | 0 | 0 | 2 |
| `TaintedUrlComponent` | 1 | 0 | 1 | 0 |
| **total** | **62** | **1** | **36** | **25** |

For every rule, compensated plus not a finding is the number of `<code>`
entries `psalm-baseline.xml` holds for it: 61 in all. The fixed flow is no
longer reported, so the baseline does not hold it. Psalm matches an entry by
file, rule and the code it flags, and counts them: four flows into one line are
four entries, and a fifth fails the gate. `TaintedRedirect` has no row because
Psalm no longer reports one; see `AuthStartController:141` under *Not a
finding*.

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
or LF in any name or value (`PinnedCurlTransport.php:254–255`):
`HardenedEgressClientTest::test_it_refuses_an_injected_header`.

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

### `TaintedHeader` ×21 — the §8.9.8 byte handoff and the serving path's headers

`NginxAccelHandoff:48`, `CaddyInterceptHandoff:53` (×4 each, the
`X-Accel-Redirect` value); `NginxAccelHandoff:63`, `CaddyInterceptHandoff:56`
(×4 each, the headers passed through it); `DocumentController:823` (×4,
`Location`); `DocumentController:1077` (`X-DocUp-Notice`).

A resolved path reaches a response header, which is what the handoff **is**:
§4.3/2 keeps documentation bytes off the PHP path, so PHP emits a header naming
an internal location and the edge serves the file. The value is a path the
resolver produced, not a request header — §8.9.4 forbids a trusted
project-resolution request header in any environment, and an architecture test
asserts no such header exists.

**The real source is the request path,** read raw by
`RejectNonCanonicalPath::rawPath()` (`RejectNonCanonicalPath.php:76–78`) and
never decoded. It reaches the storage key (`'html/'.$within`,
`Resolver.php:266`, handed off at `DocumentController.php:555`), the canonical
`Link` header that rides the handoff (`DocumentController.php:547`, `:552`,
`:606–613`), the slash and version redirects (`DocumentController.php:364`,
`Resolver.php:368–371`, `:441–444`) and the untranslated notice's `requested=`
(`Resolver.php:385`, `TranslationNotice.php:77`). The first run reported only
the `?domain=` artefact here; the request path first appears in the baseline's. The
logout `?return=` and the state cookie that Psalm also names arrive through the
shared properties above.

**The controls:**

- 🛑 §8.9.6: `CanonicalPath::reject()` runs on every documentation route before
  its controller (`routes/docs.php:225`, `:522`). It refuses a control byte,
  raw or percent-encoded (`CanonicalPath.php:123`, `:233`), a backslash
  (`:127`) and `//` (`:134`), and admits no raw byte outside `RAW_ALLOWED`
  (`:53`, `:194`). So no CR, LF, space, `<`, `>`, `"` or `;` reaches a header,
  and every `Location` is a same-origin path. Corpus cases `path-004` and
  `path-007`, in
  `CanonicalPathTest::test_a_hostile_path_is_refused_with_the_status_the_corpus_commits_to`.
- §8.9.7 and §8.8.1: a storage key is built only for a path the build's
  manifest lists (`Resolver.php:259`, `:279`), and in one place,
  `ManifestReader::storageKeyFor()` (`ManifestReader.php:350`).
- §8.9.8: Caddy serves the handoff only inside `intercept` and drops the header
  from the reply (`deploy/Caddyfile:131–138`, `:192`); nginx serves it from an
  `internal` location (`deploy/nginx.conf:68`). A reader cannot ask for the
  store directly. `HandoffHeaderParityTest`.

**Enforced:** the private-asset containment self-test (§8.12.22,
`deploy/containment-self-test.sh`) fetches a known private asset through the
real edge with no credentials and fails on any 200. It is one of the three
suites that run on every change however narrow.

## Not a finding

| finding | why not |
|---|---|
| `TaintedTimingComparison` `CredentialVault:135` | Compares a KEK **fingerprint** to decide whether to re-wrap. A fingerprint names which key encrypted a row; it is not a secret, and learning it grants nothing. |
| `TaintedTimingComparison` `ReaderSubject:84` | `in_array` while **de-duplicating** digests the server just computed. No remote party supplies either side and nothing branches on a secret. |
| `TaintedTimingComparison` `Restore:158` | Compares the key fingerprints a backup's manifest recorded with the running environment's (`keyFindings()`, `Restore.php:141–158`). A fingerprint is a truncated HMAC of a fixed context string (`KeyFingerprint.php:49`): it names a key without revealing it, and the comparison runs in an operator's CLI. |
| `TaintedTimingComparison` `VersionSlug:167`, `:182` | Slug collision check. Slugs are public — they are in the URL. |
| `TaintedTimingComparison` `ReaderProvisioning:335` | Compares a display label and a timestamp to detect directory drift. Not secrets. |
| `TaintedUrlScheme` `TranslationNotice:107` ×4 | Each `href` is a canonical origin, `'https://'.$row->host` (`CanonicalLocations.php:101`), plus a page path (`DocumentController.php:695`, `AddonsController.php:474`), passed through `escape()`. The scheme is a literal, so no input can choose it. |
| `TaintedHtml` `PolicyReachabilityChanged:93`, `:108` | `MailMessage::line()` renders through Laravel's Markdown mailer, which escapes. The content is a policy-rule label set by a project administrator, delivered to project administrators. The reported source is the `?domain=` artefact. |
| `TaintedHeader` `DocumentController:495`, `DownloadController:249` | The 304 answers. Every value is the server's: cache tags that are opaque ids (`CachePolicy.php:458`, §9.3.3), an ETag from the manifest's sha256 (`DocumentController.php:472`, `DownloadController.php:225`) and, for a document, the access decision's enum (`ReaderGate.php:373–382`). The reported source is the `?domain=` artefact. |
| `TaintedHeader` `AnalyticsBeaconController:266` | A cache policy with no tag (`CachePolicy::forAbsence()`) and, on a refusal, an `AnalyticsRefusal` value (`:250–266`). Nothing from the beacon reaches a header. |
| `TaintedHeader` `ThemeFontController:72`, `ThemeStylesheetController:68`, `IndexController:85`, `SchemaController:47` | Literal headers and a cache policy with no tags (`CachePolicy.php:214–219`, `:327–332`, `:339–347`; `CacheDirectives.php:60–67`). The first run grouped these with the byte handoff, but no path reaches them. |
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

## Owed

- 🛑 **The TLS prober's guard is untested where it is used.** `AddressGuardTest`
  covers the guard and `TlsProberTest` fakes the handshake, so nothing fails if
  `TlsHandshakeProbe::probe()` stops calling `inspect()` or ignores its
  refusal. And `test_only_the_egress_namespace_makes_outbound_requests` does not
  list `stream_socket_client(`, so a second raw socket outside `app/Egress`
  would pass it. Not a vulnerability today: the only such call outside
  `app/Egress` is the runner's Unix socket (`CredentialChannel.php:157`).
- 27 of the 61 flows are the `Uuid` artefact. Marking `App\Support\Uuid`'s
  helpers `@psalm-taint-specialize` should let Psalm follow them per call site,
  so those entries would become real flows or disappear. It is a code change
  and a re-baseline, so it is not done here.
- Psalm's `errorLevel` is 8 with 70 individually listed suppressed handlers
  (`psalm.xml`). The suppressions are type-inference noise, not taint rules — no
  taint rule is suppressed anywhere — but the list has never been re-derived
  since it was built from a real run.
