# Sessions

How long people stay signed in, when DocUp asks for a password again, and how
a session ends. DocUp keeps two kinds of session completely apart: one for the
people who use the dashboard, and one for the readers of private
documentation. They share no table, no cookie and no lifetime.

Every figure on this page is checked by a test against the code that enforces
it.

## Dashboard sessions

| Setting | Value |
|---|---|
| Idle timeout | **15 minutes** |
| Absolute lifetime | **12 hours** |
| Password again, for a sensitive change | Within **5 minutes** |
| Password again, otherwise | Within **15 minutes** |
| Cookie | `__Host-` prefixed, `Secure`, `HttpOnly` and `SameSite=Lax` |
| Session identifier | Replaced at sign-in, and whenever a person's permissions change |
| Permission check | On **every** request |

The two limits are separate, and DocUp enforces both. Working renews the idle
timeout. Nothing renews the absolute lifetime, so a session that nobody signs out
of still ends after twelve hours. A stolen session cookie therefore stops
working within twelve hours, even if the thief keeps using it.

Two minutes before the idle timeout, the dashboard asks whether you are still
there. One key press or click keeps you signed in, and whatever you had typed
stays on the page either way. Working in one tab counts for every tab of the
dashboard in that browser, so a tab you left open does not warn you while you
work in another.

When the timeout passes, the page asks DocUp whether the session has ended. If
it has, the sign-in page opens and says why. If another tab kept it alive, the
page stays as it was. If DocUp cannot be reached, the page says so, keeps what
you typed, and tries again every few seconds.

The browser keeps no copy of a signed-in dashboard page. A secret the
dashboard shows once, such as a new API token, an invitation link or a webhook
secret, is not shown again when you press Back. After you sign out, Back
shows the sign-in page, not the pages you were on.

Ten minutes before the twelve hours are up, the dashboard says so once, so that
you can save your work. Nothing extends that limit: signing out and in again
starts a new session.

### Change the idle timeout

Laravel's `session.lifetime` setting renews with every request. So DocUp
enforces both limits itself, and keeps the store's own lifetime longer.
`SESSION_LIFETIME` is how long the store keeps a session, not the idle timeout,
so changing it does not change when people are signed out.

### When DocUp asks for the password again

DocUp asks for your password again, if you have not entered it in the last five
minutes, before you change any of these six things:

- identity providers;
- custom domains;
- the visibility of a project or a version;
- share links and other access grants;
- API tokens, when you create one;
- audit exports.

Every other change made in the dashboard asks again after fifteen minutes.
That includes project settings such as analytics, the theme and the reader
chrome. Taking access away never asks: revoking a token, an agent connection
or a share link, and closing a break-glass window early, work at once, so that
you can contain an incident without a password prompt in the way.

Tests check the list of six against the requirement, and walk every dashboard
route that changes something, so that a new one without the check fails.

The API never asks for a password again: every `/api/v3` request carries a
token, and a token has no session. The API's equivalent safeguard is that no
token can hold a capability that administers the whole installation.

## Reader sessions

| Setting | Value |
|---|---|
| Idle timeout | **8 hours** |
| Absolute lifetime | **24 hours** |
| Sign-in code | **30 seconds**, used once |
| Grant | At most 10 minutes, used once, for one domain |
| Cookie that links a domain to the dashboard | **5 minutes** |

