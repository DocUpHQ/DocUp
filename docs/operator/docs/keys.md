# Keys, escrow and rotation

DocUp holds three pieces of key material that live **outside** the database and
outside every backup archive. Everything a build clones with, every TLS private
key, every ACME account key, every identity-provider client secret, every
two-step sign-in secret and every private build variable is sealed under one of them.

🛑 Losing them is not recoverable. §9.1.7 is explicit about it, and this page is
the other half of that sentence: how to keep a copy, how to change the key
without downtime, and what to do on the day the copy is gone.

## The three keys

| Variable | What it protects | What losing it costs |
|---|---|---|
| `APP_KEY` | the KEK every data key is wrapped under | every provider secret, certificate key, ACME account key and two-step sign-in secret, permanently |
| `APP_PREVIOUS_KEYS` | records not yet re-wrapped since the last rotation | whatever a rotation has not reached yet |
| `DOCUP_AUDIT_KEY` | the audit log's HMAC chain (`k_audit`) | the log stays readable and stops being provable |

`DOCUP_AUDIT_KEY` is deliberately **not** derived from `APP_KEY`. One stolen key
should not be able to both read the credentials and re-chain the log that records
the theft.

## Escrow

```
docup:keys:export
```

With no arguments this prints **fingerprints only** — sixteen hex characters
that identify a key without revealing it. They are the same key check values
`docup:backup` records in its manifest, so you can hold an escrow envelope
beside an archive and know the two belong together before you restore.

To take the keys themselves:

```
docup:keys:export --out=/root/docup-keys.env
```

The file is created with mode `0600` before anything is written to it, and the
command refuses to overwrite an existing one.

🛑 **Move that file off this host and delete it here.** A password manager, a
sealed envelope in a safe, a KMS — anywhere that is not the machine the keys
already protect. And never store it with a backup archive: the archive holds the
ciphertext, the file holds the key, and the two together are the whole secret in
one place.

## Rotating `APP_KEY`

§15.2 asks whether rotation re-wraps data keys **online**. It does. A rotation
rewrites 60 bytes per record and never touches the payload, so the installation
keeps serving documentation and the dashboard stays up throughout.

That is possible because of how records are sealed (§9.1.7): the payload is
encrypted under a per-record data key, and only that data key is wrapped under
the KEK. Changing the KEK re-wraps the data key. The ciphertext is identical
afterwards — byte for byte.

1. **Keep the current key.** Copy `APP_KEY` somewhere before you change it. The
   whole rotation depends on the old key still being readable.

2. **Generate the new one and demote the old.**

   ```
   php artisan key:generate --show
   ```

   Put the new value in `APP_KEY`, and the **old** value at the FRONT of
   `APP_PREVIOUS_KEYS` (comma-separated, newest first).

3. **Dry run.**

   ```
   docup:keys:rotate
   ```

   Read the table. `already current` plus `would re-wrap` should account for
   every envelope, and `stranded` must be zero. A dry run that reports
   everything as stranded almost always means a typo in one of the two
   variables — stop and check them rather than proceeding.

4. **Rotate.**

   ```
   docup:keys:rotate --confirm
   ```

   Safe to run while the installation serves. Safe to run again: a record
   already under the current KEK is counted and skipped. If a record is
   re-sealed by a user in the middle of the run it is reported under
   `contended` and left alone — run the command again and it will be current.

5. **Only now retire the old key.** 🛑 The command exits non-zero while anything
   is stranded, and that exit code is the thing to check before you remove the
   old value from `APP_PREVIOUS_KEYS`. A stranded record is one the old key can
   still open; discarding the key is what makes the loss permanent.

### What gets rotated

All ten sealed families, in one pass:

| Table | Holds |
|---|---|
| `repository_credentials` | source-forge tokens and deploy keys |
| `component_variables` | private build variables |
| `webhook_integrations` | incoming webhook signing secrets |
| `webhook_endpoints` | outgoing webhook signing secrets, **both** the current and the rollover envelope |
| `certificates` | TLS private keys |
| `acme_accounts` | ACME account keys |
| `grant_signing_keys` | the Ed25519 grant signing keys |
| `auth_provider_bindings` | identity-provider client secrets |
| `users` | two-step sign-in secrets and recovery codes |
| `reader_identities` | where each directory reader is in your LDAP directory |

