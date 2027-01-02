# Webhooks

DocUp uses webhooks in two directions, and they have little in common but the
name:

| Direction | What it is | What the signature proves |
|---|---|---|
| **Incoming** | A git provider, such as GitHub, GitLab, Bitbucket, Gitea or Forgejo, telling DocUp that a repository changed. | That the provider sent it, so it may start a build. |
| **Outgoing** | DocUp telling **your** systems that something happened, such as a failed build. | That DocUp wrote the body, and nobody changed it. |

The two are kept apart, with separate secrets, because an incoming webhook can
start a build, and an outgoing one is only somewhere to send your events.
[Connect repositories](repositories.md) covers incoming webhooks. This page
covers outgoing ones, and ends with how DocUp protects incoming ones against
replay.

## Send events to your systems

You need the organisation's webhook permission,
`organisation.webhook.manage`.

1. In the dashboard's sidebar, select **Webhooks**.
2. Under **Add an endpoint**, enter the **Address** that receives the events.
   It must start with `https`.
3. Enter a **Name** that you will recognise.
4. Choose the **Format**: **DocUp JSON, signed**, **Slack message** or
   **Microsoft Teams message**.
5. To send events about one project only, choose the **Project**. Leave it
   empty for every project.
6. Under **Send when**, choose the events to send.
7. Select **Add endpoint**, then copy the signing secret. DocUp shows it once.

The endpoint appears in the list as **Sending**.

To do the same through the API:

```bash
curl -X POST https://docup.example.com/api/v3/webhook-endpoints \
  -H "Authorization: Bearer $DOCUP_TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"url": "https://hooks.example.com/docup", "label": "Platform alerts", "events": ["build.failed", "project.auto_disabled"]}'
```

The response carries the signing secret, once. `GET /api/v3/webhook-endpoints`
lists your endpoints, and every event you can subscribe to, with a line about
each. To change an endpoint, send `PATCH /api/v3/webhook-endpoints/$ENDPOINT`
with the fields to change. A field you leave out keeps its value, and
`"label": null` removes the label.

Four rules apply to every endpoint:

- **You list the events.** There is no "everything". An endpoint that received
  every event would start receiving events added in later releases without
  anyone deciding it should, which matters when it forwards to a chat channel.
- **The address must be `https`.** A signature is not encryption: over `http`,
  anyone watching reads the body, and a valid signature for it. DocUp refuses an
  `http` address when you save it.
- **Some events are never sent to a webhook.** An invitation and a password
  reset each carry a credential, and a webhook is an address someone typed, not
  a mailbox its owner controls. Choosing either is refused with
  `webhook.endpoint_event_not_deliverable`.
- **An endpoint for one project gets that project's events only**, and never an
  event that is not about a project, such as a certificate failure.

### Slack and Microsoft Teams

**Slack message** sends Slack's `{"text": "..."}` format, and **Microsoft Teams
message** sends a Teams message card. Use the incoming-webhook address that
Slack or Teams gives you as the endpoint's address. These deliveries are signed
too, and Slack and Teams ignore the signature.

