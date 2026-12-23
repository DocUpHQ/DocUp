<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Governance

What the project commits to, in figures rather than adjectives. An evaluator
asking "how long is this version supported?" should get a number from this file
and not from a conversation.

Related files: [LICENSE](LICENSE), [NOTICE](NOTICE),
[CONTRIBUTING.md](CONTRIBUTING.md), [SECURITY.md](SECURITY.md),
[TRADEMARKS.md](TRADEMARKS.md), [`.github/CODEOWNERS`](.github/CODEOWNERS).

## Licence and provenance

| | |
|---|---|
| Licence | Apache-2.0, for the whole repository |
| Contribution terms | Developer Certificate of Origin — `git commit -s`, no CLA |
| Copyright assignment | **none**, and that is structural |
| Per-file licensing | SPDX headers on every source file, checked in CI |
| Third-party attribution | `NOTICE` carries what Apache §4(d) requires; the dependency inventory is the SBOM published with each release |

🛑 **No contributor licence agreement, and no copyright assignment.** This is
not a preference, it is what makes "no open core" structurally true rather
than promised: only an entity that holds assigned rights can relicense, so a
project that never collects them cannot later put a feature behind a plan. An
architecture test fails the build if an entitlement check appears in the code;
this is the same guarantee at the legal layer.

## Releases

| | |
|---|---|
| Versioning | semantic, `MAJOR.MINOR.PATCH` |
| Release identifier | the `RELEASE` file at the root of the tree: the release's number in the tagged commit, `unreleased` in every other. The release workflow refuses a tag the file does not match, and `docup:upgrade` reads its stamp from it. |
| Minor cadence | roughly every 8 weeks, when there is something worth shipping |
| Patch cadence | as needed; a security patch does not wait for a cadence |
| Branches | Gitflow: work lands on `development`, and reaches `main` only through a `release/MAJOR.MINOR.PATCH` branch ([CONTRIBUTING.md](CONTRIBUTING.md), section 7) |
| `main` | production, and always releasable |
| Tags | `vMAJOR.MINOR.PATCH` on a commit on `main`, signed by a key listed in `.github/allowed_signers` on `main`; the release workflow refuses any other tag before it builds anything, and verifies the signature it makes over the assets |
| Release assets | the source archive, two SBOMs (CycloneDX and SPDX) each attested against it, a signature over all three, and `VERIFYING.md`; published only after the gate passes on the tagged commit |

"Roughly every 8 weeks" is deliberately not a promise of a release every 8
weeks. A project that ships on a calendar ships what is ready on the day; the
cadence is the *upper* bound on how long a merged fix waits.

To cut a release:

1. Branch `release/MAJOR.MINOR.PATCH` from `development`, commit `RELEASE` as
   that number, and open its pull request into `main` straight away. That
   pull request is where the whole gate, the scanner stack and the
   performance budgets run, again on every push to it.
2. Fix what they find on `bugfix/` branches off the release branch, each in a
   pull request into it. Nothing else goes into a release.
3. When everything passes, merge the pull request into `main` with a merge
   commit, and tag that commit `vMAJOR.MINOR.PATCH`, signed. The tag starts
   the release workflow, which runs the gate once more on the tagged commit
   before it publishes anything.
4. Bring the release back: branch `bugfix/MAJOR.MINOR.PATCH-back` from `main`,
   set `RELEASE` back to `unreleased`, and open it into `development`. A
   number left in place would make every later development tree claim to be
   that release.

### Supported versions

**The current minor and the one before it.** Two minors, which at the cadence
above is around four months.

| Version | Fixes | Security fixes |
|---|---|---|
| current minor | yes | yes |
| previous minor | data loss and failure to boot only | yes, for High and Critical |
| anything older | no | no |

🛑 The window is two minors because **everything else in the product is already
two minors**: the supported upgrade jump is at most two minors
(`docup:upgrade` refuses more), the expand/contract rule holds a removed column
for two minors so a rollback works, and the public contracts deprecate over two
minors. A support window shorter than those would strand an installation that
followed the documented upgrade path; a longer one would promise fixes for a
release whose rollback story has already expired.

### Backports

A fix is backported to the previous minor when **all** of these hold:

1. it is a security fix rated High or Critical, or data loss, or a failure to
   boot;
2. it applies without a schema change — a backport that needs a migration is
   not a backport, it is a minor release;
3. it does not change a public contract.

Anything else waits for the next minor. The second condition is the one that
decides most cases, and it exists because an operator on the previous minor
chose stability: handing them a migration is the opposite of what a patch is
for.

