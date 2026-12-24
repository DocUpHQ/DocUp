# Notifications

DocUp tells people when something happens, such as a failed build or a domain
that stopped verifying. This page lists the events, who hears about each one by
default, how each person chooses what they are told, and how DocUp handles
digests, unsubscribes and bounced email.

## Events

Every notification is about one event from this list. The event names are a
public interface: they appear in webhook bodies and subscriptions, and in any
alert rules you build on them, so DocUp does not rename them lightly.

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
| `agents.client_requested` | A reader tried to connect an AI application that is waiting for approval | The organisation's owners |
| `webhook.endpoint_disabled` | A webhook endpoint was paused after its deliveries kept failing | The organisation's owners |
| `access.break_glass_opened` | Somebody opened a break-glass grant on a project | The installation's owners |
| `member.invited` | An invitation to the organisation was issued | The organisation's owners |
| `user.password_reset` | An account's password was reset | Only that person |
| `user.mfa_enrolled` | An account's two-step sign-in was turned on | Only that person |
| `audit.export_ready` | An audit export finished | Only the person who asked |
| `erasure.completed` | An account's personal data was erased | Only that person, at the address held before |

🛑 **The last four reach one person only**, and never their administrators.
They are facts about one person: telling an organisation's administrators that a
colleague turned on two-step sign-in would share a security event with people who
have no need to know. So nobody can subscribe to them, turn them off or send them
to a webhook. A person cannot turn their own off, because whoever had broken into
their account could then do the same.

