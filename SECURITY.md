<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Security policy

DocUp executes arbitrary code by design and serves attacker-controlled HTML on
operator-owned domains. We would rather hear about a problem early and awkwardly
than late and politely.

## Reporting a vulnerability

Use **GitHub private vulnerability reporting** on this repository
(Security → Report a vulnerability). That gives us a private fork to work in and
you a place to see progress.

Please do not open a public issue for anything exploitable.

If you cannot use GitHub, write to **security@docup.co.uk**. The same address is
in [`security.txt`](resources/well-known/security.txt).

## Supported versions

Security fixes go to the versions named in
[GOVERNANCE.md, "Supported versions"](GOVERNANCE.md#supported-versions).

## What to expect

| | |
|---|---|
| Acknowledgement | within 3 working days |
| Initial assessment | within 10 working days |
| Fix or mitigation plan | agreed with you before any disclosure |
| Credit | yours unless you ask otherwise |

We will agree an embargo date with you. If a fix is going to take longer than
90 days we will say so and explain why rather than letting the clock run.

## Scope

In scope, and taken seriously:

- Anything that lets one tenant read another tenant's private documentation.
- Anything that lets built documentation reach the dashboard session.
- Build sandbox escape, or a build reading credentials it was not given.
- Cache poisoning, or private content entering a shared cache.
- Authorisation bypass on the documentation serving path.

Known and documented, so not a report unless you can do better than the stated
limit:

- Path-prefix access rules are **best-effort** and cannot scrub cross-references
  or anchors out of surrounding HTML. The [access guide](docs/operator/docs/access.md)
  says so.
- An installation running `DOCUP_UNSAFE_SINGLE_ORIGIN` has deliberately traded
  the origin-separation invariant for a degraded, all-public mode.
- Anything behind a flag in the unsafe-modes registry, when that flag is set.

## Our own threat model

Three things in this repository carry it. If you are looking for somewhere to
start, start with the first.

- [The abuse corpus](tests/Fixtures/AbuseCorpus/README.md): every attack we have
  thought of or been caught by, what must happen instead, and the test that
  proves it.
- [The security self-assessment](resources/assurance/security-self-assessment.md):
  what has been looked at, how, what was found, and what has not been tried.
- [The ASVS self-assessment](docs/operator/docs/asvs.md): requirement by
  requirement, including the ones DocUp does not meet.

These are our own assessments. No independent party has tested DocUp.

One difference between the two edges is worth knowing before you report it.
nginx refuses to follow a symbolic link in the artifact tree
(`disable_symlinks on`). Caddy, the default edge, has no such setting and
follows one. DocUp therefore keeps links out of the tree everywhere one could
enter: ingest refuses them, a restore refuses a backup that holds one, and
`docup:doctor` fails if the tree holds one.
