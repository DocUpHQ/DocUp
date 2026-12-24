# Dashboard sign-in

How people prove who they are to DocUp's dashboard, and what stops somebody
else doing it for them. This page covers the password rules, two-step sign-in,
the limits on guessing, API tokens, and every way DocUp can establish an
identity.

Readers of documentation sign in differently: see [Who can read your
documentation](access.md).

## Password rules

| Rule | Value | Why |
|---|---|---|
| Minimum length | **10 characters** | The standard's minimum is 8, and its recommendation 15. DocUp asked for 15 until 18 December 2026, then lowered it to 10, because 15 was too long for a password people type every day. |
| Maximum length | 256 characters | Argon2id is deliberately slow, so an unbounded password would be a cheap way to keep a worker busy. |
| Character types | **All four** | At least one upper-case letter, one lower-case letter, one number and one symbol. A space counts as a symbol. |
| Changing it on a schedule | **Never required** | A password works until you change it. Forced rotation every 90 days produces `Summer2026!`, then `Autumn2026!`, and the standard now forbids requiring it. |
| Hashing | Argon2id, 19456 KiB, t=2, p=1 | OWASP's recommended settings. DocUp hashes the password exactly as you typed it: no trimming, no change of case and no truncation. |

Every form that sets a password shows these rules under the field, before you
type. Pasting works, and so do password managers.

### Nothing else is checked

Those five rules are the whole policy, by the maintainer's decision of
18 December 2026. DocUp does **not** check a password against a list of common
passwords or a breach database, refuse one that contains a product, installation,
organisation or personal name, or refuse repeated characters or keyboard
patterns. Earlier versions did, and the checks were removed because they
refused ordinary passwords that people had chosen.

The ASVS standard asks for some of those checks, and DocUp says so rather than
claiming them: the [ASVS self-assessment](asvs.md) records V6.2.4, V6.2.5,
V6.2.11 and V6.2.12 as accepted gaps. The limits on guessing, and two-step
sign-in, which an organisation can require of every member, reduce the risk
instead.

## Change your password

1. In the dashboard, open the account menu and select **Your account**.
2. Under **Password**, enter your **Current password**, then the
   **New password** twice.
3. Select **Change password**.

Changing your password signs you out everywhere else, and the dashboard shows
**Your password has been changed. Your other sessions have been signed out.**

## Turn on two-step sign-in

Two-step sign-in asks for a code from an authenticator app after your password,
so a stolen password is not enough on its own.

1. On **Your account**, under **Two-step sign-in**, select **Turn on two-step
   sign-in**. If you signed in more than five minutes ago, DocUp asks for your
   password first. Then select **Start**.
2. Scan the code with your authenticator app. If you cannot scan it, enter the
   key shown under it by hand.
3. Enter the six-digit code your app shows, then select **Confirm**.
4. Save the recovery codes somewhere safe. Each one works once, and DocUp shows
   them only this time.
5. Select **Continue to the dashboard**.