`certificate.wildcard_expiring` belongs to the installation, not to an
organisation, so it cannot be subscribed to, turned off or sent to a webhook
either. [Domains and certificates](tls.md#when-the-wildcard-certificate-is-about-to-expire)
says when it is sent.

`member.invited` names the role offered. It does not carry the invitation's
code, or the address it was sent to.

If the mail server refuses one of the last four, the password is still reset and
the data is still erased. The application log records `notification.not_sent`
with the event's name, and not the address.

## How a notification arrives

| Channel | What it is |
|---|---|
| `mail` | Email. The default for every event. |
| `webhook` | A signed request to an endpoint you added, as [Webhooks](webhooks.md) describes. |
| `log` | A line in the application log, for an installation that cannot send email. |

Slack and Microsoft Teams are webhooks with a different format, not channels of
their own. Add the channel's incoming-webhook address on the **Webhooks** page,
and choose **Slack message** or **Microsoft Teams message** as its format.

## Choose what you are told

Each person chooses their own notifications through the API, with a token of
their own. A token only ever answers for the person who holds it. There is no
dashboard page for this yet.

To see what you are subscribed to, and what you could subscribe to:

```bash
curl https://docup.example.com/api/v3/notification-subscriptions -H "Authorization: Bearer $DOCUP_TOKEN"
```

To be told about failed builds in the organisation, once a week:

```bash
curl -X POST https://docup.example.com/api/v3/notification-subscriptions \
  -H "Authorization: Bearer $DOCUP_TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"event": "build.failed", "channel": "mail", "digest": "weekly"}'
```

- **`event`** is required. `null` means every event.
- **`project_id`** is optional. Leaving it out means every project in the
  organisation.
- **`digest`** is `immediate`, `daily` or `weekly`.

🛑 **Your own subscriptions replace the defaults; they do not add to them.** As
soon as you have any subscription in an organisation, you have told DocUp what
you want there, and the defaults in the events table stop applying to you.
Otherwise, "your settings apply, except where you did not mention something"
would look like a broken switch.

A subscription reaches you only while you can still see what it is about: the
project, for a project's event, and the organisation otherwise. Break-glass
openings and policy reachability changes also need the audit-reading
permission. If your roles are removed, your subscriptions fall silent; nobody
has to remember to delete them. A digest asks again when it sends what it held.

There is no subscription that turns an event off. A subscription asks to be
told, and having none means silence. A list of "off" entries could not say "only
this one" without listing every event that exists, so an event added in a later
release would start emailing people who had turned everything off.

When two of your subscriptions match one event, the more specific one decides,
once for each channel. One naming the event and a project beats one naming the
event, which beats one naming a project, which beats one for everything. So
"everything weekly, but this project's failed builds at once" sends the failure
at once and leaves it out of the weekly digest.

## Daily and weekly digests

`immediate` sends as the event happens. `daily` and `weekly` keep the events and
send one summary. An event is due when its interval has passed since it was
kept, not at a fixed hour, so the scheduler checks every hour what is owed. You
do not need to add anything to cron. Each line of a digest names what the
events were about, such as `3 × A build of a tracked version failed: docs v2,
handbook latest.`, up to five, then how many more.

To send the digests that are due yourself:

```bash
docker compose exec app php artisan docup:notifications:digest --cadence=daily
docker compose exec app php artisan docup:notifications:digest --cadence=weekly
```

If the worker was down overnight, the digest it owes goes out as soon as it is
back. A digest is written when it is sent, from the events' stored details, so a
change of wording reaches the summary of an event that already happened.

## Unsubscribe

Every notification email carries the `List-Unsubscribe` and
`List-Unsubscribe-Post` headers of RFC 8058, so a mail program's own
"unsubscribe" button works. The link is signed, needs no sign-in, and works
from any device: an unsubscribe that needs a sign-in becomes a spam report, and
spam reports cost your domain its deliverability for everyone.

DocUp records an unsubscribe against the **address**, not the account, because
the mailbox is what asked to be left alone, and two accounts can share one. It
applies to the whole installation, because someone who stops one organisation's
email has said something about their mailbox.

Opening the link only shows a page that names the notification, with an
**Unsubscribe** button. Pressing it, or the mail program's one-click button,
records the stop. Many mail gateways open every link in a message before
delivering it, and a link that acted on being opened would unsubscribe people
who never asked.

An unsubscribe does not stop a password reset or an invitation. Those are not
sent as notifications, so they do not carry the header.

### Withdraw an unsubscribe

A person withdraws an unsubscribe by subscribing again, for example through
`POST /api/v3/notification-subscriptions` with the `mail` channel. Subscribing
to one event withdraws the unsubscribe for that event. If the person had
unsubscribed from everything, the other events stay stopped. Subscribing to
every event withdraws every unsubscribe. A bounce or a spam complaint stays.

## Bounced email

When the mail server refuses a recipient, DocUp stops sending to that address,
rather than retrying for ever or failing the action that caused the email:

| The server says about the recipient | Recorded as | For how long |
|---|---|---|
| The address does not exist: `550`, `551` or `553`, or any `5.1.x` code | A hard bounce | Until you clear it |
| The mailbox cannot take it now: any `4xx`, or a `5.2.x` code such as "mailbox full" | A soft bounce | 48 hours |

Any other failure records nothing against anybody. A mail server that is down, a
wrong SMTP password, a refused sender and a blocklist are about your server, so
the next notification is sent as usual. The one that failed is not sent again.

DocUp writes every failure to the application log as an `error`, with the
recipient's identifier rather than their address, and the server's reply. The
message is `notification.bounced` for a refused recipient and
`notification.not_sent` for anything else.

### Send to an address again

To see which addresses are held back, and what the server said about each:

```bash
docker compose exec app php artisan docup:notifications:bounces
```

If an address works after all, clear it:

```bash
docker compose exec app php artisan docup:notifications:bounces --clear=sam@example.com
```

The command does not list or clear spam complaints and unsubscribes. A complaint
is the recipient's own statement, and a sender that ignores one damages its
domain's reputation. An unsubscribe is for the person to withdraw, by
subscribing again.

## If DocUp cannot send email

`docup:doctor` reports mail delivery on a line of its own:

- **With the shipped `log` mailer**, it **warns** that no email leaves the
  server.
- **With an SMTP server it cannot reach or sign in to**, it **fails**, because
  silently failing to send the notification that matters most is exactly what
  the check is for.

The check connects and signs in; it does not send a message. A relay that
refuses an unusual recipient cannot fail a working installation, and the
health page does not send mail each time it is opened. To prove a message
arrives, send yourself an invitation.

[Configuration reference](configuration.md#email) shows the mail settings.

## Next steps

- [Webhooks](webhooks.md): send events to your own systems, Slack or Teams.
- [Check your access rules](assurance.md#which-way-a-change-goes): the email
  sent when a rule change widens access.
- [Configuration reference](configuration.md#email): set up email.
