<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Contributing to DocUp

DocUp executes arbitrary code from untrusted repositories and serves
attacker-controlled HTML on operator-owned domains. Most of the rules below
exist because of that one sentence. Where a rule has a reason, the reason is
written next to it — a constraint whose reason is missing gets removed by
someone who cannot see what it was protecting.

Found a vulnerability? **Do not open an issue.** See [SECURITY.md](SECURITY.md).

---

## 1. Developer Certificate of Origin

Every commit must be signed off. DocUp uses the
[DCO](https://developercertificate.org/) — not a CLA. You keep your copyright;
you assert that you have the right to contribute the code.

```bash
git commit -s -m "Fix the thing"
```

That appends one line, which must match your commit author identity:

```
Signed-off-by: Jane Developer <jane@example.com>
```

Set it once and forget it:

```bash
git config user.name  "Jane Developer"
git config user.email "jane@example.com"
```

Forgot on the last commit? `git commit --amend -s --no-edit`. Forgot across
several? `git rebase --signoff development`.

CI checks every commit in the pull request, not just the tip. We would rather
the robot told you than a maintainer did.

**Why DCO and not a CLA.** A CLA asks you to assign rights to an entity, and an
entity that holds assigned rights can relicense. §4.4 of the specification
pledges that DocUp will not become open-core. Not collecting the rights that
would make that possible is a stronger guarantee than promising not to use them.

## 2. Before you start writing

### 🛑 About the `§` references you will see everywhere

Code comments, commit messages and these governance files cite sections of a
numbered specification — `§8.9.6`, `§12.3`, `§17.4`. That document is
**maintainer-held and is not in this repository**: it is construction material,
excluded by `.gitignore` along with the build log and the architecture decision
records.

So a citation is a *stable label for a requirement*, not a link you can follow.
It is still the right thing to write — a reviewer and a maintainer can resolve
it, and a paraphrase drifts — but you do not need the document to contribute,
and nothing below assumes you have it.

What **is** here, and is enough:

1. **The architecture tests** (`tests/Arch/`). The invariants, executable. If
   you are wondering whether something is allowed, this is the answer with no
   interpretation in between.
2. **The operator and author guides** (`docs/`). What the product does, written
   for the people who run it. Built and served by DocUp itself, so they are
   never stale in the way a wiki is.
3. **The abuse corpus** (`tests/Fixtures/AbuseCorpus/`), and especially its
   `README.md`. Every case is something that was once possible or nearly was,
   with the reasoning written out. It is the closest thing in the repository to
   the threat model, and it is better reading than a threat model because every
   entry is also a test.
4. **The code's own comments.** The house style is to put the reason beside the
   rule, so a constraint whose reason is missing gets deleted by someone who
   cannot see what it was protecting. If you find a rule with no reason beside
   it, that is a bug worth reporting on its own.
5. **The voice guide** ([`VOICE.md`](VOICE.md)). How DocUp writes: in the
   interface, the documentation and the README. Text a reader sees is held to
   it in review, the same as code is held to the tests.
6. **The brand guidelines** ([`BRAND.md`](BRAND.md)). The logo, colours and
   type, for anything that carries the DocUp name: slides, posts, the website.

**If a requirement looks wrong, say so in the pull request.** The specification
has an amendment protocol — a failed assumption is struck in place, marked
**FAILED** with its phase and date, and what it cost is recorded, because a
failed assumption with its consequence written down is more valuable than a
deleted one. You do not need access to the document to invoke it; describe what
you found and a maintainer will amend it. Silently diverging is the one thing
that will get a pull request closed unread.

Open an issue before a large change. A rejected pull request is a worse outcome
for you than a redirected issue, and scope is the usual reason for rejection.

## 3. Local setup

```bash
cp .env.example .env
sed -i "s|^APP_KEY=$|APP_KEY=base64:$(openssl rand -base64 32)|; s/^DOCUP_AUDIT_KEY=$/DOCUP_AUDIT_KEY=$(openssl rand -hex 32)/; s/^DB_PASSWORD=$/DB_PASSWORD=$(openssl rand -hex 24)/; s/^DB_ROOT_PASSWORD=$/DB_ROOT_PASSWORD=$(openssl rand -hex 24)/; s/^DB_MAINTENANCE_PASSWORD=$/DB_MAINTENANCE_PASSWORD=$(openssl rand -hex 24)/" .env
export COMPOSE_FILE=compose.yaml:compose.source.yaml:compose.dev.yaml:compose.builds.yaml:compose.builds-source.yaml
docker compose -f compose.images.yaml create
docker compose up -d
docker compose exec app composer install
docker run --rm -v "$PWD":/app -w /app node:24-alpine sh -c 'npm ci && npm run build'
docker compose exec app php artisan docup:install
docker compose up -d
docker compose exec app php artisan docup:doctor
```

`compose.source.yaml` mounts this directory over the code in the images, so an
edit is live. An installation never uses it: it runs the images' own code,
read-only (`compose.yaml`). `COMPOSE_FILE` saves naming the five files on every
command; on Windows the separator is `;`. The last two are for building
documentation, which is off without them: the runner they add holds your
Docker's socket, so leave them out if you are not working on builds. The `sed`
line is the README's: `.env.example` ships the keys and database passwords
empty, and `docker compose up` refuses to start without the passwords. The
second `up` picks up anything `docup:install` writes to `.env`.

🛑 **Both build steps are required and neither is optional on a fresh clone.**
`vendor/` and `public/build/` are gitignored, and `compose.source.yaml` mounts
the source tree over the image's `/app` — so a clone has neither, and `php artisan`
cannot even start without the first one. Skipping the second leaves every
dashboard page rendering a blank body while documentation serves perfectly,
which reads as a broken installation rather than an unbuilt one;
`docup:doctor` fails on it by name.

Note `composer install` **without** `--no-dev` here: the quality gates below
are dev dependencies.

`compose.dev.yaml` adds MailPit and phpMyAdmin, both bound to loopback only.
🛑 They are **absent from `compose.yaml` as images**, not merely disabled, and a
test asserts both halves — absent from production, present in development.
A test that only checked absence would pass if someone deleted them from both.

🛑 **The dashboard and documentation origins must be different registrable
domains or the application refuses to boot** (§8.1.4). `app.example.com` and
`docs.example.com` are *not* separate — they share `example.com`, so a cookie
or a stored XSS crosses between them. This will be the first thing that stops
your container starting, and it is working as intended.

## 4. The quality gates

§9.4 defines three tiers, and CI runs them in two places:

- **Every pull request** into `development`, a `project/` branch or a
  `release/` branch runs the fast tier (`.github/workflows/checks.yml`) in
  about five minutes: the baseline below, the whole suite in four shards, the
  install from the README with both self-tests, and the threshold, sign-off,
  classification, ASVS and abuse-corpus checks.
- **The release pull request** into `main` runs everything: the whole gate on
  both PHPs (`gate.yml`), mutation testing, the build sandbox, both edges, the
  identity providers, the restore drill, the scanner stack and the
  performance budgets. What it finds is fixed on a `bugfix/` branch off the
  release branch.
- **Coverage** is measured after every merge to `development` and on the
  release pull request into `main` (`.github/workflows/coverage.yml`), and
  reported to [Codecov](https://app.codecov.io/gh/DocUpHQ/DocUp). It never runs
  on a feature pull request, so it never delays one, and it is a report, not a
  gate.
- **Code quality and security findings** come from
  [SonarQube Cloud](https://sonarcloud.io/project/overview?id=DocUpHQ_DocUp),
  which analyses every pull request and every push to `development` on its own
  servers and comments on the pull request with what it finds: bugs,
  security issues, duplication and complexity in the code the change touches.
  Its scope is `.sonarcloud.properties`. It is a report, not a gate: no branch
  rule requires it, and a finding is weighed as a reviewer's comment is.

You can run all of the baseline locally:

| Gate | Command |
|---|---|
| Style | `./vendor/bin/pint` |
| Static analysis, level 8 repo-wide | `./vendor/bin/phpstan analyse` |
| Static analysis, level 9 in the strict namespaces | `./vendor/bin/phpstan analyse -c phpstan-strict.neon` |
| Tests | `./vendor/bin/pest` |
| Data classification | `php artisan docup:classify --check` |
| Dependency advisories | `composer audit` |

Level 9 applies to every directory `phpstan-strict.neon` lists. §9.4 names
four, `app/Serving`, `app/Auth`, `app/Artifacts` and `app/Config`, and each of
those has a `README.md` saying why. The others were added phase by phase,
under the same argument, and the file gives each one's reason beside it. The
list only grows: code that decides whether a byte is public does not get to be
vague about a type.

🛑 **Never lower a gate to make a change pass.** Thresholds are committed
configuration, and CI fails when one decreases. That check is the only control
on them: with one maintainer, no second approval stands behind it (see
[GOVERNANCE.md](GOVERNANCE.md)), and the change that lowers the bar is the
change that would be reviewing its own pull request. If a gate is genuinely
wrong, propose the amendment and say what it costs. Do not route around it.

## 5. Tests

Every behaviour change ships with tests **in the same commit**. Not the next
one.

- Every requirement marked 🛑 in the specification gets at least one test that
  would **fail if the requirement were violated**. A test that passes whether or
  not the rule holds is worse than no test, because it reads like coverage.
- Security-critical changes additionally append a named case to the permanent
  **abuse corpus** (§9.4). The corpus is **append-only**: cases are never
  deleted, never rewritten, and never relaxed to accommodate a change in
  behaviour. It is the project's memory of every hostile input anyone has
  thought of.
- Every migration that creates columns classifies them **in the same migration**
  (§8.22.7). An unclassified column cannot be covered by subject-access export
  or erasure, and the first one forgotten is the one that matters.
- Tests that exercise `BINARY(16)` keys, generated columns or `FULLTEXT` run
  against **real MySQL**. SQLite would pass while proving nothing.

### Scope the run

A full suite run is a release activity, not a per-change reflex.

| When | Run |
|---|---|
| While working | `./vendor/bin/pest --dirty` or `--filter=...` |
| Finishing a unit of work | The affected suites, plus Pint, PHPStan and the architecture tests |
| Touching a frozen interface, or before a release | `./vendor/bin/pest --parallel` |

🛑 **Three things always run, however narrow the change**, because they are fast
and they guard the catastrophic class:

- the **architecture tests** (`./vendor/bin/pest --filter=Arch`);
- the **private-asset containment self-test** (§8.12.22) — fetches a known
  private asset through the real edge with no credentials and fails on any
  `200`;
- the **build-network isolation self-test** (§8.5.12).

CI runs the whole suite on every pull request, in four shards side by side,
and the whole gate on every release. That is CI's job; you do not need to
duplicate it locally.

## 6. Code

Code is written to be read, audited and maintained by people who did not write
it.

- **Comments explain *why*, never *what*.** The code already says what. Where
  code implements a 🛑 requirement or a non-obvious security boundary, cite the
  section — for example, a comment reading "§8.9.6 — reject before any cache
  lookup; this ordering is the whole defence".
- **PHPDoc on every public method**, with the types and the exceptions thrown.
- **Match the surrounding code.** Its naming, its idiom, its comment density.
  Consistency beats personal preference, including ours.
- **SPDX headers on every new first-party file**, before `declare(strict_types=1)`.
- Some invariants are enforced by architecture test rather than by review, and
  they are listed in §4.3. Do not fight them: UUIDv7 `BINARY(16)` keys with
  exactly one allowlisted `AUTO_INCREMENT`; security tokens CSPRNG, stored
  hashed and **never** UUIDv7 (v7 embeds a readable timestamp); one
  `ArtifactIngestor`, one `Resolver`, one `EffectiveAccess`, one
  `HardenedEgressClient`, each the sole call site; documentation bytes never
  traverse PHP; no trusted project-resolution request header, in any
  environment; private content never carrying a public cache directive; and no
  `EntitlementResolver` or licence-key path, because there is no open core.

## 7. Branches, commits and pull requests

### Branches

DocUp works in Gitflow (§15.6). Open each pull request into the branch your
work came from: `development` for nearly everything.

| Branch | Holds | Starts from | Merges into |
|---|---|---|---|
| `main` | production: every commit is a release, or on its way to one | — | — |
| `development` | the next release, staged | `main`, once | `release/` branches, which take it to `main` |
| `feature/<name>` | one piece of new functionality | `development` | `development`, when it is known to work |
| `project/<name>` | features that cannot ship without each other | `development` | `development`, when all of it is ready |
| `bugfix/<name>` | a fix to something that already exists | `development` or a `release/` branch | the branch it started from |
| `release/<MAJOR.MINOR.PATCH>` | one release being built and regression-tested | `development` | `main` |

- **A feature that needs another goes in a project.** Branch
  `project/<name>` from `development`, open each `feature/` branch into it,
  and merge `development` into it as `development` moves, so it does not drift.
  The project merges into `development` when every part of it is ready.
- **A release takes fixes, not features.** A `release/` branch accepts
  `bugfix/` pull requests only. A feature that misses a release waits for the
  next one.
- **`<name>`** is letters, digits, `.`, `_` and `-`, with no further `/`:
  `feature/RM-374-gitflow`, `bugfix/dns-records`.

The `branch flow` check fails a pull request that goes anywhere else: a
`feature/` branch into `main`, say, or a `bugfix/` branch into a project.
Dependabot opens its pull requests into `development`.

### Commits and pull requests

- **Branch per unit of work.** `main` is always releasable (§15.6), because
  nothing reaches it but a release.
- **Imperative subject**, with the phase and the specification section in the
  body:

  ```
  Add the credential-free artifact fetcher

  Phase 06: §8.5.7. Credentials reach the fetcher only through a file
  descriptor, never the environment or the command line, because both are
  readable from inside the build container.

  Signed-off-by: Jane Developer <jane@example.com>
  ```

- 🛑 **Stage explicit paths.** Never `git add -A`, `git add .` or `git commit -a`.
  One careless bulk add is how a secret or a scratch file enters history
  permanently. Run `git status --short` before every commit and read it;
  anything unexpected is a stop, not a shrug.
- 🛑 **Never commit secrets** — no `.env`, no keys, no certificates, no tokens.
  Not in fixtures, not in test data, not commented out. Use the project's seed
  and example-config files for test values.
- **Documentation is part of the change.** Update the guides for people (`docs/`,
  `README.md`) and the pages for AI agents (`AGENTS.md`, `agents/`, `skills/`)
  in the same pull request, or say why they need no change.
- Keep pull requests to one concern. Say what you verified and what you could
  not. "I could not test the nginx profile" is useful; silence is not.

## 8. Reviews

Maintainers aim to triage within the SLAs in [GOVERNANCE.md](GOVERNANCE.md), which states them in working days. A review that asks for
changes is not a rejection — most changes to the serving and authentication
paths go round twice, including ours.

If a review asks "why is this safe?", the answer belongs in a comment in the
code, not only in the pull request thread. The next reader will not have the
thread.

## 9. Licence and marks

Contributions are licensed under Apache-2.0 (`LICENSE`). You retain your
copyright. The licence covers the software, not the name or the logo — see
[TRADEMARKS.md](TRADEMARKS.md), which also confirms that forking is always
allowed, including in disagreement with us.