A reader signs in once, then reads every project they are allowed to, on every
custom domain, without signing in again. The grant that carries their session
from the dashboard to a custom domain is made for one domain, lasts at most ten
minutes, is refused on any other domain, and cannot be used twice. [Who can read
your documentation](access.md#how-readers-sign-in) describes the steps.

DocUp does not send a reader back to their identity provider on a fixed
schedule. The reader session's own limits apply, so a reader signs in through
the provider at least once a day. If your provider requires people to sign in
more often than that, enforce it at the provider: DocUp does not shorten its
own sessions to match.

## How many sessions at once

**Unlimited, deliberately.** DocUp does not limit how many sessions one account
can have, and does not sign one device out when another signs in.

A limit on sessions guards against sharing a password. The real risks for a
documentation portal are a stolen cookie and a person who has left, and a
session count prevents neither. What a limit would cause is an operator
locked out of their own installation during an incident, because a forgotten
tab holds the last place.

## How a session ends

Any session can be ended. These are the ways DocUp 1.0 offers:

| To end | What to do |
|---|---|
| A reader's own session | The reader signs out, with `POST /_/auth/logout`. |
| Every session that a shared password opened | Change the password. |
| A reader's sessions, when they leave | Run `docup:readers:revoke` (below). Removing them at an OpenID Connect or SAML provider alone ends nothing until their session does, up to 24 hours. An LDAP directory is read again every ten minutes while they read. |
| One reader's sessions, now | Run `docup:readers:revoke`, naming the reader (below), or send `POST /api/v3/reader-identities/{identity}/sessions/revoke`. |
| Every reader's session on a project, now | On the project's **Access** page, select **Sign every reader out**. Or run `docup:readers:revoke --project=<organisation>/<project>`, or send `POST /api/v3/projects/{project}/reader-sessions/revoke`. |
| Every reader's access to a project, at once | Change a policy rule or the project's visibility, to bump the authorisation epoch. |
| Your own other dashboard sessions, and your documentation sessions on every project | Change your password. A password reset ends them too. |
| One dashboard user's documentation sessions, on every project | Run `docup:readers:revoke --user=<their email address>`. |

Bumping the authorisation epoch is the fast way: DocUp checks it on every
request, so it takes effect on the **next** request for everyone it applies to.
Changing a policy or a visibility bumps it by itself. The readers it affects
are not signed out: DocUp decides their access again on their next request.

### End a reader's sessions now

You can revoke the reader identity, or revoke by project, on its own, as the
table shows. If a reader's account is compromised, end their sessions at once. You need
either the reader identity's id, or the binding they sign in through and the
subject it knows them by, such as their email address or username. DocUp keeps
only a keyed digest of the subject, and works it out again from what you type:

```bash
docker compose exec app php artisan docup:readers:revoke --binding=<binding-id> --subject=reader@example.com
docker compose exec app php artisan docup:readers:revoke --identity=<identity-id>
```

Both print `sessions_revoked=` and the number ended, and both are recorded in
the audit log. Each ended session is refused on the reader's next request.

Ending a session does not stop the reader signing in again. Also remove them at
the identity provider, or change the binding's password if they knew it. Through
the API, revoking a reader needs `organisation.update`; signing every reader of
a project out needs `project.visibility.update`.

## How fast removing a reader takes effect

When a reader signs in through an identity provider, DocUp holds a session of its
own afterwards. That session does not end the moment you disable the account at
the provider, and no product that keeps a session can honestly say otherwise.

The delay is the sum of three things:

1. **The epoch bump.** Revoking a reader bumps the epoch, which takes effect on
   their next request.
2. **The grant TTL.** A grant already made stays valid for up to ten minutes.
3. **The refresh-session ceiling.** 🛑 DocUp never asks an OpenID Connect or
   SAML provider about a session after sign-in. Disabling an account there
   stops the next sign-in, not the session already open: unless something
   revokes it, that reader keeps reading until it ends, after 8 hours idle or
   24 hours at most. Revoking the reader takes this term away.

So the worst case is not zero. It is ten minutes after you revoke a reader with
`docup:readers:revoke` or the API (see [How a session ends](#how-a-session-ends)),
and up to 24 hours if they are only removed at an OpenID Connect or SAML
provider.

An LDAP directory is different. While a reader is reading, DocUp reads their
entry again once it is ten minutes old, and ends their sessions if the entry is
gone. Removing them from the directory ends their access within about twenty
minutes.

## What DocUp does not offer

- **No "sign out everywhere" button for dashboard users.** Changing your
  password ends your other sessions, each on its next request, without asking
  first. An operator can end every session one person holds, on the dashboard
  and on documentation, with `docup:users:sign-out <email> --confirm`.
  Otherwise they end at the idle timeout or the absolute lifetime.
- **No session list in the dashboard.** A person cannot see their own sessions
  and end one of them. ASVS V7.5.2 asks for this, and DocUp does not have it. The
  short absolute lifetime and the epoch bump stand in for it, and the [ASVS
  self-assessment](asvs.md) records it as a gap rather than arguing it away.

## Next steps

- [Dashboard sign-in](authentication.md): passwords, two-step sign-in and the
  limits on guessing.
- [Connect an OpenID Connect provider](oidc.md): how readers sign in through
  your identity provider.
- [Who can read your documentation](access.md): what a reader can read once
  signed in.
