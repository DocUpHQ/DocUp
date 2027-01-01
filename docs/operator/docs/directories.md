# Directories and edge identity

Three sign-in methods belong to the whole installation rather than to one
project: an LDAP directory, client certificates (`mtls`), and an identity that
a trusted proxy in front of DocUp sends (`header_trust`). This page explains how
each one works and what it requires.

## Set one up

Create an installation-wide method from the command line, on the server. The
first argument is the word `installation`, so the widest scope is never chosen
by accident.

A header-trust binding needs four settings in `.env` before it can be created
and probed. Set them, then recreate the application with `docker compose up -d`:

| Setting | Value |
|---|---|
| `DOCUP_PERMITTED_AUTH_TYPES` | A list that names `header_trust` and every other type you use. See below. |
| `DOCUP_TRUSTED_PROXIES` | Your proxy's address or CIDR. Not `*` or `private`. |
| `DOCUP_ASSERTED_SUBJECT_HEADER` | The header your proxy puts the reader's identity in, such as `X-Forwarded-User`. |
| `DOCUP_ASSERTED_SECRET_HEADER` | The header your proxy puts the shared secret in, such as `X-Docup-Assertion`. |

Then create the binding in `draft`, with the shared secret read from standard
input. Your proxy sends the same value (see [below](#the-identity-header-alone-proves-nothing)):

```bash
DOCUP_ASSERTION_SECRET="$(openssl rand -base64 32)"
printf '%s' "$DOCUP_ASSERTION_SECRET" | docker compose exec -T app php artisan docup:auth:create installation header_trust "Front proxy" --scope=installation --config=subject_format=email --secret=assertion_secret
```

Keep `$DOCUP_ASSERTION_SECRET` for your proxy's configuration. The probe fails
until all four settings are in place and the binding holds the secret, and
names the one that is missing.

Then move it on as any binding: `docup:auth:transition <binding-id> verifying`,
`docup:auth:probe <binding-id>`, a [test
login](providers.md#complete-a-test-login), and `docup:auth:transition
<binding-id> active`. For `mtls` and `header_trust` the test login is an address
on one of your documentation hosts, because only a real request there shows what
your proxy passes on. The API cannot create one, because no API token may hold
an installation-wide permission. An installation-wide method applies to every
project, beside each project's own.

For a sign-in method shared by every project in one organisation, use
`--scope=organisation` with the organisation's slug in place of `installation`,
or `POST /api/v3/organisation/bindings`. Neither accepts these three methods.

## Why these three are installation-wide only

A project administrator cannot create any of the three, and the setting that
allows other unlisted sign-in types does not reach them. Each one either reaches
into your internal network or trusts something only your TLS proxy can know:

| Method | What a project administrator could otherwise do |
|---|---|
| `ldap` | Point DocUp at any host on your network, and read the answer through the error message. |
| `mtls` | Choose which certificate authority is trusted for their project. |
| `header_trust` | Choose which header DocUp believes a reader's identity from. |

For directory sign-in on one project, connect a project's OpenID Connect or SAML
binding to your directory's own sign-in service instead.

`header_trust` is also off until you name it in `DOCUP_PERMITTED_AUTH_TYPES`.
With the setting empty, as shipped, every other built-in type is allowed,
`mtls` included. Naming any type turns the setting into the complete list: set
it to `header_trust` alone and every other type is refused for new bindings,
so name every type you use.

## LDAP

### What your directory must provide

DocUp needs four things from your directory, and none of them can be turned off:

- **A service account.** DocUp signs in with it to search: there is no
  anonymous search. Many directories accept an anonymous search and return
  results without the attributes you asked for, which looks like "the user does
  not exist" for every user.
- **TLS.** DocUp connects to `ldaps://` directly, and upgrades `ldap://` with
  StartTLS, refusing the connection if that fails. There is no fallback to plain
  text, which would send readers' passwords across your network unencrypted
  while everything appeared to work.
- **A certificate DocUp can verify**, with a valid chain and a matching name. A
  self-signed certificate must be in the application container's trust store:
  in `/usr/local/share/ca-certificates/`, followed by `update-ca-certificates`.
- **No referrals.** A referral asks DocUp to query a different server, which is
  the same risk the installation-only rule exists to prevent.

### Settings

| Setting | What it sets |
|---|---|
| `uri` | `ldaps://host:636` or `ldap://host:389`, with no path, query or fragment. |
| `bind_dn`, `bind_password` | The service account. DocUp encrypts the password, and no screen or API returns it. |
| `base_dn` | Where to search. DocUp does not check its form: your directory is the authority, and the probe shows whether it answers. |
| `user_filter` | A search filter with a `{username}` placeholder, such as `(&(objectClass=inetOrgPerson)(uid={username}))`. DocUp escapes the value it puts in the placeholder. |
| `subject_attribute` | The attribute that identifies a reader. The default is `uid`. |
| `groups_attribute` | The attribute that lists a reader's groups. The default is `memberOf`. |
| `display_attribute` | A name to show for the reader. The default is `cn`. |
| `provisioning` | `disabled`, `create_reader` or `create_reader_and_map_groups`. Only the last keeps groups in step. |
| `active_filter` | Optional. A filter a reader's entry must still match, such as `(!(userAccountControl:1.2.840.113556.1.4.803:=2))` for Active Directory. When it no longer matches, DocUp treats the account as gone and ends the reader's sessions. |

### A filter that matches two entries is refused

🛑 DocUp refuses a sign-in whose filter matches two entries, rather than
choosing one. Choosing the first would sign the reader in as whichever person
the directory happened to return.

If you see `ldap.subject_ambiguous`, two entries under your base DN share a value
of `subject_attribute`. Narrow the base DN, or fix the duplicate.

### How a reader signs in

DocUp shows the username and password page on the **dashboard** host, never on a
documentation host. A reader who asks for a private page is sent there, signs in,
and is sent back with a one-use code.

The page shows the installation's branding only, with no project or
organisation name or logo. A domain a tenant controls can therefore never show a
page that looks as if it collected the password.

### Every failure looks the same to the reader

🛑 A wrong password, an unknown username, a directory that is down, and a
blocked client all show the reader the same sentence. Anyone who can reach your
dashboard can reach this page, so a message that said "no such user" would let
them list your staff. The audit log has the real reason: search it for `ldap.`
actions.

DocUp limits attempts for each username and, more tightly, for each username and
address, and checks the limit **before** it asks the directory. Most directories
lock an account after a number of failed attempts, so without this limit anyone
on the internet could lock a named employee out of their real account.

One address may also fail only 20 times in 15 minutes across all usernames, so
it cannot try one common password against everyone in the directory. A person
who has signed in from that address before can still sign in. Every reader
sign-in page also allows 60 requests a minute from one address; change that
with `DOCUP_LIMIT_READER_SIGN_IN` or `docup:limits`.

### Groups

Set `provisioning` to `create_reader_and_map_groups`, then map each directory
group to a reader group with `docup:auth:map-group`, as
[OpenID Connect](oidc.md#group-mappings-follow-your-provider) shows. An LDAP
binding is installation-wide, so give each mapping `--organisation=<id>`, the
organisation whose members the group's readers become. The group
name is whatever your directory puts in `groups_attribute`. For `memberOf`, that is the group's **DN**, not its `cn`:

```text
Directory group:  cn=docs-readers,ou=groups,dc=example,dc=com
Reader group:     docs-readers
```

A mapping that names only the `cn` never matches. DocUp does no partial
matching, because a mistake you can see beats one DocUp quietly works round.

DocUp keeps groups in step at **every** sign-in, adding and removing them, and
between sign-ins too, because the service account can read a reader's entry
again without them. Once a reader's groups are one grant lifetime old, their
next request that needs a new grant re-reads their entry. So a reader removed
from a group in your directory loses that access within two grant lifetimes,
without signing in again.

🛑 If DocUp cannot read your directory, because it is down or the service
account's password changed, nothing is confirmed. Groups that have gone unconfirmed
for two grant lifetimes stop counting. The reader keeps only what a reader in no
group can see, until the directory answers or they sign in again. So the service
account must be able to read readers' `subject_attribute` and
`groups_attribute` for as long as they stay signed in, not only when they sign
in.

### One reader identity per person

One person in your directory is **one** reader in DocUp, across every project
the binding covers, identified by the binding and a digest of their subject. DocUp
never uses their email address to find or link them, and never stores it.

DocUp also keeps the reader's entry DN, so that it can read their entry again
between sign-ins. It seals the DN with `APP_KEY`, so a copy of the database
without the key does not show who reads what. Erasing the reader erases the DN.

### A leaver stops reading without signing in again

Whatever `provisioning` is set to, DocUp reads a signed-in reader's entry again
once it is one grant lifetime old. If the entry is gone, DocUp ends the reader's
sessions on their next request. An account that is disabled rather than deleted
still has an entry, so set `active_filter` for DocUp to tell it apart.

## Client certificates (`mtls`)

DocUp never sees your TLS connection. Your TLS proxy does, and `mtls` trusts what
the proxy reports. That is why it needs two headers, not one.

### The certificate header alone is not enough

🛑 nginx with `ssl_verify_client optional` sends the client's certificate **even
when checking it failed**. The issuer named inside a certificate is written by
whoever made the certificate, so a setup that checked only the certificate would
accept one an attacker made with your authority's name in it.

So DocUp also needs a **verdict header**, and does not activate a binding
without one. Configure both in nginx:

```nginx
ssl_verify_client optional;

proxy_set_header X-Client-Certificate $ssl_client_escaped_cert;
proxy_set_header X-Client-Verify      $ssl_client_verify;
```

`$ssl_client_verify` is `SUCCESS`, `FAILED:<reason>` or `NONE`. DocUp admits
only the success value.

### Settings

| Setting | What it sets |
|---|---|
| `DOCUP_CLIENT_CERTIFICATE_HEADER` | The certificate header, here `X-Client-Certificate`. |
| `DOCUP_CLIENT_CERTIFICATE_VERDICT_HEADER` | The verdict header, here `X-Client-Verify`. |
| `DOCUP_CLIENT_CERTIFICATE_FORMAT` | `escaped_pem` for nginx, or `der_base64` for Caddy and HAProxy. |
| `DOCUP_CLIENT_CERTIFICATE_VERDICT_SUCCESS` | The success value, `SUCCESS` unless your proxy says it differently. |

The binding then names an issuer DN, which attribute is the reader's identity,
and, if you want, a list of SHA-256 certificate fingerprints.

### What a refused reader gets

| Cause | What the reader gets |
|---|---|
| No certificate | The project's ordinary refusal: nothing was presented, so nothing was rejected. |
| No verdict, or not the success value | The same. |
| The issuer does not match | The same. |
| The fingerprint is not listed | The same. |
| The certificate has **expired** or is **not yet valid** | A sign-in prompt: a credential was presented and rejected. |
| The certificate cannot be read | The ordinary refusal, **not** a sign-in prompt. |

The last row matters. Your proxy sends its headers with every request. If an
unreadable certificate counted as a rejected credential, one typing mistake in
the proxy's setup would turn every private 404 page on the installation into a
`401`. And a `401` confirms the page exists.

## An identity from a trusted proxy (`header_trust`)

For a proxy that has already signed the reader in, and sends their identity in a
header. It is weaker than `mtls` by design: DocUp can only believe the name.

### The identity header alone proves nothing

🛑 A proxy that sets the identity header only for a signed-in reader passes a
signed-out reader's own header straight through. That is oauth2-proxy's default
behaviour, and a one-request bypass.

So DocUp also requires a shared secret. Your proxy sends it with every request,
and DocUp ignores the identity header unless the secret matches the binding's.

```caddyfile
reverse_proxy app:8080 {
    header_up X-Forwarded-User   {http.auth.user.id}
    header_up X-Docup-Assertion  "{env.DOCUP_ASSERTION_SECRET}"
}
```

In Caddy, `header_up X-Foo value` **replaces** whatever the reader sent under
that name, so a reader cannot add a copy of their own. Do not add
`header_up -X-Foo` lines as well: Caddy applies deletions after it sets headers,
so the header would be removed, and every reader refused. Other proxies differ.
Whatever you use, make sure it replaces both headers rather than adding to
them: DocUp refuses a request with two copies of either header rather than
choose between them.

`header_trust` never reports a rejected credential, for the same reason as an
unreadable certificate.

## SCIM, and how fast deprovisioning works

SCIM 2.0 is not in this release. What it would change is how fast a reader you
remove loses access, and DocUp already sets that bound:

<!-- BEGIN GENERATED: deprovisioning-latency -->

A deprovisioned reader stops being able to read within 10 minutes at enforcement Tier A — the grant they already hold, since their sessions are revoked at once and cannot mint another. At Tier C the bound is unstated, because Tier C is refused without an epoch feed. Were sessions left to expire instead of being revoked, it would be 24 hours.

<!-- END GENERATED: deprovisioning-latency -->

That paragraph is generated from DocUp's configuration, so it changes when the
grant lifetime does.

The bound leaves out the refresh session, on purpose: removing a reader revokes
their sessions, so they cannot get a new grant after the one they hold.

## Next steps

- [Connect an OpenID Connect provider](oidc.md): sign readers in today,
  through your directory's own sign-in service.
- [Sessions](sessions.md): how long a reader stays signed in.
- [Who can read your documentation](access.md): the rules that use these
  sign-in methods.