🛑 A Slack or Teams incoming-webhook address **is** the password for its
channel: anyone who has it can post there. So DocUp shows the full address only
to people with the webhook permission, as [Who sees an endpoint's
address](#who-sees-an-endpoints-address) describes. The audit log records only
the host and a fingerprint of the address. If you added the endpoint before
upgrading from 0.0.1, [replace its address](upgrading.md#replace-slack-and-teams-addresses-added-before-this-upgrade).

## Verify a delivery

Every delivery in DocUp's own format carries three headers:

| Header | What it holds |
|---|---|
| `X-DocUp-Signature` | One or more `v1=<hex>` values, separated by commas. |
| `X-DocUp-Event` | The event's name, for routing before you parse the body. |
| `X-DocUp-Delivery` | The delivery's identifier. |

The signature is an **HMAC-SHA256 of the raw request body** and nothing else:
no timestamp, no reformatting, nothing to assemble. Check it against the raw
bytes you received. If your framework parses the body first, get the raw bytes
instead, because a body serialised again is a different body.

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

🛑 **Accept any value the header lists, not only the first.** While you replace
the secret, the header carries two values, so that a receiver you have not
updated yet still verifies. A receiver that checks only the first works by luck,
and breaks at the next replacement.

🛑 **Ignore repeats by `id`, and do not reject a delivery for its age.** The body
carries `id` and `occurred_at`, inside the signed bytes, and `id` is the same for
every attempt at one delivery, so use it to ignore a repeat. DocUp retries for
about eight hours, so a genuine attempt can arrive long after the event, and a
five-minute freshness check would reject exactly those retries.

The `X-DocUp-Delivery` and `X-DocUp-Event` headers are **outside** the
signature, so never base a decision about trust on them.

The body looks like this:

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

It holds identifiers, short names and failure codes, never a credential and
never part of a log, because it leaves your installation for an address someone
typed, and might be kept at the other end for ever.

## Replace the signing secret

On the endpoint's page in the dashboard, select **Make a new secret**, and copy
the new secret. Through the API:

```bash
curl -X POST https://docup.example.com/api/v3/webhook-endpoints/$ENDPOINT/rotate -H "Authorization: Bearer $DOCUP_TOKEN"
```

For **24 hours** afterwards, DocUp signs with both secrets, and your receiver can
verify with either, so you can replace the secret now and update the receiver
during your working day. The endpoint's `secret_overlap_until` gives the
deadline. After it, the old secret stops verifying.

## Retries, failed deliveries and replay

DocUp retries a failed delivery five times, after **30 seconds, 2 minutes,
10 minutes, 1 hour and 6 hours**. A delivery that fails every attempt **gives
up**, and stays in the delivery log with its attempts, the last response and why
it failed.

To send a delivery again once the receiver is fixed, open the endpoint in the
dashboard, find it under **Recent deliveries**, and select **Send again**.
Through the API, list the endpoint's failed deliveries, then send one again:

```bash
curl https://docup.example.com/api/v3/webhook-endpoints/$ENDPOINT/deliveries?state=dead -H "Authorization: Bearer $DOCUP_TOKEN"
```

```bash
curl -X POST https://docup.example.com/api/v3/webhook-endpoints/$ENDPOINT/deliveries/$DELIVERY/replay -H "Authorization: Bearer $DOCUP_TOKEN"
```

A replay is a **new** delivery that points at the one it repeats, with the same
body and a new signature. The original keeps its history.

Two behaviours to expect:

- **A receiver that answers `410 Gone` is believed.** The delivery gives up at
  once, rather than trying the rest of its six attempts. You can still send it again.
- **After five failed deliveries in a row, DocUp pauses the endpoint**, which
  shows as **Paused after failures**, so you can tell it from one you paused
  yourself. Select **Send again** on the endpoint to resume it, or send
  `PATCH /api/v3/webhook-endpoints/$ENDPOINT` with `{"state": "active"}`.
  The pause is in the audit log as `webhook.endpoint.auto_disabled`, and the
  organisation's owners are told by `webhook.endpoint_disabled`. While it is
  paused, events are not kept for it, so nothing can be sent again later.

DocUp keeps the delivery log, including what each delivery sent, for **30 days**
by default, and from 7 to 90 days if you change it.
`docup:webhooks:prune` removes older entries.

### Who sees an endpoint's address

Anyone in the organisation can list the endpoints and read the delivery log, to
see whether events are getting through. Only someone with the webhook
permission, `organisation.webhook.manage`, sees each endpoint's full address,
and what each delivery sent. Everyone else, in the dashboard and the API, sees
only the address's host, such as `hooks.slack.com`, and `"body": null`.

A token is judged by what its creator may do today, so a token made by someone
who has since lost the permission also sees only the host.

## Incoming webhooks and replay

DocUp checks each incoming webhook against the provider's own signature, over
the raw body, and checks its timestamp is within five minutes, where the
provider sends one. DocUp also records each delivery's identifier, and refuses
the same delivery a second time, even within the five minutes. Where the
provider signs the identifier, as GitLab's signing token does with
`webhook-id`, DocUp records the signed one, so changing an unsigned header
cannot make an old delivery look new.

### GitLab: use the signing token

GitLab can send a webhook two ways. With a **secret token**, the token itself
travels in a header and signs nothing, so anyone who captures one delivery can
send DocUp any push. With a **signing token** (GitLab 19.1 and later), each
delivery and its identifier are signed. Use the signing token:

1. In the webhook's settings at GitLab, choose a signing token and copy it. It
    starts with `whsec_`.
2. In DocUp's dashboard, open **Repositories** and, in the repository's row,
    select **Set up the webhook**.
3. Under **GitLab signing token**, paste it, then select **Use the signing
    token**. The page says **DocUp now checks this repository's deliveries
    against the signing token.**

Or give it to DocUp through the API, with a token that may manage
repositories:

    ```bash
    curl -s -X POST https://docs-admin.example.com/api/v3/repositories/$REPOSITORY/webhook \
      -H "Authorization: Bearer $DOCUP_TOKEN" -H "Content-Type: application/json" \
      -d '{"signing_token": "whsec_..."}'
    ```

Replace `docs-admin.example.com` with your dashboard's hostname. DocUp answers
`422` if the token is not a signing token or the repository is not on GitLab;
the dashboard says the same beside the field. Making a new secret later keeps
signed deliveries on.

🛑 **Bitbucket sends no timestamp.** For Bitbucket, and any provider that sends
none, replay protection rests on the delivery's identifier alone, which lasts
only as long as DocUp keeps the record: 30 days by default, and at least 7. A
delivery captured today and sent again after that verifies again. For a push,
that means rebuilding a commit that is probably no longer the latest, which
DocUp usually notices and skips, but the guarantee is weaker, and you should
know in which way.

There is deliberately **no unsigned webhook endpoint**. Read the Docs offers
one, and it lets anyone start builds. A test fails DocUp's own build if a second
way in for webhooks ever appears.

## Next steps

- [Notifications](notifications.md): send events by email, and choose who gets
  them.
- [Connect repositories](repositories.md): set up the incoming webhook that
  starts builds.
- [Monitoring](monitoring.md): watch for failures across the installation.
