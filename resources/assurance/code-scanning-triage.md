# Code scanning triage

The findings in the repository's *Security* tab that are not fixed, and why each
is marked rather than fixed. GOVERNANCE.md ("Triage") says a scanner finding is
fixed or accepted with a reason. A dismissal there is a click that nobody
reviews, so the reasons are kept here, where a change to them goes through a
pull request.

Two other files already hold reasons, and this one does not repeat them:

- `psalm-baseline.xml` and `taint-triage.md`: the Psalm taint flows.
- `.trivyignore.yaml`: what the Trivy gates accept, each entry with a date
  it lapses.

The findings named there are marked on GitHub with a pointer to that file.

**Read on:** 2026-12-17, scan run 50162506864 of `main` at `a633f05`, 156
findings open (RM-308).

## What the scan reports and what it gates

`scanners.yml` uploads everything Trivy finds, whether or not a fix exists. It
fails a run only on a fixable finding that `.trivyignore.yaml` does not accept.
So when Debian ships a fix for one of the packages below, the image scan
fails, and the next image build picks the fix up. The marks below do not stop
that from happening.

## Debian 13 packages with no fix yet

Every one is marked *no-dsa, minor issue* by the Debian security team. That
means it will be fixed in a point release, not in a security update. In every
container DocUp runs except two, all capabilities are dropped and
`no-new-privileges` is set (`compose.yaml`, `x-app-hardening`), so a setuid
program there gains nothing. The two exceptions:

- **`runner`** (`compose.builds.yaml`) runs as root with `CHOWN`,
  `DAC_OVERRIDE` and `FOWNER`, beside the Docker socket. It has
  `no-new-privileges` and no `SYS_ADMIN`. Its rows below give their own
  reason where the general one does not hold.
- **The warden**, started by the runner for each build, runs as root with
  `NET_ADMIN` only. It is an Alpine image, so none of the Debian packages
  below is in it.

A service that adds a capability is named here: CodeScanningTriageTest
fails on one that is not.

| Package | CVE | Why DocUp is not exposed |
|---|---|---|
| libxml2 | CVE-2026-6653 | Use after free while reading a document type declaration. DocUp refuses a DTD before the parser sees one, in SAML responses and SVG logos, in any encoding since RM-307. |
| libxml2 | CVE-2026-74860 | Needs libxml2's Python bindings. PHP does not use them. |
| libxml2 | CVE-2026-86138, CVE-2026-86143 | Need strings or output over 2 GB. A SAML response is capped at 512 KiB, and a logo at the branding upload limit. |
| libxml2 | CVE-2026-86140 | In DTD validation, which DocUp never runs: no DTD reaches the parser. |
| libxml2 | CVE-2026-86142, CVE-2026-86144 | XPointer and XInclude. DocUp calls neither. |
| util-linux and the packages built from it (mount, login, bsdutils, libblkid1, libmount1, libsmartcols1, libuuid1, liblastlog2-2) | CVE-2026-76642, CVE-2026-78408, CVE-2026-78409, CVE-2026-78410 | Each needs a local user to run setuid `mount` or `nsenter` against an fstab entry. No container has such an entry, and with no capabilities and `no-new-privileges` the setuid bit gives nothing. The `runner` is already root, so a setuid bit gives it nothing either, and mounting needs `SYS_ADMIN`, which it does not have. |
| curl, libcurl4t64 | CVE-2026-8458 | Connection reuse with Negotiate (Kerberos) authentication. DocUp never asks for it. |
| curl, libcurl4t64 | CVE-2026-12064 | The `curl` command with `--proto-default sftp`. DocUp never runs the command. |
| libsqlite3-0 | CVE-2026-119373, CVE-2026-119374, CVE-2026-119379 | FTS5 and the session extension, reached through a database file an attacker supplies. DocUp keeps its data in MySQL and opens no SQLite file from outside. |
| libsqlite3-0 | CVE-2026-119586 | The `sqlite3` shell's `.recover`. Not installed or run. |
| libgssapi-krb5-2, libk5crypto3, libkrb5-3, libkrb5support0 | CVE-2026-137717 | Crashes a Kerberos KDC. These are client libraries, pulled in by LDAP and curl. DocUp runs no KDC. |
| perl, perl-base, perl-modules-5.40 | CVE-2026-9538 | Archive::Tar's memory use. DocUp reads archives with its own PHP reader, and no Perl runs on an upload. |
| libx11-6, libx11-data | CVE-2026-88806 | Needs a malicious X server. GD loads the library for XPM. DocUp opens no X connection. |
| ncurses-bin, ncurses-base, libtinfo6 | CVE-2025-69720 | The `infocmp` command. Never run. |
| libsystemd0, libudev1 | CVE-2026-16742 | In `systemd-homed`, which is not in the image. Only the client libraries are. |
| libacl1 | CVE-2026-54369 | A privileged process following a symbolic link it was handed, while setting or reading an ACL. In the hardened containers no process is privileged. The `runner` is: it is root with `DAC_OVERRIDE` and `FOWNER`, and it handles files from the build spool. But it sets and reads no ACL: it runs only the `docker` client, and it copies a build's output as a tar stream that a separate container writes as uid 10001 with no capabilities. |
| dpkg | CVE-2026-91094 | Unpacking a Debian source package. Only the image build runs dpkg, and it unpacks no source package. |

