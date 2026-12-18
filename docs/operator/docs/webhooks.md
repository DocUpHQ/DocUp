# Webhooks

DocUp speaks webhooks in both directions, and the two have almost nothing in
common beyond the word.

| Direction | What it is | What the signature proves |
|---|---|---|
| **Incoming** | A provider — GitHub, GitLab, Bitbucket, Gitea, Forgejo — telling DocUp that a repository changed | That the delivery came from the provider, so it may trigger a build |
| **Outgoing** | DocUp telling *your* systems that something happened | That the body was written by DocUp and has not been altered |

They are separate tables with separate secrets, because a row in one is the
authority to start a build and a row in the other is a destination for your
events. Incoming webhooks are set up on the **Repositories** page
([Connecting repositories](repositories.md)); outgoing ones have no page, and
are managed through the API as described here. Nothing lets one become the other.

## Outgoing: registering a destination

```bash
curl -X POST https://docs.example.com/api/v3/webhook-endpoints \
  -H "Authorization: Bearer $DOCUP_TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{
        "url": "https://hooks.example.com/docup",
        "label": "Platform alerts",
        "events": ["build.failed", "project.auto_disabled"]
      }'
```

The response carries the signing secret **once**. There is no second way to
obtain it: a lost secret is rotated, not recovered, and no read endpoint in
the API will ever return it.

`GET /api/v3/webhook-endpoints` lists your destinations and, beside them, the
events you may subscribe to with a line of description for each — so a script
does not need this page to discover them.

Three things are worth knowing before you choose the event list.

**The list is explicit and an empty list is not a wildcard.** A destination
that received "everything" would start receiving events added in a later
release without anybody deciding it should, which for a sink that forwards
into a chat channel is a disclosure decision made by a release note.

**`https` only.** Signing is not encryption: over `http` an observer reads the
payload *and* gets a valid signature for it. The refusal is at the write, so
you find out while you are looking at the terminal rather than when the event
that mattered did not arrive.

**Some events never leave over a webhook.** An invitation carries a join token
and a password reset carries a reset token; both are bearer credentials, and a
webhook destination is a URL somebody typed rather than a mailbox its subject
owns. Subscribing to either is refused with
`webhook.endpoint_event_not_deliverable`.

**Scope it to a project if you want to.** An endpoint with no project receives
every event the organisation emits; one naming a project receives only that
project's — and never an event that is not about a project at all, because
there is no project to attribute a certificate failure or an erasure to.

## Outgoing: verifying a delivery

Every delivery carries three headers:

| Header | What it is |
|---|---|
| `X-DocUp-Signature` | One or more `v1=<hex>` values, comma-separated |
| `X-DocUp-Event` | The event name, for routing before you parse |
| `X-DocUp-Delivery` | The delivery identifier |

The signature is **HMAC-SHA256 over the raw request body** and nothing else —
no timestamp prefix, no canonicalisation, no signing string to assemble. If
your framework gives you the parsed body, get the raw bytes instead: a
re-serialised body is a different body.

```python
import hmac, hashlib

def verify(raw_body: bytes, header: str, secret: str) -> bool:
    expected = hmac.new(secret.encode(), raw_body, hashlib.sha256).hexdigest()
    for candidate in header.split(","):
        version, _, value = candidate.strip().partition("=")
        if version == "v1" and hmac.compare_digest(expected, value):
            return True
    return False
```

🛑 **Accept any value the header lists, not the first one.** During a secret
rotation the header carries two, so that a receiver which has not been updated
yet still verifies. A receiver that pins to the first works by accident and
breaks on the next rotation.

🛑 **Deduplicate on `id`; do not reject on age.** The body carries `id` and
`occurred_at`, both inside the signed bytes, and the delivery identifier is
stable across every attempt of one delivery — that is what makes it an
idempotency key. DocUp retries on exponential backoff over about eight hours,
so a perfectly legitimate attempt can arrive long after the event. A
five-minute freshness window would reject exactly those retries. The
`X-DocUp-Delivery` and `X-DocUp-Event` headers are a convenience for routing
before you parse; they are **outside** the signature, so do not make a trust
decision on them.

The body:

