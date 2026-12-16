# Signing in to the dashboard

This page is the whole picture of how a **person** proves who they are to
DocUp's dashboard, and what stops somebody else doing it for them. Reader
access — who may read a documentation page — is a different question with its
own page: [Who may read it](access.md).

ASVS 5.0.0 V6.1 requires that this page exist. Three of its requirements are
documentation requirements: the anti-automation controls must be written down
(V6.1.1), the list of banned context words must be published (V6.1.2), and
every authentication pathway must be documented together with its strength
(V6.1.3, with V6.3.4 checking that there are no undocumented ones). That last
one is the reason to read this page even if you never change a password:
DocUp has **eleven** ways to prove an identity, and they are not equally
strong.

## The password policy

| Rule | Value | Why |
|---|---|---|
| Minimum length | **15 characters** | The standard's floor is 8 and its recommendation is 15. Length is the only lever that buys real entropy without pushing people towards `P@ssw0rd!`. |
| Maximum length | 256 characters | For Argon2id's sake, not yours. Accepting an unbounded body and feeding it to a deliberately expensive hash is a cheap way to spend a worker. |
| Composition rules | **None** | No required upper case, digit or symbol. This is a requirement, not an oversight — composition rules shrink the search space an attacker must cover, and they are the reason `Password1!` is the most common corporate password in the world. |
| Periodic rotation | **Never required** | A password stays valid until you change it or it is found compromised. Forced 90-day rotation produces `Summer2026!`, then `Autumn2026!`. The standard now forbids requiring it. |
| Hashing | Argon2id, 19456 KiB, t=2, p=1 | OWASP's recommended parameters. Your password is hashed exactly as you typed it — no trimming, no case folding, no truncation. |

Paste works. Password managers work. The field is `type="password"` and
nothing interferes with your browser's own helper.

### The banned words

A password may not **contain** any of these, case-insensitively, and the
comparison folds the obvious substitutions first — so `@cme_d0cs` is caught by
the same rule as `acmedocs`:

- `docup`, `documentation`, `readthedocs`, `docs`, `portal`
- Every label of this installation's own hostname. On
  `docs.acme.example` that is `docs`, `acme` and `example`.
- Every organisation name and slug on the installation, and each word of a
  multi-word name. "Acme Platform Engineering" bans `acme`, `platform`,
  `engineering` and the whole phrase.
- Your own name, and the part of your email address before the `@`.

Words shorter than four characters are not used, because they would match
almost any passphrase and the rule would stop being usable.

The reason this list exists at all: an attacker who knows which product and
which company they are attacking does not start from a leaked-password list.
They start from `acme`, `acmedocs` and `acmeportal2026` — and a
fifteen-character minimum does nothing whatsoever against `acmeplatformdocs`.

### The common-password check, stated honestly

The standard asks for a check against "the top 3000 passwords **which match
the application's password policy**". Read the qualifier. At fifteen
characters, almost every entry in every published top-3000 list is already too
short to be accepted, so shipping one would be a three-thousand-line file in
which every line is unreachable — an impressive-looking control that catches
nothing.

What fifteen characters actually lets through is **padding**, so that is what
DocUp checks:

- a short password repeated — `passwordpassword`, `abcabcabcabcabc`
- one character held down — `aaaaaaaaaaaaaaa`
- a keyboard walk — `qwertyuiopasdfg`, in either direction
- the long passphrases that are themselves famous — `correcthorsebatterystaple`
  is the most predictable passphrase in the world, because a comic strip made
  it so

**This is not a breach corpus and DocUp does not claim it is.** If you want the
real thing:

```dotenv
DOCUP_PASSWORD_BREACH_CHECK=true
```

That adds a check against the Have I Been Pwned range API on every password
change. Two things to know before you depend on it:

1. It is an **outbound HTTPS request**. On an installation with no egress —
   which is a normal way to run a self-hosted documentation portal — every
   password change will fail.
2. The framework's implementation **fails open**. A timeout returns "not
   compromised". An installation that believed it had the control would
   silently not have it, which is worse than not having it, because it is
   believed.

It is off by default for those two reasons and not because the control is
weak. Turn it on knowingly.

## What stops somebody guessing

| Control | Limit | Keyed on |
|---|---|---|
| Password attempts | 5 per minute | The submitted username **and** the IP address |
| Failed sign-ins to one account | 20 an hour, from everywhere together | The submitted username. An address that has signed in to the account in the last 30 days is never held by it |
| Two-factor code | 5 per minute | The pending login, which exists only between a correct password and a correct code |
| Passkey attempts | 10 per minute | The credential id and the IP address |

