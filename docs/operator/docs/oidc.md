# Connect an OpenID Connect provider

Let readers sign in to private documentation with your organisation's
accounts, through an OpenID Connect identity provider such as Keycloak, Entra
ID or Okta. The dashboard connects a provider to one project. To connect one
to every project of an organisation, use the
[command line](#for-a-whole-organisation).

For passwords, share links and reader tokens instead, see [Private
documentation without an identity provider](providers.md). For SAML, see
[Connect a SAML provider](saml.md).

## Before you begin

Register DocUp as a client at your identity provider, and collect these:

| From your provider | Where it goes in DocUp |
|---|---|
| The issuer URL | **Issuer** |
| A client ID | **Client ID** |
| A client secret, for a confidential client | **Client secret**, which DocUp encrypts |

You also register a redirect URI at your provider. Each binding has its own, so
DocUp shows it once you have created the binding: under the binding's name on
the **Access** page, and from `docup:auth:create`. It looks like this:

```text
https://<your dashboard host>/_/auth/oidc/callback/<binding-id>
```

If your provider will not create a client without a redirect URI, enter any
address on your dashboard's hostname, and replace it afterwards.

🛑 **Do not share one redirect URI between bindings.** The address is how DocUp
knows which provider answered. Without that, whoever runs one project's provider
could collect sign-in codes meant for another's.

🛑 **Register one redirect URI for a binding, whatever custom domains your
projects use.**
Do not register one for each documentation domain. The provider never learns
which domain the reader started from: DocUp keeps that itself and reads it back
from its own database. This was tested with Keycloak 26.0.8, which issued codes
for readers arriving from two different custom domains against one registered
URI.

### The issuer must be exact

```text
✅ https://idp.example.com/realms/engineering
✅ https://tenant.auth0.com/
❌ https://idp.example.com/realms/engineering?x=1
❌ http://idp.example.com/realms/engineering
```

DocUp compares the `iss` claim byte for byte with this value, and builds the
discovery address from it. Copy the issuer exactly as your provider publishes
it, including a final slash if it has one: Auth0 and authentik do. DocUp never
adds or removes one. If the two differ only by that slash, the probe says so.

## Connect a provider

### In the dashboard

1. Open the project in the dashboard, and select **Access**.
2. Under **Authentication bindings**, choose **OIDC** as the **Type**, and
   enter a **Name** that readers will recognise.
3. Enter the **Issuer**, the **Client ID** and, for a confidential client, the
   **Client secret**.
4. Under **Provisioning**, choose **Create readers on first sign-in**.
5. Select **Create binding**. The binding starts as `draft`, and its redirect
   URI is shown under its name. Register that at your provider.
6. In the binding's row, select **verifying**, then **Probe**.
7. Select **Test login**, and sign in through your provider yourself.
8. When the probe and the test login have both passed, select **active**.

### From the command line

`docup:auth:create` takes every setting, and reads the client secret from
standard input:

```bash
printf '%s' "$CLIENT_SECRET" | docker compose exec -T app php artisan docup:auth:create handbook oidc "Engineering sign-in" \
    --config=issuer=https://idp.example.com/realms/engineering --config=client_id=docup \
    --config=provisioning=create_reader_and_map_groups --secret=client_secret
```

The command prints the redirect URI. Register it at your provider, then move the
binding to `verifying`, probe it, and start a test login:

```bash
docker compose exec app php artisan docup:auth:transition <binding-id> verifying
docker compose exec app php artisan docup:auth:probe <binding-id>
docker compose exec app php artisan docup:auth:test-login <binding-id> --as=you@example.com
```

`docup:auth:test-login` prints the address to open. After you sign in there,
make the binding active:

```bash
docker compose exec app php artisan docup:auth:transition <binding-id> active
```

### For a whole organisation

One provider can serve every project of an organisation, and people can then
use it to [connect AI applications](agents.md) too. Create it with
`--scope=organisation`, and give the organisation's short name in place of the
project:

```bash
printf '%s' "$CLIENT_SECRET" | docker compose exec -T app php artisan docup:auth:create acme oidc "Acme sign-in" --scope=organisation \
    --config=issuer=https://idp.example.com/realms/acme --config=client_id=docup \
    --config=provisioning=create_reader_and_map_groups --secret=client_secret
```

Then probe it, complete a test login and make it active, as above.

### What the probe tells you

The probe fetches your provider's discovery document and key set, so a failure
is a setting you can fix before any reader sees it. It also says whether DocUp
sees a confidential or a public client. If you set a client secret and the
probe says "public client", the secret did not arrive.

Neither the probe nor the test login is enough alone. A provider set up against
the wrong directory passes every probe: only a person signing in shows that it
admits the right people.

## Readers and groups

### What DocUp asks your provider for

DocUp asks for the `openid profile` scopes, and one more of your choosing if
your provider needs it to release group claims.

🛑 **DocUp does not ask for `email`, on purpose.** DocUp identifies readers by
`sub`, never by email address. A project administrator controls their own
directory, so matching readers by email would let them claim any address they
liked. An email address DocUp does not need is also personal data it should
not hold. So DocUp shows readers by a display name or a short identifier,
never by email. Your directory knows who each reader is.

| Setting | What it sets | Default |
|---|---|---|
| `groups_claim` | The claim your provider puts group names in | `groups` |
| `groups_scope` | A scope to ask for, so that the provider releases groups | None |

Keycloak sends `groups`. Entra ID sends `roles`. Okta sends whatever your
administrator named it.

### Provisioning

Provisioning decides what happens when someone signs in for the first time:

| Mode | What happens |
|---|---|
| `disabled` | The sign-in is refused, and recorded in the audit log. |
| `create_reader` | DocUp creates a reader for them, and ignores their groups. |
| `create_reader_and_map_groups` | DocUp creates a reader, and applies your group mappings. |

🛑 **`disabled` is the default for a binding created from the command line or
the API.** It admits only readers you created by hand, and the audit log
records every refusal, so you find out that someone who should have access
does not before they tell you.

### Group mappings follow your provider

Map each of your provider's groups to a reader group, which reader rules can
name, with `docup:auth:map-group`. List a binding's mappings with `--list`, and
remove one with `--remove=<mapping-id>`:

```bash
docker compose exec app php artisan docup:auth:map-group <binding-id> engineers --reader-group=engineering
docker compose exec app php artisan docup:auth:map-group <binding-id> --list
```

The audit log records each change, and it takes effect from the next request.
The API does the same for a project's or an organisation's own binding:
`GET`, `POST` and `DELETE` on `.../bindings/{binding}/group-mappings`, with
`provider_group` and either `reader_group` or a `role` and its `scope`.

A reader group makes a reader a **member** of the organisation the mapping is
for, and of no other. A binding that belongs to an organisation or a project
maps for that organisation. 🛑 An installation-wide binding serves every
organisation, so name the one each group is for with `--organisation`. DocUp
refuses a reader group on an installation-wide binding without it:

```bash
docker compose exec app php artisan docup:auth:map-group <binding-id> engineers --reader-group=engineering --organisation=<organisation-id>
```

With `create_reader_and_map_groups`, each sign-in compares the groups your
provider sends with the ones DocUp has recorded, and **adds and removes**
groups to match.

🛑 A reader removed from a group at your provider loses it at their next
sign-in, not only "stops gaining it". For most organisations, removing someone
from a group at the identity provider is the whole of offboarding.

The change takes effect on the reader's next **request**: DocUp moves the
project's change counter, so any short-lived grant the reader holds stops
working at once.

### Dashboard roles are never mapped from a project's provider

Only a binding for the whole installation or an organisation could map a group
to one of DocUp's dashboard roles, and DocUp 1.0 creates bindings for projects
only. A binding for a **project** can never map a dashboard role, and no
setting changes that.

🛑 A project administrator sets up a project's binding against a directory they
control. If that binding could map a group to `installation_owner`, they would
only have to add themselves to a group in their own directory. DocUp refuses
such a mapping when you save it, in the database, and again at sign-in. For the
same reason, an organisation's binding cannot map an installation role.

## What DocUp always checks

DocUp uses the authorisation code flow with PKCE, and nothing else: no implicit
flow, no hybrid flow and no password grant, as RFC 9700 advises. None of these
checks is a setting, because a protocol check that can be switched off is one
that eventually is:

| Check | What it stops |
|---|---|
| **PKCE S256, always** | Someone who intercepts an authorisation code from using it |
| **An address for each binding** | A code from one provider being sent to another, which could then use it |
| **Exact `iss`** | One provider claiming to be another, or a lookalike such as `…example.com.attacker.test` |
| **Exact `aud`, and `azp`** | A token made for another client at the same provider |
| **Single-use `nonce`** | An ID token from an earlier sign-in being used again in a later one |
| **`at_hash`** | An ID token and an access token from two different exchanges being combined |
| **Allowed signing algorithms only** | `alg: none`, and `HS256` signed with your own published public key |
| **Keys chosen by `kid`** | A token choosing which key checks it |
| **No implicit flow** | A token in an address, where browser history and proxy logs keep it |

🛑 **DocUp allows asymmetric algorithms only**: `RS256`, `RS384`, `RS512`,
`ES256` and `ES384`. A symmetric signature makes the checking key a
shared secret, and a key published in a key set is not a secret. If your
provider offers only `HS256`, DocUp cannot use it, and the probe says so before
any reader tries to sign in. DocUp also ignores a symmetric key published in
your key set, even one marked for signing.

### Key rotation needs nothing from you

DocUp keeps your provider's key set for an hour, and fetches it again when a
token names a key it has not seen. It does that at most once a minute for each
binding. Without that limit, anyone who could reach your documentation could
send tokens naming random keys, and make DocUp flood your provider.

Rotation still works by itself. Publish a new key before you sign with it, as
every major provider does, and DocUp has fetched it long before the first token
signed with it arrives.

## Let your identity provider connect AI applications

People normally connect an AI application themselves, and agree to it on a
page DocUp shows them. Your identity provider can do it for them instead: it
signs a short-lived statement that a person may use an application here, and
DocUp accepts it. Nobody is asked, and your provider's own policy decides who
may connect what.

This is MCP's Enterprise-Managed Authorization. Your provider must be able to
issue an **Identity Assertion JWT Authorization Grant** (ID-JAG). It is new,
and many providers cannot yet, so check yours first.

!!! warning "Use a provider that serves your organisation alone"
    Every application your provider serves can ask it for one of these
    statements. If its issuer address is shared with other companies, their
    people could be let in as well. DocUp refuses a statement that names a
    tenant, but a provider that shares an issuer may not say so.

To turn it on, as an organisation administrator:

1. Ask the operator to add the provider
    [for the whole organisation](#for-a-whole-organisation), and to activate
    it. A single project's own provider cannot be used.

2. Open **AI agents**, and under **Connect through your identity provider**
    choose it.

3. Give the **audience**, **resource** and **scope** shown there to whoever runs
    your provider.

4. Allow each application under **Which applications may connect**, or approve
    it when it first asks. Your provider vouches for the person. You still
    decide where your documentation may be sent.

What to expect afterwards:

- **What they can read does not change.** Each person's application reads what
  that person may read, project by project.
- **It lasts an hour at a time.** The application then asks your provider
  again, so somebody you remove there is out within the hour. Remove their
  reader in DocUp to stop it at once.
- **Groups count only if the statement names them**, in the binding's groups
  claim. If your projects are opened by group, have your provider include it.
  Without it, the application reads as somebody in no group.
- **Disconnecting an application does not keep it out.** Your provider can
  connect it again. Refuse the application instead.
- **Turning it off, or choosing another provider, ends every connection it
  made**, at once.

## When a sign-in fails

🛑 **The reader is told nothing.** A failed sign-in gets the project's ordinary
refusal, with no detail about your setup. The reason goes to the audit log,
where you can see it and a stranger cannot.

Each kind of failure has its own audit action, so you can tell a mistake in
your setup from an attack:

| Audit action | What it usually means |
|---|---|
| `oidc.answered_elsewhere.refused` | A sign-in was answered at another binding's address. Either the wrong redirect URI is registered, or someone tried to pass one provider's code to another. |
| `oidc.issuer_mismatch.refused` | The issuer in DocUp and at the provider differ. |
| `oidc.audience_mismatch.refused` | A wrong client ID, or a token for a different client. |
| `oidc.at_hash_invalid.refused` | The ID token's `at_hash` does not match the access token that came with it. A provider that sends no `at_hash` is accepted. |
| `oidc.key_not_pinned.refused` | A key rotation DocUp has not caught up with yet, or a forged token. |
| `oidc.algorithm_not_allowed.refused` | Your provider signs with an algorithm DocUp refuses. |
| `oidc.nonce_replayed.refused`, `oidc.state_expired.refused` | A reader took too long or tried again, or someone is replaying a sign-in. |
| `oidc.provisioning_disabled.refused` | Someone signed in who has no reader in DocUp. |
| `oidc.implicit_flow_refused.refused` | A token arrived in the callback's query, which DocUp never asks for. |

An AI application your provider connects has these as well. The event's
`flow` is `id_jag`, and the application itself is told only `invalid_grant`:

| Audit action | What it usually means |
|---|---|
| `oidc.audience_mismatch.refused` | The provider's audience is not the one on the **AI agents** page, or it named several. |
| `oidc.resource_mismatch.refused` | It is for another address than your organisation's. |
| `oidc.scope_missing.refused` | The provider did not grant `docs:read`. |
| `oidc.client_mismatch.refused` | It was issued to a different application. |
| `oidc.assertion_replayed.refused` | It was used before. The application is retrying wrongly, or somebody has a copy. |
| `oidc.lifetime_too_long.refused` | It is good for more than five minutes. |
| `oidc.assertion_type_mismatch.refused` | It is another kind of token, such as an ID token. |
| `oidc.tenant_unsupported.refused` | The provider's issuer is shared by several tenants. |
| `oidc.proof_required.refused` | It is tied to a key, which DocUp does not support. |

To find them in the audit log:

```bash
docker compose exec -T app php artisan docup:audit:export | grep '"action":"oidc\.'
```

If the binding has become `degraded`, readers get a `503` that names it, and
DocUp does **not** fall back to another sign-in method or to public. [Private
documentation without an identity provider](providers.md#a-degraded-binding-refuses-readers)
explains why, and how to bring it back.

## Limits

- **SCIM is not in this release.** Group membership is what your provider sends
  at sign-in, so a change at your provider reaches DocUp when the reader next
  signs in.
- **LDAP is a separate sign-in method**, on [Directories and edge
  identity](directories.md).

## Next steps

- [Who can read your documentation](access.md#add-a-rule): write the rule that
  admits readers who sign in through this binding.
- [Sessions](sessions.md): how long a reader stays signed in, and how signing
  out reaches every device.
- [Check your access rules](assurance.md): test the rule as a particular reader.
