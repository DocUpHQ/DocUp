# Keys, escrow and rotation

DocUp depends on three keys that live **outside** the database and outside every
backup. Every repository token, TLS private key, ACME account key, identity
provider secret, two-step sign-in secret and private build variable is sealed
under one of them. This page explains how to keep a safe copy of the keys, how to
replace `APP_KEY` without downtime, and what to do if a key is lost.

🛑 Losing a key cannot be undone. Nothing on this page recovers a lost key's
secrets: it helps you avoid losing one, and replace what it sealed if you do.

## The three keys

| Setting | What it protects | What losing it costs |
|---|---|---|
| `APP_KEY` | Every sealed secret: it is the KEK every data key is wrapped under, the key-encryption key that seals each record's own key | Every provider secret, certificate key, ACME account key and two-step sign-in secret, for good |
| `APP_PREVIOUS_KEYS` | Records not yet moved to the current `APP_KEY` since the last rotation | Whatever a rotation has not reached yet |
| `DOCUP_AUDIT_KEY` | The hash chain that proves the audit log was not edited (`k_audit`) | The log stays readable, but can no longer be proved unedited |

`DOCUP_AUDIT_KEY` is deliberately **not** derived from `APP_KEY`. One stolen key
should not be able to both read the credentials and re-chain the log that records
the theft.

## Keep a copy of the keys

To print the keys' fingerprints, without the keys themselves:

```bash
docker compose exec app php artisan docup:keys:export
```

Each fingerprint is sixteen hexadecimal characters that identify a key without
revealing it. They are the same values `docup:backup` records in each backup's
manifest, so you can tell that a copy of the keys belongs with a backup before
you restore it.

To write the keys themselves to a file, then copy it out of the container and
delete it there:

```bash
docker compose exec app php artisan docup:keys:export --out=/tmp/docup-keys.env
docker compose cp app:/tmp/docup-keys.env ./docup-keys.env
docker compose exec app rm /tmp/docup-keys.env
```

DocUp creates the file readable by its owner only, before writing anything to
it, and refuses to overwrite a file that already exists.

!!! warning "Move the file off this host, then delete it here"

    🛑 Keep the keys in a password manager, a sealed envelope in a safe, or a key
    management service: anywhere that is not the machine they protect. Never
    keep them beside a backup: the backup holds the sealed secrets, the file
    holds the key, and together they are the whole secret in one place.

## Rotate `APP_KEY`

You can replace `APP_KEY` while DocUp keeps serving documentation and the
dashboard stays up. Each record's secret is sealed with a key of its own, and only
that key is sealed with `APP_KEY`. So a rotation re-seals 60 bytes for each
record, and never decrypts or changes the secret itself.

1. **Keep the current key.** Copy `APP_KEY` somewhere safe first. The whole
   rotation depends on the old key still being readable.

2. **Make a new key:**

    ```bash
    docker compose exec app php artisan key:generate --show
    ```

    In `.env`, put the new value in `APP_KEY`, and the **old** value at the
    **front** of `APP_PREVIOUS_KEYS`, which is a comma-separated list, newest
    first. Then run `docker compose up -d`.

3. **Check what the rotation would do:**

    ```bash
    docker compose exec app php artisan docup:keys:rotate
    ```

    Read the table. `already current` and `would re-wrap` together should cover
    every sealed record, and `stranded` must be zero. If everything is
    `stranded`, one of the two settings almost certainly has a typing mistake:
    stop and check them.

4. **Rotate:**

    ```bash
    docker compose exec app php artisan docup:keys:rotate --confirm
    ```

    It is safe to run while DocUp is serving, and safe to run again: a record
    already under the new key is counted and skipped. A record that someone
    changes during the run is reported as `contended` and left alone. Run the
    command again, and it will be done.

5. **Only now, remove the old key from `APP_PREVIOUS_KEYS`.** 🛑 The command exits
   with an error while anything is `stranded`: check that before you remove the
   old key. A stranded record is one only the old key can open, so removing the
   key is what loses it.

### What gets rotated

All ten sealed families, in one pass:

| Table | What it holds |
|---|---|
| `repository_credentials` | source-forge tokens |
| `component_variables` | private build variables |
| `webhook_integrations` | incoming webhook signing secrets |
| `webhook_endpoints` | outgoing webhook signing secrets, both the current and the outgoing one |
| `certificates` | TLS private keys |
| `acme_accounts` | ACME account keys |
| `grant_signing_keys` | the Ed25519 grant signing keys |
| `auth_provider_bindings` | identity-provider client secrets |
| `users` | two-step sign-in secrets and recovery codes |
| `reader_identities` | where each directory reader is in your LDAP directory |

