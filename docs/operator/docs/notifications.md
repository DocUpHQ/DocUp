# Notifications

DocUp tells people when something happened. There is one list of the things it
can tell you about, one place that decides who hears each of them, and three
ways it can arrive.

## The event catalogue

Every notification names an event from one list. The identifiers are a public
contract: they appear in an outgoing webhook body, in an endpoint's
subscription list and in whatever alert rule you build on top, so they are
renamed the way a published API is renamed — which is to say, not casually.

| Event | What it means | Who hears it by default |
|---|---|---|
| `build.failed` | A build of a tracked version failed | The project's owners |
| `build.recovered` | A build succeeded after a failure | The project's owners |
| `build.first_success` | A version built successfully for the first time | The project's owners |
| `project.auto_disabled` | Webhook build triggering was disabled after repeated failures | The project's owners |
| `quota.exceeded` | A configured quota was exceeded | The project's owners |
| `policy.reachability_changed` | A reader policy changed what it admits | The project's owners |
| `domain.verification_failing` | A verified domain stopped verifying | The organisation's owners |
| `domain.verification_expiring` | A domain claim is approaching expiry | The organisation's owners |
| `certificate.issuance_failing` | Certificate issuance or renewal is failing | The organisation's owners |
| `certificate.wildcard_expiring` | The certificate for the installation's own addresses needs renewing | The installation's owners |
| `installation.idp_binding_created` | An identity-provider binding was created | The organisation's owners |
| `access.break_glass_opened` | Somebody opened a break-glass grant on a project | The installation's owners |
| `member.invited` | An invitation to the organisation was issued | The organisation's owners |
| `user.password_reset` | An account's password was reset | Only that person |
| `user.mfa_enrolled` | An account's two-step sign-in was turned on | Only that person |
| `audit.export_ready` | An audit export finished | Only the person who asked |
| `erasure.completed` | An account's personal data was erased | Only that person, at the address held before |

🛑 The last four reach **one mailbox** and never widen to administrators. They
are facts about one person, and mailing an organisation's administrators about
a colleague's second factor would disclose a security event to people with no
need for it. So they cannot be subscribed to, turned off or sent to a webhook.
A person cannot turn theirs off because whoever had broken into their account
could then do the same.

