# Running it

## The services that must actually be running

| Service | What stops if it is not running |
|---|---|
| `worker` | builds never start; the queue grows silently |
| `scheduler` | the daily signed audit anchor and the retention purge never run |
| `runner` | builds are admitted and never execute |

The scheduler is easy to forget and expensive to forget: the audit chain's
daily anchor is what makes the log verifiable after the fact, and nothing
reports its absence except `docup:doctor`.

🛑 It also carries one job nothing else can do. `docup:readers:maintain` retires
grant signing keys whose stand-down window has passed, and three of the four key
states are reached by a clock — so without the scheduler a stood-down key stays
in the published JWKS indefinitely. Nothing breaks, and the rotation you thought
you completed is not complete. See **Who may read it** for the four states.

## The build sandbox

Every build runs in a container with no route to the database, no route to
another build, and egress only through an allowlisting proxy. The runner
refuses to start if the sandbox can reach the database — that check is a real
connection attempt from inside a sandbox, not a configuration read, because a
network policy that fails to apply looks exactly like one that works.

A build gets:

- a checkout performed by DocUp, with no repository code running during it,
  and the credential passed by file descriptor so it is never in an argument
  list or an environment variable;
- a fixed command template, so a repository's configuration contributes
  values and never argv;
- hard caps on time, memory, disk and log size.

🛑 **No project-scoped input reaches a build container** in the default mode:
no project environment variable, no secret, no branding value, no canonical
URL and no mount path. That is what lets three projects share one build of one
component, and it is enforced by an architecture test rather than by review.

## Backups

Back up three things, and they are independent:

1. **the database** — projects, versions, manifests, audit events, **and the
   Ed25519 grant keypair**. The manifest is the pointer; losing it loses which
   build was being served.
2. **the artifact store** — the built documentation itself. Write-once, so an
   incremental backup is cheap and a restored artifact is byte-identical.
3. **`.env`** — specifically `APP_KEY`, `APP_PREVIOUS_KEYS` and
   `DOCUP_AUDIT_KEY`. Envelope-encrypted secrets are unreadable without the
   first two; the audit chain cannot be verified without the third.

Restoring the database without the artifact store gives you a site that
resolves every URL and serves nothing. Restoring the artifact store without
the database gives you bytes nobody can find.

🛑 The grant keypair is **in** the database and sealed with `APP_KEY`, so it is
covered by (1) and (3) together and by neither alone. Losing it is not a
disaster — every reader re-signs in — but losing `APP_KEY` while keeping the
database means the installation holds a signing key it cannot open, which
`docup:doctor` reports as a failure rather than as an outage.

## Proving the audit log was not altered

Two commands, and the difference between them is the whole point.

`docup:audit:verify` walks each chain, recomputes every event's HMAC and checks
the daily anchors' signatures. It answers: *is this log internally consistent?*

That is a narrower question than it looks. Somebody holding the database **and**
`DOCUP_AUDIT_KEY` can rewrite an event, re-chain every hash after it, re-sign
the day's anchor with the real key, and the answer comes back clean. The
append-only triggers refuse the **application**; they do not refuse a database
administrator who can drop a trigger.

So set a second store:

```dotenv
DOCUP_AUDIT_ANCHOR_DIGEST=/var/lib/docup/audit-anchors.jsonl
```

`docup:audit:anchor` then writes each day's signed head to that file as well as
to `audit_anchors`. One short JSON line per anchor, each naming the hash of the
line before it, so a deleted line is detected from the file alone.
`docup:audit:verify` compares the two stores in both directions and reports:

| What it finds | What it means |
|---|---|
| `anchor disagrees with the digest` | the same day anchored two different heads. One of the two stores was rewritten. |
| `anchor missing from the database` | the digest holds an anchor `audit_anchors` no longer does. An anchor was deleted. |
| `anchor not in the digest` | either the digest was not configured that day, or a row was inserted straight into the table. |
| `digest chain broken` | the digest file itself has been edited. |

🛑 Put the file where the **database server cannot write it**, and copy it
off-box. On a single-host install the database and the digest share a disk, and
anybody who reaches one reaches the other: that install has a tidier audit trail
than it had, and not an independent one. `docup:doctor` reports which of the two
you have, and reports a warning when no digest is configured at all rather than
letting a green `audit:verify` imply more than it proved.

The digest is never consulted to decide whether the chain is **valid** — only
whether the two stores **agree**. Losing it costs you that comparison and
nothing else.

Rotating `DOCUP_AUDIT_KEY` is a separate operation with its own design problem
(events signed with the old key must stay verifiable) and it is **not
implemented**. `docup:keys:rotate` covers `APP_KEY` and the envelope-encrypted
secrets; the audit key is not in it. Treat `DOCUP_AUDIT_KEY` as permanent for
the life of the installation, and back it up accordingly.

## Retention

Build logs, audit events and swept artifacts each have their own retention,
and the purge runs from the scheduler. Audit events are purged by dropping a
partition rather than deleting rows, which is why the append-only trigger does
not get in its way.

Garbage collection is two-phase: a terminal build older than 24 hours is
marked, swept to a quarantine prefix, and deleted 14 days later. A **failed**
build skips both — it can never have been published, so the age floor and the
quarantine buy nothing.

## When DocUp is down

This manual builds with plain `mkdocs build` and no DocUp involved. That is
deliberate: a documentation portal whose own manual is only readable when the
portal is up has chosen the wrong failure mode.

```
mkdocs build -f mkdocs.yml
```

from the repository root produces the same three guides as one site.