## A Go module in FrankenPHP with no fix

| Module | CVE | Why DocUp is not exposed |
|---|---|---|
| github.com/go-jose/go-jose/v3 3.0.5 | CVE-2026-116587 | Fixed in v4.1.6 only; no v3 release has the fix. It needs a JSON Web Key from an attacker. FrankenPHP links it through smallstep's certificate authority, which reads a client's key only in Caddy's `acme_server`. `deploy/Caddyfile` configures no `acme_server`, and its `admin off` means none can be added while it runs. |

## Scorecard

The OpenSSF Scorecard reads the repository's settings and habits, not its
code.

| Check | What is true |
|---|---|
| Code review | DocUp has one maintainer, and GitHub does not let authors approve their own pull requests (GOVERNANCE.md, "Who decides"). The score rises when a second maintainer joins. |
| Branch protection | The same: a rule requiring approval would block every merge. The ruleset on `main` requires a pull request, signed commits and the CI checks, and refuses deletion and force-pushes. |
| Maintained | Scorecard does not score a repository under 90 days old. This clears itself in February 2027. |
| Dependency update tool | Wrong: `.github/dependabot.yml` exists and Dependabot opens pull requests (#159). |
| SAST | The taint scan and the rest of the scanner stack run on each release pull request into `main`, weekly and on tags, not on every commit (§9.4, RM-374). The architecture tests and Larastan run on every pull request. |
| Fuzzing | No fuzzer. The abuse corpus (`tests/Fixtures/AbuseCorpus`, §9.4) feeds hand-written hostile inputs to every parser instead. |
| CII Best Practices | No badge has been applied for. Applying needs the maintainer's own account, and the badge is a public claim. |
| Pinned dependencies, `pip` and `npm` in the build images | Fixed by RM-309: the Python images install with `--require-hashes`, and the Node image with `npm ci` from a lockfile that carries each package's integrity hash. |

## CodeQL

| Finding | Why |
|---|---|
| `js/indirect-command-line-injection`, three in `tests/Browser` | The browser tests run the command in `DOCUP_*_SEED` to create their fixture. That is the variable's whole purpose. The command comes from CI's own workflow file, and these tests only run there or on a developer's machine. |

## Psalm

| Finding | Why |
|---|---|
| `TooManyArguments`, `WebhookController.php:152` | Wrong: Symfony's `Request::getContent(bool $asResource = false)` takes one argument. Psalm read a stub that has none. |