A test fails DocUp's own build if an eleventh family is added without a rotation
entry. A rotation that missed a family would report success, the operator would
remove the old key, and those records would be lost, discovered weeks later at a
certificate renewal or a reader's sign-in.

### What removing the old key still changes

Two things depend on the key itself rather than being sealed under it, so a
rotation cannot move them:

- **Dashboard sessions.** Session cookies are encrypted with `APP_KEY`. Once the
  old key is gone from `APP_PREVIOUS_KEYS`, anyone who has not used the
  dashboard since the rotation signs in again.
- **Readers who sign in through an identity provider.** DocUp recognises a
  returning reader by a keyed fingerprint of the provider's identifier, and moves
  it to the new key when they next sign in. A reader who has not signed in by the
  time the old key goes is treated as new. Their access is still decided from
  the provider's groups, but their earlier record stays behind, separately,
  until its retention period ends.

If you are not rotating because a key leaked, leave the old key in
`APP_PREVIOUS_KEYS` for a few weeks, so that most people sign in again before
it goes. If it did leak, remove it as soon as `stranded` is zero.

### Rotation never sees your secrets

`docup:keys:rotate` has no code path that produces a plaintext, and a test checks
that none exists. A rotation written the obvious way, decrypting then
encrypting again, would hold every secret in the installation in plain text, in
one process, for a minute: the most attractive moment in DocUp for an attacker.
That moment does not exist. It is also why a security administrator can rotate
the key, but can never read a secret.

## When `APP_KEY` is genuinely gone

🛑 **Nothing below recovers a secret. Every step replaces one.** The secrets are
gone, and time spent trying to decrypt them is time not spent replacing them.

First, find out what is affected:

```bash
docker compose exec app php artisan docup:keys:rotate
```

The number of stranded records in each table is your list of work, and the
command prints how to replace each affected family. Then, family by family:

- **Repository tokens**: create a new token at your git provider, and connect
  the account again. Revoke the old token at the provider: DocUp can no longer
  tell you which one it was.
- **Private build variables**: enter each one again, with
  `PUT /api/v3/components/{component}/variables/{name}`. Variable **names** are
  not encrypted, and `GET /api/v3/components/{component}/variables` lists them,
  so you still know what to enter.
- **Incoming webhooks**: make a new secret, then enter it in your git
  provider's webhook settings. Deliveries fail their signature check until you
  do.
- **Outgoing webhooks**: make a new secret, then give it to whoever checks the
  signature at the other end.
- **Certificates**: let ACME issue new ones, or upload your own certificate and
  key again. The certificate chain is not encrypted, and the private key is.
- **ACME accounts**: create a new account. The certificate authority issues
  against a new one.
- **Grant signing keys**: run `docup:readers:rotate` twice. The first run
  publishes a new key and leaves the lost one signing, so sign-in still fails.
  Wait as long as it tells you, one JWKS cache window, then run it again: the
  new key starts signing. Check with `docup:readers:rotate --status` that the
  active key is the new one. Every reader session the lost key signed stops
  working, and readers sign in again.
- **Identity providers**: enter the client secret again, from your provider's
  console. The client ID and settings are not encrypted, so the binding itself
  stays.
- **Two-step sign-in**: run `docup:users:reset-two-step <email> --confirm` for
  each person. They sign in with their password, and set it up again. The same
  command helps someone who has lost both their authenticator and their recovery
  codes: make sure the request really came from them.
- **Directory entries**: nothing to do. Each reader's entry is recorded again at
  their next sign-in, and the groups it gave them lapse until then.

Finally, run `docup:keys:rotate` again, and check that `stranded` is zero. Until
it is, the database holds records no key opens, and nothing in DocUp will tell
you about them again until something tries to use one.

## When `DOCUP_AUDIT_KEY` is gone

This failure is smaller. The audit log is **not** encrypted with this key, so
every entry stays readable. What is lost is the hash chain, so
`docup:audit:verify` can no longer prove the log was not edited.

Set a new `DOCUP_AUDIT_KEY`. Entries written from then on are chained under the
new key, and verify. Earlier entries do not, and `docup:audit:verify` reports the
break rather than hiding it. That report is the honest record of an incident, so
keep it.

DocUp cannot rotate the audit key on purpose, because entries signed with the old
key must keep verifying. [The audit log](audit.md#the-audit-key-cannot-be-replaced)
explains it.

## Next steps

- [Back up and restore](backup.md): the backups these keys belong with.
- [The audit log](audit.md): what the audit key protects.
- [Data protection and retention](data-protection.md): what DocUp holds, and
  for how long.
