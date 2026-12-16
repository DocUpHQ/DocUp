# Sessions

Two populations, two session systems, and they never mix. §8.12.1 keeps
`users` and `reader_identities` physically disjoint, so a dashboard session and
a documentation-reader session share no table, no cookie and no lifetime.

This page states the figures, because an auditor asking "what is your session
lifetime?" should be able to read the answer rather than infer it from
behaviour — and because a figure written down is a figure a test can check
against the code. Every number here is asserted against the constant that
enforces it.

## Dashboard sessions

The people who log in to build and configure things.

| | |
|---|---|
| Idle timeout | **15 minutes** |
| Absolute lifetime | **12 hours** |
| Cookie | `__Host-` prefixed, `Secure`, `HttpOnly`, `SameSite=Lax` |
| Identifier | regenerated on authentication and on any privilege change |
| Permission epoch | compared on **every** request |
| Re-authentication for sensitive changes | **5 minutes** |
| Re-authentication otherwise | **15 minutes** |

The two limits are separate controls and both are enforced. The idle timeout is
what an active user renews by working; the absolute lifetime is not renewable,
so a session a user never signs out of still ends after twelve hours. A stolen
session cookie therefore has a bounded life even if the thief keeps it warm,
which is the reason the absolute ceiling exists at all.

Two minutes before the idle limit the dashboard asks whether you are still
there, and one key press or click keeps you signed in. What you had typed stays
on the page either way.

Ten minutes before the twelve-hour limit the dashboard says so once, with the
time left, so that work can be saved. Nothing on the page extends that limit;
signing out and in again starts a new session.

### Why the idle limit is not the cookie's lifetime

Laravel's `session.lifetime` is an idle timeout and every request renews it.
Setting it to 15 minutes would discard the `authenticated_at` stamp the
absolute limit is measured from, so DocUp keeps the store's lifetime longer and
enforces both limits itself. `SESSION_LIFETIME` is therefore not the number to
change if you want a different idle timeout — it is the store's retention.

### Step-up re-authentication

§8.13.5 requires a password confirmation within five minutes before changing
any of six things:

- authentication providers
- custom domains
- project or version visibility
- share grants
- API token minting
- audit export

Anything else takes the ordinary fifteen minutes. The list is in the code as
six entries, one per area, and a test enumerates the requirement's six areas
rather than the code's list — so an area added to the requirement fails a test
instead of being noticed later.

The API has no step-up and that is deliberate, not an omission: every `/api/v3`
route is authenticated by a bearer token, and a token has no session to
re-authenticate. The API's equivalent control is the mint-time capability
clamp — no token may hold installation-scope administrative capability, checked
when the token is created.

## Reader sessions

The people who read private documentation. A different system, with figures of
its own.

| | |
|---|---|
| Idle timeout | **8 hours** |
| Absolute lifetime | **24 hours** |
| Handoff code | **30 seconds**, single use |
| Handoff grant | **10 minutes** maximum, single use, single domain |
| Cross-domain state cookie | **5 minutes** |

A reader signs in once and reads every project they are entitled to, across
every custom domain, without signing in again — which is why the handoff
exists. The grant that carries a session from the dashboard origin to a custom
domain is minted for one domain, expires inside ten minutes, is refused on any
other domain, and cannot be redeemed twice.

## How many sessions at once

**Unlimited, deliberately.** DocUp does not cap concurrent sessions for an
account, and does not sign one device out when another signs in.

The reason is that the cap would not buy what it appears to buy. A limit on
parallel sessions is a control against credential sharing, and a documentation
portal's realistic failure modes are a stolen cookie and a departed employee —
neither of which a session count prevents, and both of which the controls below
do address. What a cap would reliably produce is an operator locked out of
their own installation mid-incident because a forgotten tab holds the last
slot.

What matters is that any session can be **ended**, immediately:

| To end | Use |
|---|---|
| One reader's sessions everywhere | revoke the reader identity |
| Every reader session on a project | revoke by project |
| One reader session | sign out, or revoke it |
| Every session's authorisation | bump the authorisation epoch |

An epoch bump is the blunt instrument and the fast one: the epoch is compared
on every request, so raising it stops service on the **next** request for
everyone it applies to, with no sweep to wait for and no cache to expire. A
policy write and a visibility change both bump it automatically.

## Federated sign-in, and what deprovisioning really costs

When a reader signs in through your identity provider — OIDC, SAML or a
directory — DocUp holds a session of its own afterwards. That session does not
disappear the moment you disable the account at the provider, and no product
that keeps a session can honestly claim otherwise.

The latency is the sum of three things, and it is stated here rather than
rounded down to "immediately":

1. **The epoch bump.** Deprovisioning bumps the authorisation epoch, which
   takes effect on the next request.
2. **The grant TTL.** A handoff grant already minted stays valid for up to ten
   minutes.
3. **The refresh-session ceiling.** A session is re-checked against the
   provider on its own schedule rather than on every request.

So the honest worst case is the grant TTL plus the re-check interval, not zero.
If you need a hard zero, revoke the reader identity in DocUp as part of your
offboarding, which ends every session it holds at once rather than waiting for
the provider to be consulted.

### Re-authentication against the provider

DocUp does not force a reader back to the identity provider on a fixed
interval. The session's own 8-hour idle and 24-hour absolute limits apply, so a
reader returns to the provider at least once a day. Where your provider
enforces a shorter maximum authentication age, set the reader session limits
below it rather than relying on the provider to intervene — DocUp will not
shorten its own session because a provider would have.

## What we have not built

- **No "sign out everywhere" button for dashboard users.** The revocation paths
  above cover reader identities; a dashboard user's other sessions end at the
  idle or absolute limit, or when their role changes. If you need one sooner,
  changing the user's password rotates their session identifier.
- **No session list in the dashboard.** A user cannot see their own active
  sessions and terminate a chosen one. ASVS V7.5.2 asks for this and DocUp does
  not have it; the compensating position is the short absolute lifetime and the
  epoch bump, and it is recorded as a gap rather than argued away in
  [the assurance matrix](assurance.md).