An installation or an organisation can require two-step sign-in. A person who
holds a role above `project_writer` where it is required cannot use the
dashboard until they set it up. [Check your access
rules](assurance.md#multi-factor-authentication) describes the requirement.

## Limits on guessing

| Limit | Value | Counted for |
|---|---|---|
| Password attempts | 5 per minute | The username **and** the IP address together |
| Failed sign-ins to one account | 20 an hour, from everywhere together | The username. An address that has signed in to the account in the last 30 days is never held back by it. |
| Two-step codes | 5 per minute | The sign-in in progress, which exists only between a correct password and a correct code |
| Passkey attempts | 10 per minute | The credential and the IP address |
| Your current password, when you change your password or e-mail address | 6 per minute | The account |
| API requests with a missing or wrong token | 30 per minute, set with `DOCUP_LIMIT_API_REFUSED` | The IP address |

**Why both the username and the address.** Counted by address alone, an office
behind one address locks itself out when someone mistypes their password five
times. Counted by username alone, an attacker could lock out any account they
can name, which turns a defence against guessing into a denial-of-service tool
aimed at whoever they choose. Counted by both, an attacker needs a new address
for every five guesses, and the limit cannot lock anybody
out but themselves.

**Why there is a limit on the account as well.** An attacker with many
addresses gets five guesses a minute from each, and the hourly limit stops that.
It has the weakness just described: a stranger can trip it. So it counts only
failed attempts, and never holds back an address the account has signed in from
in the last 30 days. The account's owner, signing in from somewhere new during
an attack, waits up to an hour. Tripping the limit writes a warning to the
application log, with the account as a hash.

There is no growing lockout, no CAPTCHA and no risk scoring. The standard
allows that, as long as the limits are written down, as they are here.

## The first administrator

`docup:install` creates the first administrator, and applies exactly the rules
above. It reads the password at a prompt, or from a file or a pipe, never as an
option, because an option's value is kept in the shell's history and shown in
the process list. [Install DocUp](installing.md#create-the-first-administrator-from-a-script)
shows how to do it from a script.

## API tokens

An API token lets a script or a pipeline call DocUp's API as you. Create one on
your organisation's **API tokens** page: a token can do only what you can, and
DocUp shows its secret once.

- **Every token has an expiry date.** There is no token that never expires, and
  no setting to create one.
- **No token can administer the whole installation.** DocUp refuses such a token
  when it is created. Use the command line on the server for that.
- **A token can be tied to networks.** A token limited to a list of address
  ranges is refused from anywhere else, and so is one whose address cannot be
  determined. The ranges are matched as written: `::ffff:203.0.113.20` does not
  match `203.0.113.0/24`, so if your callers use both IPv4 and IPv6, list both.
- **A token that creates tokens cannot give away more than it has.** A token
  holding `token.mint` can create a token through `POST /api/v3/tokens`, and
  the new one is limited by it. It gets no capability, project or network the
  first token lacks. If the first token is tied to networks, the new one is tied
  to the same networks unless you name narrower ones. It also expires no later
  than the first token. The audit log records which token created it.

### Replace a token

Select **Replace** in a token's row to give it a new secret. The old secret
keeps working until its own expiry date, so you can update whatever uses it
without a moment when neither works. You can shorten that overlap, but not
extend it.

A token can be replaced once: a token that already has a replacement cannot be
replaced again, so a token never has more than two working secrets. Replacing a
token checks it again like a new one. If you have lost a capability the token
carries, the replacement is refused, rather than quietly giving you a weaker
token.

**Revoke** stops a token at once, and cannot be undone.

## Every way to prove an identity

DocUp has **eleven** ways to prove an identity, and they are not equally strong.
The strength column says what an attacker has to defeat.

### For people who use the dashboard

| Way to sign in | Strength | Notes |
|---|---|---|
| Password | One factor | The rules above. Argon2id. Limited as above. |
| Password + TOTP | Two factors | Can be required by an installation or an organisation, for roles above `project_writer`. Each code works once. |
| Passkeys | Two factors, resistant to phishing | Shipped turned off, until the library behind them has been assessed. The limit on attempts is in place already. |
| Break-glass | A second factor used in this session, plus a password confirmation and the audit log | An installation owner's emergency read access to one project, for 15 minutes. [Who can read your documentation](access.md#emergency-read-access) describes it. |
| API token | Possession of a token, one factor | Stored as a SHA-256 hash, with a scope and an expiry date. No password re-check applies, because there is no session. |

### For people who read documentation

| Way to sign in | Strength | Notes |
|---|---|---|
| Public | None | The project allows it explicitly. |
| Share link | Possession of an address | Always expires. Optionally works once, counted so that two readers cannot both use a one-use link. |
| Share password | One factor | Argon2id. A flood of attempts is held back before any hash is computed. |
| OIDC | Whatever your provider requires | PKCE S256, the nonce checked, the issuer checked twice, and only the signing algorithms both sides allow. |
| SAML | Whatever your provider requires | Strict mode. Signatures always checked, and each assertion used once within its time window. |
| LDAP | One factor | LDAPS or StartTLS with a verified certificate, no referrals. An empty password is refused before DocUp asks the directory. Installation-wide only; set up from the command line. |
| Client certificate (mTLS) | Possession of a key | The TLS proxy's verdict header is required, not only the certificate. Installation-wide only; set up from the command line. |
| An identity from a trusted proxy (header trust) | Whatever the proxy requires | A shared secret header is required. Installation-wide only; set up from the command line. |

**On strength DocUp cannot see.** For a sign-in through an identity provider,
DocUp knows that an identity was asserted, not how hard it was to assert. DocUp
does **not** require the provider to send how the person signed in (the `acr`,
`amr` or `auth_time` claims): a provider that stopped sending them would lock out
every reader. If you need a particular strength of sign-in,
enforce it at your identity provider, the one place that knows.

[Directories and edge identity](directories.md) explains why LDAP, client
certificates and header trust belong to the whole installation, and how to set
each one up.

## What DocUp does not offer

- **No knowledge-based recovery.** No security questions, password hints or
  "what was your first pet". They are a second, weaker password that people
  publish on social media.
- **No SMS or telephone one-time passwords.** SIM swapping lets an attacker
  take them over.
- **No adaptive or risk-based sign-in.** No device fingerprinting and no
  "impossible travel" scoring. With local accounts and no identity provider,
  turning on two-step sign-in for everyone is the whole of DocUp's
  protection against a stolen password. For device checks, location rules or
  continuous verification, sign people in through your identity provider with
  OIDC or SAML, and set them up there.
- **No password expiry.** Deliberately, as the password rules explain.

This page is also the documentation that ASVS 5.0.0 V6.1 asks for: the limits
on guessing, the list of banned words (there is none), and every way to sign
in, with its strength.

## Next steps

- [Sessions](sessions.md): how long a person stays signed in, and when DocUp
  asks for the password again.
- [Roles and capabilities](roles.md): what each dashboard role can do.
- [Check your access rules](assurance.md): require two-step sign-in, and test
  reader access.
