# Data protection, erasure and retention

This page is the answer to three questions an operator gets asked and has to
answer in writing: *what do you hold about me*, *what happens when I ask you to
delete it*, and *how long do you keep anything*.

DocUp answers all three from the same place — the data classification every
column carries — so the answers cannot drift apart from what the software
actually does.

!!! note "DocUp makes no claim of certification"

    Nothing on this page is a compliance certification, and DocUp does not
    claim one. These are descriptions of what the software does. Whether that
    is sufficient for your obligations is a question about your installation,
    your content and your jurisdiction, and it is yours to answer.

## What is held, per column

Every column in the schema carries a data classification, written by the
migration that created it. `docup:doctor` fails if one does not.

| Classification | Meaning |
|---|---|
| `personal` | Identifies a person: a name, an address, an IP, a label |
| `pseudonymous` | An opaque identifier — a key, a hash — that names a row rather than a person |
| `operational` | How the installation runs: states, counts, timestamps |
| `content` | Documentation you gave DocUp to publish |
| `secret` | Credentials, wrapped keys, token hashes |
| `derived` | Computed from another column |

Each also carries an **erasure class**: `platform` (DocUp erases it),
`content` (yours to change at the source), or `not_applicable` (there is no key
left to find it by — see [analytics](#analytics-cannot-be-erased-by-design)).

## Answering a subject-access request

```
docup:dsar:export <email-or-uuid>
docup:dsar:export <email-or-uuid> --output=subject.json
docup:dsar:export <reader-identity-uuid> --reader
```

The bare form prints a summary and the erasure boundary. `--output` writes the
rows themselves as JSON — one object per table, including the tables that hold
nothing, because "we hold nothing here" is part of the answer.

A **reader** is a different data subject from a dashboard account. Somebody who
read your documentation through your identity provider has no DocUp account:
`--reader` takes the reader identity's id, which the project's readers page
shows.

!!! tip "The export cannot silently be incomplete"

    The columns come from the classification register, not from a list inside
    the command. A column classified as personal data with no export entry
    fails CI. That is the point of doing it this way: an export that quietly
    omitted a column added last month would still run, still succeed, and
    nobody would ever find out.

## Erasing somebody

```
docup:erase <email-or-uuid>              # reports, erases nothing
docup:erase <email-or-uuid> --confirm    # erases
```

Without `--confirm` the command prints what erasure reaches and what it does
not, and stops. Read that output before you use `--confirm`: **there is no
recovery window and no undo.**

What happens:

- The account's **name, address and timezone are overwritten.** The `users` row
  itself survives, holding no name — see [why](#why-the-account-row-survives).
- Its **display label is tombstoned** in `actor_labels`.
- **Sessions, notification preferences, pending invitations and queued digest
  mail are deleted.** Erasure signs the person out everywhere, which is the
  correct side effect.
- **Security records survive with their reasons overwritten.** A break-glass
  grant stays, because an incident review eighteen months later needs to know
  somebody took emergency access.
- A **tombstone** is written to `erasure_requests`: when it happened, what it
  touched as counts, and what was left for you. It holds no name — a tombstone
  bearing a name would retain the very thing it records the removal of.

### Why the account row survives

Every audit event refers to its actor by key. The audit log is hash-chained and
cannot be rewritten — that is what it is for — so if erasure deleted the `users`
row, every reference to it would point at nothing and the log would stop being
evidence.

So the key stays and the name goes. The audit chain hashes **opaque identifiers
only**: an actor id, a subject reference, a reason code. Display labels live in
a separate mutable table that erasure overwrites. This is why "erasure removed
all personal data" and "the audit chain still verifies" are both true after
`docup:erase`, and it is why it was designed this way from the first migration
rather than retrofitted.

## What erasure does not reach

### Documentation content and git provenance

A name in a committed `CHANGELOG`, an email in a git author line, a face in a
screenshot: DocUp holds these as **content you gave it to publish**. It does
not edit documentation — nothing on the serving path rewrites a published byte,
by design — so removing them means changing the source and rebuilding.

That is your responsibility as controller, and the procedure is:

1. **Find it.** Search across the installation for occurrences in indexed text.
   A name in an image or a PDF will not be found that way and needs the source
   repository searched directly.
2. **Change the source.** Editing a published artifact would be undone by the
   next build.
3. **For git provenance** — an author name or address in commit metadata —
   rewriting history is the only removal, and it is a repository decision with
   consequences DocUp cannot see. If you do not rewrite history, record that
   the data remains.
4. **Rebuild** the affected versions, confirm the content is gone from the
   output, then purge retained build artifacts that still carry it. DocUp keeps
   3 artifact copies by default, so the previous build is still on disk until
   it rolls off.
5. **Record what you did** against the erasure's tombstone. An erasure whose
   content half was never completed should not read as complete.

### Analytics cannot be erased, by design

Page views, search queries and page feedback carry a **visitor hash** computed
with a salt that is destroyed every 24 hours. After that there is no key left
to find a person's rows by — not by you, not by anyone with the database.

This is the point of the design rather than a limitation of it. Analytics that
could be traced back to a person would be analytics that needed consent,
retention and erasure machinery of its own; analytics that cannot be is a
counter. It is also why the salt **must** be destroyed rather than kept "in
case we need to reverse it later" — the moment it is kept, every property above
stops being true.

### Backups

Backups are not rewritten. They are "beyond use" in the ICO's sense: not
searched, not selectively restored, and overwritten by rotation. **Your backup
rotation window is therefore the effective erasure latency** for data already
captured.

### Soft-deleted rows

Anything deleted through the dashboard sits in a 30-day recovery window, then
is **hard-purged by a scheduled job you cannot disable**. Thirty days is the
erasure latency floor for a dashboard delete, as against `docup:erase`, which
destroys now.

## Retention

One table. Every retention period in DocUp is in one configuration block,
applied by one reader, with a minimum and a maximum per class.

```
docup:retention:report
docup:retention:report --json
```

It prints, for all twenty classes: the period **in force**, the bounds, the
environment variable that governs it, and which job sweeps it. Three things are
worth knowing about the output:

- A period you set outside the bounds is **clamped and reported**, not silently
  honoured and not silently ignored. If you set the analytics retention to ten
  years you get 25 months and a `doctor` finding.
- A value that cannot be read as a number falls to the **documented default**,
  never to the minimum. `DOCUP_ANALYTICS_RETENTION_DAYS=ninety` gives you 90
  days and a finding — not one day.
- Two classes are listed as swept by **nothing**: quarantined objects and
  manifest revisions. That is stated rather than hidden, because a published
  retention period that no job enforces is exactly the kind of quietly-false
  claim one retention table exists to prevent.

The audit log is the one class the application cannot purge. Its database user
holds INSERT and SELECT on `audit_events` and nothing else, so retention there
runs as a separate maintenance principal whose credentials are not in the
application container. `docup:retention:report` names it as the owner so the
class does not read as unenforced.

### The mandatory one

`soft_deleted_rows` is the only class you cannot switch off. It is the erasure
latency floor: if the hard purge could be disabled, "deleted" would mean
"hidden", and the erasure promise above would not be a promise.