**Why both the username and the IP.** Keyed on the IP alone, one office behind
a single address locks itself out the moment somebody fat-fingers their
password five times. Keyed on the username alone, an attacker locks out any
account they can name, at will — which turns a brute-force defence into a
denial-of-service tool pointed at whoever they choose. Keyed on the pair, an
attacker must own a new address for every five guesses, and the pair limit
**cannot lock anybody out but themselves**.

**Why there is a limit on the account as well.** An attacker who does own many
addresses gets five guesses a minute from each. The hourly limit stops that,
and it has the weakness described above: a stranger can trip it. So it counts
only failed attempts, and it never holds an address the account has signed in
from in the last 30 days. Its owner, signing in from somewhere new during an
attack, waits up to an hour. Tripping it writes a warning to the application
log, with the account as a hash.

There is no escalating lockout, no CAPTCHA and no adaptive scoring. The
standard permits this; what it does not permit is a control nobody can find
written down.

## The first administrator

`docup:install` creates it, reads the password interactively — never as an
argument, which would land in your shell history and in the process list — and
applies **exactly the policy above**. It used to apply a weaker rule of its
own, which meant the most privileged account on the installation was created
under looser constraints than every later password change. That is the kind of
inconsistency V6.3.4 is about, and it is why this page lists every pathway
rather than describing the main one.

## Every way to prove an identity

Eleven pathways. The strength column is what an attacker has to defeat, and it
is not the same everywhere.

### Dashboard — for people who administer DocUp

| Pathway | Strength | Notes |
|---|---|---|
| Password | Single factor | The policy above. Argon2id. Rate limited. |
| Password + TOTP | Two factors | Enforceable per installation and per organisation; **required above `project_writer`** where enforcement is on. Each code is usable once. |
| Passkeys | Two factors, phishing-resistant | Shipped disabled pending a library assessment. The rate limiter is registered anyway, so enabling it does not discover a missing limiter in production. |
| Break-glass | Two factors in this session, plus step-up and audit | An installation owner whose current session used their second factor may open a time-boxed window. Every action inside it is audited as break-glass. |
| API token | Bearer, single factor | Prefixed, SHA-256 hashed, scoped, mandatory expiry. **No token may hold installation-scope administrative capability**, validated at mint. Step-up does not apply — there is no session to re-authenticate. |

### Reader — for people who read documentation

| Pathway | Strength | Notes |
|---|---|---|
| Public | None | The project says so explicitly. |
| Share link | Possession of a URL | Mandatory expiry; the database refuses a link without one. Optionally single-use, counted atomically. |
| Share password | Single factor | Argon2id, and a flood is throttled **before** any hash is computed. |
| OIDC | Whatever the provider enforces | PKCE S256 required, nonce compared against a stored digest, issuer pinned twice, algorithm allowlist intersected with the provider's and never adopted from it. |
| SAML | Whatever the provider enforces | Strict mode. Signature presence and integrity always validated; assertions processed once within their validity window. |
| LDAP | Single factor | LDAPS or StartTLS with certificate verification; DN and filter escaping; referral chasing off. An empty password is refused **before** the network, because a directory that permits anonymous bind would otherwise accept it. |
| Client certificate (mTLS) | Possession of a key | The terminator's **verdict** header is mandatory, not just the certificate — `ssl_verify_client optional` forwards a certificate even when verification failed. |
| Asserted identity (header trust) | Whatever the terminator enforces | A shared secret header is mandatory. Must be named explicitly; the permissive default does not reach it. |

**On strength the product cannot see.** For the federated pathways, DocUp
knows an identity was asserted, not how hard it was to assert. It deliberately
does **not** require an `acr`, `amr` or `auth_time` claim of a provider: a
provider that stopped sending the value would lock out every reader, and
putting a third party on the authorisation path in a way that can fail is
precisely what DocUp refuses to do. If you need a guaranteed authentication
strength, enforce it at your identity provider — the one place that knows.

## What we have not built

- **No knowledge-based recovery.** No security questions, no password hints,
  no "what was your first pet". They are a second, weaker password that people
  publish on social media.
- **No SMS or telephone one-time passwords.** Not offered at all, which is the
  Level 3 position, because SIM swapping is not a hypothetical.
- **No adaptive or risk-based authentication.** No device fingerprinting, no
  impossible-travel scoring.
- **No password expiry.** Deliberately; see the policy table.

## Related

- [Who may read it](access.md) — the authorisation side, and the
  reason codes a refusal can carry
- [Sessions and their limits](sessions.md) — what happens after you sign in
- [Connecting an IdP](oidc.md) and [Connecting SAML](saml.md) — the federated
  pathways in detail
- [Proving who may read it](assurance.md) — the policy simulator and the
  nightly linter