An eleventh sealed family added without a rotation entry fails CI. That tripwire
exists because the failure it prevents is silent: a rotation that misses a family
reports success, the operator retires the old key, and those records become
unrecoverable — discovered weeks later at a certificate renewal or a reader
sign-in.

### What removing the old key still changes

Two things are tied to the key itself rather than sealed under it, so a
rotation cannot carry them over:

- **Dashboard sessions.** Cookies are encrypted with `APP_KEY`. Once the old key
  is out of `APP_PREVIOUS_KEYS`, anyone who has not used the dashboard since the
  rotation signs in again.
- **Readers who sign in through an identity provider.** DocUp recognises a
  returning reader by a keyed digest of the provider's identifier, and moves it
  to the new key when they next sign in. A reader who has not signed in by the
  time the old key goes is treated as a new reader. Their access is decided
  from the provider's groups as before, but their earlier identity record stays
  behind, separate, until its retention period ends.

If you are not rotating because a key leaked, leave the old key in
`APP_PREVIOUS_KEYS` for a few weeks, so that most people have come back before
it goes. If it did leak, remove it as soon as `stranded` is zero.

### Rotation cannot read your secrets

`docup:keys:rotate` has no code path that produces a plaintext, and a test
asserts the absence. §9.1.7 requires that `installation_security_admin` may
rotate but never read, and a rotation written the obvious way — decrypt, then
re-encrypt — would produce every secret in the installation in plaintext, in one
process, in one minute. That is the single most attractive moment in the product
for an attacker, and it does not exist.

## When `APP_KEY` is genuinely gone

This is §15.2's "re-enter all IdP secrets" procedure. Read the first line twice:

🛑 **Nothing below recovers a secret. Every line replaces one.** The plaintext is
gone. Time spent trying to decrypt it is time not spent re-issuing it.

First, find out what is affected:

```
docup:keys:rotate
```

The stranded count per table is your work list, and the command prints the
re-entry instruction for each affected family beneath it. Then, family by
family:

- **Source-forge credentials** — issue a new token or deploy key at the forge and
  re-add the credential. Revoke the old one at the forge; DocUp can no longer
  tell you what it was, so you cannot identify it from here.
- **Private build variables** — re-enter each one with
  `PUT /api/v3/components/{component}/variables/{name}`. The variable **names**
  are stored in plaintext, and `GET /api/v3/components/{component}/variables`
  lists them, so the list of what to
  re-enter is intact even though the values are not.
- **Incoming webhooks** — rotate the integration, then paste the new secret into
  the forge's webhook settings. Deliveries fail signature verification until you
  do.
- **Outgoing webhooks** — rotate the endpoint, then give the new secret to
  whoever verifies the signature at the other end.
- **Certificates** — let ACME re-issue, or upload the certificate and key again
  from your own copy. The chain is stored in plaintext; the private key is not.
- **ACME accounts** — register a new account. An ACME account key is not worth
  recovering and the authority will issue against a new one.
- **Grant signing keys** — `docup:readers:rotate`. Every reader session signed by
  the lost key is invalidated and readers sign in again.
- **Identity providers** — re-enter the client secret from the provider's own
  console. The client ID, the realm and the attribute mappings are plaintext and
  survive, so the binding itself does not need rebuilding.

- **Two-step sign-in** — `docup:users:reset-two-step <email> --confirm` for each
  person. They sign in with their password and set it up again. The same
  command is the way back for somebody who has lost both their authenticator
  and their recovery codes; make sure the request really came from them.
- **Directory entries** — nothing to do. Each reader's entry is recorded again
  when they next sign in, and the groups it gave them lapse until then.

Finally, re-run `docup:keys:rotate` and confirm `stranded` is zero. Until it is,
there are records in the database that no key opens, and nothing in the product
will tell you about them again until something tries to use one.

## When `DOCUP_AUDIT_KEY` is gone

Different failure, smaller. The audit log is **not** encrypted with it — every
event stays readable. What is lost is the HMAC chain, so `docup:audit:verify`
can no longer prove the log has not been edited.

Set a new `DOCUP_AUDIT_KEY`. Events written from then on chain under the new key
and verify normally; events written before it do not, and `docup:audit:verify`
reports the discontinuity rather than hiding it. That report is the honest
record of an incident, and it is worth keeping.