```json
{
  "id": "0193f0a4-...",
  "event": "build.failed",
  "occurred_at": "2026-12-07T09:14:02.000000Z",
  "organisation": "0193e8...",
  "project": "0193e9...",
  "data": {
    "project": "handbook",
    "version": "latest",
    "build": "...",
    "failure_identifier": "user.build_command_failed",
    "failure_class": "user"
  }
}
```

It carries identifiers, slugs and stable failure identifiers, never a
credential and never a log excerpt — because it leaves your installation for a
URL you typed and may be archived at the far end for ever.

## Outgoing: rotating the secret

```bash
curl -X POST .../api/v3/webhook-endpoints/<id>/rotate \
  -H "Authorization: Bearer $DOCUP_TOKEN"
```

For **24 hours** afterwards DocUp signs with both secrets and your receiver
verifies with either, so you can rotate now and update the far end during your
working day. The endpoint's `secret_overlap_until` is the deadline. After it
the old secret stops verifying — the window closes by the clock, not by a
cleanup job having run, so a rotation cannot be left half-finished.

## Outgoing: retries, the dead-letter queue and replay

A delivery that fails is retried five times, at **30 seconds, 2 minutes, 10
minutes, 1 hour and 6 hours**. A delivery that exhausts them is
**dead-lettered**: a terminal state in the same delivery log, keeping its
attempt count, its last response status and its failure identifier.

```bash
# the dead-letter queue for one destination
curl .../api/v3/webhook-endpoints/<id>/deliveries?state=dead \
  -H "Authorization: Bearer $DOCUP_TOKEN"

# send it again, once the receiver is fixed
curl -X POST .../api/v3/webhook-endpoints/<id>/deliveries/<delivery>/replay \
  -H "Authorization: Bearer $DOCUP_TOKEN"
```

A replay is a **new** delivery pointing at the one it repeats, sending the
identical bytes with a freshly computed signature. The original keeps its
history, because "did this ever get through, and what did it take" is the
question you came to the log with.

Two behaviours worth anticipating:

- A receiver answering **410 Gone** is taken at its word: the delivery
  dead-letters at once rather than spending six more requests arguing with the
  answer. It is still replayable.
- After **five consecutive dead-lettered deliveries** the destination is
  `auto_disabled` — distinct from a `disabled` you chose, so you can tell
  which happened. Re-enabling it with `PATCH .../webhook-endpoints/<id>`
  (`{"state": "active"}`) clears the counter.

The delivery log is kept for **30 days** by default (minimum 7, maximum 90),
swept by `docup:webhooks:prune`, and the window covers replay payloads too.

### Who sees the address and the body

Anybody in the organisation can list the destinations and read the delivery
log, so they can see whether notifications are getting through. Only somebody
who may manage webhooks (`organisation.webhook.manage`) sees each
destination's whole address and what each delivery sent. Everybody else, in
the API and the dashboard, is given the address's host — `hooks.slack.com`,
not the rest — and `"body": null`.

The reason is that a Slack or Microsoft Teams incoming-webhook address *is*
the password for that channel: whoever has it can post there. A token is
judged by what its holder may do today, so a token made by somebody who has
since lost the permission is given the host too.

## Incoming: the one thing to know about replay protection

Incoming deliveries are verified against the provider's own signature scheme
over the raw body, with a five-minute timestamp window where the provider
supplies one. Every verified delivery is also recorded by its identifier, so
the same delivery sent twice is refused the second time, even inside the
window. Where the scheme signs the identifier (Standard Webhooks'
`webhook-id`, which GitLab's signing token uses), that signed identifier is
the one recorded: changing an unsigned header does not make an old delivery
new.

🛑 **Bitbucket supplies no timestamp**, so for Bitbucket — and for any
provider that omits one — replay protection falls back to **delivery-id
uniqueness**, which is a weaker guarantee and bounded by this installation's
retention rather than by a clock. A delivery captured today and replayed after
the row is purged (30 days by default, minimum 7) verifies again. For a push
event that means a rebuild of a commit which is probably no longer the ref's
head, so the content-digest short-circuit usually absorbs it — but it is
weaker, and you should know in which direction.

There is deliberately **no unsigned generic webhook endpoint**. Read the Docs
ships one; it is a build-trigger oracle, and an architecture test fails the
build if a second delivery route ever appears.