## The three public contracts

Three things are independently versioned and carry a **two-minor deprecation
policy**: a contract version that is deprecated in `1.5` keeps working through
`1.7`.

| Contract | Version field | Where it is documented |
|---|---|---|
| `.docup.yaml` schema | `version:` in the file | the published JSON Schema at `/_/schema/docup-yaml/v1.json` |
| the `/_/addons` payload | `version` in the JSON | the operator guide's reader-chrome page |
| REST API v3 | the `/v3/` path segment | the generated OpenAPI document |

🛑 The addons payload is on this list for a reason that is easy to miss: it
becomes a de-facto public API the moment anyone writes a custom theme against
it, and versioning it after that is not possible. It was versioned before it
had a single consumer.

A new major version of a contract is a **new URL or a new field value**, never
a change of meaning to the old one. `v1` keeps saying what `v1` said.

## Triage

Measured in working days, from when a maintainer could reasonably have seen it.

| | Response |
|---|---|
| Security report | acknowledged in 3, assessed in 10 — see [SECURITY.md](SECURITY.md) |
| Bug report | triaged in 5: labelled, and either accepted, asked about, or declined with a reason |
| Feature request | triaged in 10, and checked against the non-goals first |
| Pull request | first response in 5 |
| Scanner finding: a code-scanning alert, or an issue `scanners.yml` opened | triaged weekly: fixed, or accepted in its committed baseline with a reason |
| Dependabot pull request or alert | triaged weekly: merged, or closed with a reason |
| Secret-scanning alert | handled as a security report, with the credential revoked before anything else |

🛑 **Weekly is a choice, not a derived figure.** It matches the scanners'
Monday run, so each week's findings are read before the next week's arrive,
and a maintainer may tighten it. A scanner finding is triaged when it is fixed,
or when it is accepted in the baseline its gate reads: `psalm-baseline.xml`, an
expiring entry in `.trivyignore.yaml`, or a `nosemgrep` comment with its reason.
Dismissing an alert in the security tab is not triage, because no gate reads
the security tab.

"Triaged" is not "fixed". A triage that declines something is a triage: the
non-goals list exists so that "no, and here is why" is a complete answer rather
than a disappointment.

🛑 A feature request is checked against the **non-goals** before anything else,
and a request that is on that list is closed with the entry that covers it.
Each exclusion was recorded with its reason, so this is a citation and not a
judgement call made again from scratch.

## Security releases

The process, in order, so a reporter knows what happens after they press send.

1. **Private intake.** GitHub private vulnerability reporting, which gives both
   sides a private fork and a thread.
2. **Assessment**, within 10 working days: severity, affected versions,
   whether the current threat model already documents it.
3. **A private fork** is where the fix is written. Not a branch — a branch on
   this repository is public, and a commit message is a disclosure.
4. **An embargo date agreed with the reporter.** If a fix will take longer than
   90 days we say so and explain why rather than letting the clock run out
   quietly.
5. **A CVE**, requested through GitHub's CNA for anything a self-hosted
   operator must act on. An advisory without an identifier does not reach the
   scanners operators actually run.
6. **Coordinated release**: the patched versions, the advisory and the CVE
   publish together, with the backport policy above deciding which minors get
   the fix.
7. **Credit** to the reporter unless they ask otherwise.

🛑 Step 3 is the one that gets skipped under pressure, and it is the one that
cannot be. The fix is also the exploit: a public commit titled "reject the
path before the cache lookup" tells a reader exactly what to try against every
installation that has not upgraded yet, and most installations of a
self-hosted product upgrade in weeks, not hours.

## Who decides

DocUp has one maintainer. [`.github/CODEOWNERS`](.github/CODEOWNERS) assigns
every path to the maintainers, and lists separately the paths whose failure
mode is silent — a lowered threshold, a weakened invariant, a changed
identifier scheme: the quality-gate thresholds and the workflows, the
architecture invariants and the abuse corpus, the identifier and origin layers,
and the security policy.

🛑 One control on the gates, not two. The CI gate **fails when a threshold
decreases**. Code-owner review is not a second control while there is one
maintainer: GitHub does not let an author approve their own pull request, so
requiring it would block every merge, and no second person reviews the change.
Nor is the threshold check independent of the change it checks, because a pull
request that edits the workflow edits the check that runs on it. A failing
check stops a merge only where a ruleset on `main` requires it. With a second
maintainer, code-owner review could be required, and the gates would have two
controls.