`certificate.wildcard_expiring` belongs to the installation and to no
organisation, so it cannot be subscribed to, turned off or sent to a webhook
either. [When it is sent](tls.md#when-it-is-about-to-expire).

`member.invited` names the role offered. It carries neither the invitation's
code nor the address it was for.

If the mail server refuses one of the last four, the password is still reset and the
data is still erased. The application log records `notification.not_sent` with
the event's name, and not the address.

## Channels

| Channel | What it is |
|---|---|
| `mail` | Email, which is the default for everything |
| `webhook` | A signed HTTP POST to a destination you registered — see [Webhooks](webhooks.md) |
| `log` | A line in the application log, for an installation with no SMTP |

Slack and Microsoft Teams are the **webhook** channel with a different body
shape, not channels of their own. Register the chat room's incoming-webhook URL
as a webhook endpoint and set its `shape`:

```bash
curl -X POST https://docs.example.com/api/v3/webhook-endpoints \
  -H "Authorization: Bearer $DOCUP_TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{
        "url": "https://hooks.slack.com/services/T000/B000/XXXX",
        "label": "Platform channel",
        "shape": "slack",
        "events": ["build.failed", "project.auto_disabled"]
      }'
```

`shape` is `docup` (the default signed envelope), `slack` or `teams`. Only the
bytes change: the delivery still goes through the hardened egress client, still
carries `X-DocUp-Signature`, still retries with backoff, still lands in the
dead-letter queue when it cannot be delivered, and is still replayable. A chat
host ignores the signature header, and that is fine — what matters is that
changing a shape cannot quietly turn signing off.

## The preference centre

A subscription is one answer to "send me X about Y over Z". It belongs to the
person who made it, and the API only ever answers for the holder of the token
presenting the request.

```bash
# What am I subscribed to, and what could I subscribe to?
curl https://docs.example.com/api/v3/notification-subscriptions \
  -H "Authorization: Bearer $DOCUP_TOKEN"

# Tell me about failed builds in this organisation, weekly
curl -X POST https://docs.example.com/api/v3/notification-subscriptions \
  -H "Authorization: Bearer $DOCUP_TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"event": "build.failed", "channel": "mail", "digest": "weekly"}'
```

`event` is required and may be `null`, which means *every* event. `project_id`
is optional and absent means *every project in the organisation*. Both are
wildcards rather than unknowns, so they are spelled rather than omitted.

🛑 **An explicit subscription replaces the default; it does not add to it.** The
moment you have any subscription in an organisation, you have told DocUp what
you want there, and the defaults in the table above stop applying to you. The
alternative — "your settings are respected except for the ones you did not
mention" — is indistinguishable from a broken toggle.

There is no "off" row. A subscription is a request to be told; the absence of
one is silence. A table of negative rows could not express "only this one"
without listing every event that exists today, so an event added in a later
release would start mailing people who had switched everything off.

## Digests

`immediate` sends as the event happens. `daily` and `weekly` hold the facts and
send one summary.

A held item becomes due when its interval has elapsed since it was queued —
not at a fixed hour — so the worker that sends digests runs hourly and asks
what is owed:

```
docup:notifications:digest --cadence=daily
docup:notifications:digest --cadence=weekly
```

Both are on the scheduler already; you do not need to add them. An installation
whose worker was down overnight owes the digest the moment it comes back.

The digest is rendered from the stored identifiers at send time, so a wording
change reaches the summary of an event that already happened.

## Unsubscribe

Every notification DocUp sends carries RFC 8058's `List-Unsubscribe` and
`List-Unsubscribe-Post` headers, so a mail client's own "unsubscribe" button
works. The link is signed, needs no session, and works from any device —
deliberately, because an unsubscribe behind a login is an unsubscribe that
becomes a spam report, and a spam report costs your domain its deliverability
for everybody.

An unsubscribe is recorded against the **address**, not the account: a mailbox
is the thing that asked to be left alone, and two accounts can share one. It is
installation-wide by default, because somebody who stops one tenant's mail has
said something about their mailbox rather than about that tenant.

Transactional mail — a password reset, an invitation — does not carry the
header and is not stopped by an unsubscribe. It is not sent through this
subsystem, so a header offering to stop it would be a header that lies.

## Bounces

When the SMTP server refuses a recipient, DocUp records it rather than
retrying for ever or failing the thing that triggered the notification.

| Reply | Recorded as | Lasts |
|---|---|---|
| `5xx` — "no such mailbox" | A hard bounce | Until somebody removes it |
| `4xx` — "mailbox full", "try later" | A soft bounce | 48 hours |
| Anything unreadable | A soft bounce | 48 hours |

The split is read from the server's own sentence, because that is the only
signal SMTP gives. An unreadable reply is treated as temporary on purpose:
forgetting a mailbox for two days is recoverable, abandoning a working address
for ever is not.

🛑 A hard bounce or a spam complaint cannot be withdrawn by asking DocUp to
resume. It is the receiving side's statement about the mailbox, and a sender
that cleared it on request is a sender that ruins its domain's reputation one
retry at a time. An *unsubscribe* can be withdrawn, because that one was the
person's own choice.

Every bounce is written to the application log at `error`, with the recipient
named by identifier rather than by address and the server's reply quoted. An
operator grepping for `notification.bounced` finds out why.

## No SMTP at all

```
docup:doctor --json
```

reports mail delivery as a row of its own. On an installation with the `log`
mailer it **warns** and says that no mail leaves. On an installation pointed at
an SMTP server it cannot reach, it **fails** — which is the point: silent
failure on exactly the notification that matters most is the thing this check
exists to prevent.
