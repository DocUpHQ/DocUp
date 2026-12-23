# Connect a SAML provider

Let readers sign in to private documentation through a SAML 2.0 identity
provider, for directories that speak SAML and not OpenID Connect. For OpenID
Connect, see [Connect an OpenID Connect provider](oidc.md).

DocUp is a SAML service provider in strict mode, and there is no permissive
mode. Most well-known SAML attacks worked because a service provider could be
configured to accept them, so this page says what strict mode costs you as well
as what it protects.

## Before you begin

🛑 Read [What DocUp does not support](#what-docup-does-not-support) first. Two
of its limits mean DocUp cannot work with some providers at all.

Collect these from your provider:

| From your provider | DocUp setting |
|---|---|
| The provider's entity ID | `idp_entity_id` |
| The single sign-on URL, for the HTTP-Redirect binding | `sso_url` |
| The signing certificate | `certificate` |

And register these two values at your provider, with your dashboard's hostname:

| Register at your provider | Value |
|---|---|
| The assertion consumer service (ACS) URL | `https://<your dashboard host>/_/auth/saml/acs` |
| The service provider's entity ID | `https://<your dashboard host>/saml/metadata` |

🛑 **Register one ACS URL, whatever custom domains your projects use.** The
provider never learns which domain a reader started from: DocUp keeps that
itself and reads it back from its own database. This was tested with Keycloak
26.0.8, which issued assertions for readers arriving from two custom domains
against one registered ACS URL, and refused an ACS URL that was not on its list.

### Set up the client at your provider

Set the client up with these values:

- The ACS URL and the entity ID from the table above.
- The HTTP-POST binding for the response.
- The `persistent` NameID format, as [NameID must be
  persistent](#nameid-must-be-persistent) explains.
- **Signatures on both the response and the assertion.**
- No signed requests, and no encryption.

### The certificate

Paste the certificate however your provider gives it to you: with its
`-----BEGIN CERTIFICATE-----` lines, or as a bare base64 block. Keycloak shows a
bare block, and Okta offers a `.pem` file. DocUp adds the lines when they are
missing.

DocUp checks the certificate when you save it, so a paste that lost a character
fails while your provider's console is still open.

## Connect a provider

The dashboard cannot create a SAML binding, so use the command line. This
creates one for the `handbook` project, reading the certificate from
`idp.pem`:

```bash
docker compose exec app php artisan docup:auth:create handbook saml "Engineering sign-in" \
    --config=idp_entity_id=https://idp.example.com/realms/engineering \
    --config=sso_url=https://idp.example.com/realms/engineering/protocol/saml \
    --config=certificate="$(sed '/-----/d' idp.pem | tr -d '\n')" \
    --config=provisioning=create_reader
```

The binding starts as `draft`. The command prints its ID. Then:

1. Move it to `verifying`:

    ```bash
    docker compose exec app php artisan docup:auth:transition <binding-id> verifying
    ```

2. Probe it, and compare the ACS URL and entity ID it prints with what you
   registered:

    ```bash
    docker compose exec app php artisan docup:auth:probe <binding-id>
    ```

3. Start a test login, and open the address it prints. Sign in there yourself:

    ```bash
    docker compose exec app php artisan docup:auth:test-login <binding-id> --as=you@example.com
    ```

4. Move it to `active`:

    ```bash
    docker compose exec app php artisan docup:auth:transition <binding-id> active
    ```

    DocUp refuses this until the test login has passed.

Neither the probe nor the test login is enough alone. A provider set up against
the wrong directory passes every probe.

### What the probe checks

🛑 **The SAML probe makes no request to your provider**, because there is
nothing to fetch: what DocUp trusts is the certificate you pasted, not a
document at an address. The probe checks that the certificate can be read, that
DocUp can verify signatures with its key type, and **how long it has left**. A
certificate that expires next week is the most common way a working SAML setup
stops working, and the probe is the only thing placed to notice before a reader
does. It also prints the ACS URL and entity ID, so you can compare them with
what you registered.

## Readers and groups

Groups and provisioning work exactly as for OpenID Connect, because they are the
same code. That means the three provisioning modes, and groups that are **added
and removed** at each sign-in. A removal takes effect on the reader's next
request, and a project's binding gives no dashboard roles. [Connect an OpenID Connect
provider](oidc.md#readers-and-groups) describes them.

SAML sends attributes rather than claims, so its settings have their own names:

| Setting | What it sets | Default |
|---|---|---|
| `groups_attribute` | The attribute `Name` your provider puts group names in | `groups` |
| `provisioning` | `disabled`, `create_reader` or `create_reader_and_map_groups` | `disabled` |

Keycloak sends `groups`. ADFS sends a claim URI, such as
`http://schemas.xmlsoap.org/claims/Group`, which DocUp accepts as a `Name`.

A SAML attribute is always a list. DocUp turns an attribute with one value into
a single value, and keeps one with several as a list, so a display name arrives
as text and a group list arrives as a list, with nothing to configure.

### NameID must be persistent

DocUp asks for `urn:oasis:names:tc:SAML:2.0:nameid-format:persistent`, so set
your provider to send it. DocUp refuses any other format, and a `NameID` with no
format, with `saml.name_id_format_refused`: the test login shows it before any
reader meets it.

🛑 Do not use `transient`, which is a different value at every sign-in: the
reader would be someone new each time, and their groups would never build up.
And do not use `emailAddress`. DocUp identifies readers by their `NameID`, never
by email address, because a project administrator controls their own directory:
matching by email would let them claim any address they liked.

## What DocUp always checks

None of these checks is a setting. The code that runs them takes no options at
all, and a test fails DocUp's own build if one gains an option such as
`$allowUnsigned`.

| Check | What it stops |
|---|---|
| **A signature on the response *and* the assertion** | A signed envelope carrying an assertion someone else wrote |
| **The signed element is the element DocUp reads** | Signature wrapping: a valid signature pointed at a decoy |
| **Allowed algorithms only**: RSA-SHA256, RSA-SHA384, RSA-SHA512, and ECDSA-SHA256, SHA384 and SHA512 on P-256, P-384 and P-521 | SHA-1 digests, and HMAC "signatures" with a shared key |
| **An `<Issuer>` on both elements** | Another tenant of a multi-tenant provider |
| **The exact `Destination`** | A response captured at another service provider and replayed here |
| **The exact `Audience`** | An assertion made for another service provider |
| **`InResponseTo` matches a request DocUp sent** | An assertion DocUp never asked for |
| **Each assertion is used once** | A captured assertion used twice while it is still valid |
| **`NotBefore` and `NotOnOrAfter`, with 120 seconds of clock difference allowed** | An assertion used outside its time window |
| **No DTD and no entity declaration, ever** | XXE, and entity-expansion attacks such as "billion laughs" |
| **No comment inside a value DocUp reads** | CVE-2017-11427, where the signed value and the read value differ |
| **Exactly one `<Assertion>`** | An ambiguity an attacker could resolve |

### Why "is this document signed?" is the wrong question

A signature-wrapping attack keeps your provider's real signature, which checks
perfectly, and adds a second assertion that the signature does not cover. A
service provider that asks a library "is this signed?" gets "yes", then reads
its claims from the wrong element.

So DocUp finds the signed element by its identity, and compares it with the
element it is about to trust. The two forms of the attack get two different
refusals: hiding the real assertion leaves the read element unsigned
(`saml.signature_missing`), and redirecting the signature's reference leaves it
signed and wrong (`saml.signature_wrapped`).

### No parser ever sees an entity

DocUp scans the bytes for a DTD, an entity declaration or an entity reference
**before any XML parser exists**. A payload that declares an entity is refused
before anything has been asked to read it. That is a stronger guarantee than
any parser setting.

## What DocUp does not support

- **Signed requests.** DocUp does not sign its `<AuthnRequest>`. If your
  provider requires signed requests, it refuses DocUp's, and there is no key to
  configure.
- **Encrypted assertions.** DocUp refuses `<EncryptedAssertion>`, because an
  encrypted assertion with no signature DocUp can check first could be made by
  anyone with the service provider's public key. Turn encryption off for this
  client: the exchange is already over TLS.
- **Sign-in started at the provider.** A response DocUp did not ask for has no
  `InResponseTo` to match, so readers start at your documentation, not at your
  provider's application portal.
- **The HTTP-Artifact binding.** It needs a second, back-channel connection to
  your provider, for no benefit.
- **Single logout.** Signing out of DocUp ends the DocUp session only.

## When a sign-in fails

🛑 **The reader is told nothing.** A failed sign-in gets the project's ordinary
refusal, with no detail about your setup. The reason goes to the audit log,
where you can see it and a stranger cannot. Nothing your provider wrote reaches
the log either, because a status message, an attribute and a `NameID` are all
text someone else controls.

Each kind of failure has its own audit action, so a mistake in your setup and an
attack do not look alike:

| Audit action | What it usually means |
|---|---|
| `saml.signature_missing.refused` | Signing not enabled on both elements — or a stripped signature |
| `saml.signature_wrapped.refused` | 🛑 Somebody is attacking you. Not a configuration error |
| `saml.signature_invalid.refused` | The wrong certificate, a rotation you have not applied, or tampering |
| `saml.issuer_mismatch.refused` | `idp_entity_id` and your provider disagree |
| `saml.audience_mismatch.refused` | The SP entity ID registered at your provider is not DocUp's |
| `saml.destination_mismatch.refused` | The registered ACS URL is not DocUp's |
| `saml.in_response_to_unknown.refused` | IdP-initiated sign-on, or a response for a login DocUp did not start |
| `saml.conditions_expired.refused` | Clock skew beyond 120 s, or a reader who took too long |
| `saml.assertion_replayed.refused` | A browser re-POSTed — or a captured assertion is being reused |
| `saml.relay_state_unknown.refused` | Never recorded. A POST naming no login DocUp started gets a 404 and no event, so anyone posting made-up values cannot fill your audit log |
| `saml.relay_state_expired.refused` | The back button, a retry, or a replay |
| `saml.entity_declaration_refused.refused` | 🛑 An XXE payload. Not a configuration error |
| `saml.comment_in_value_refused.refused` | 🛑 A comment-truncation payload. Not a configuration error |
| `saml.encrypted_without_signature.refused` | Encryption is on for this client; turn it off |
| `saml.algorithm_not_allowed.refused` | Your provider signs with SHA-1, or with an HMAC |
| `saml.provisioning_disabled.refused` | Somebody signed in who has no reader identity |
| `saml.subject_confirmation_invalid.refused` | No bearer `SubjectConfirmation`, one answering a different request, or a `Recipient` that is missing or is not DocUp's ACS URL |
| `saml.subject_missing.refused` | Your provider sent no `NameID`, so there is nothing to key the reader on |
| `saml.name_id_format_refused.refused` | Your provider sent a `NameID` that is not `persistent`: an email address, a `transient` value, or one with no format. Set it to send the persistent NameID |
| `saml.status_not_success.refused` | Your provider refused the sign-in itself, and said so in the response |
| `saml.assertion_count_wrong.refused` | A response with no assertion, or with more than one |
| `saml.response_malformed.refused` | An empty POST, or something that is not a SAML `Response` |
| `saml.response_too_large.refused` | A response over the size DocUp will parse — a misconfigured provider, or a payload |
| `saml.config_invalid.refused` | This binding is missing its certificate or entity ID; fix the binding |

To find them in the audit log:

```bash
docker compose exec -T app php artisan docup:audit:export | grep '"action":"saml\.'
```

🛑 Three of those actions are never caused by a correctly configured provider:
`signature_wrapped`, `entity_declaration_refused` and `comment_in_value_refused`.
Each means someone sent DocUp an attack, so find out where it came from. DocUp
records the address it came from for those three and for `assertion_replayed`,
in the security event log, linked to the audit event; see
[Monitoring](monitoring.md). It keeps sixty of one kind from one address an hour.

A refusal's detail, such as which part of the response failed, is in the
application log at info, with the audit event's id.

If the binding has become `degraded`, which for SAML means its certificate
expired or can no longer be read, readers get a `503` that names it. DocUp does
**not** fall back to another sign-in method or to public. [Private documentation
without an identity provider](providers.md#a-degraded-binding-refuses-readers)
explains why, and how to bring it back.

## Providers it has been tested with

🛑 **Keycloak 26.0.8, and no other.** Okta, Microsoft Entra ID and ADFS are the
three an enterprise is most likely to use, and none has been tested: they need
tenant accounts and a Windows server.

The risk is low, but not zero. SAML's own specification requires the strict ACS
checking DocUp relies on, so a provider that follows it behaves as Keycloak did.
That is an argument from the specification, not a measurement. If your provider
behaves differently, please report it.

## Next steps

- [Who can read your documentation](access.md#add-a-rule): write the rule that
  admits readers who sign in this way.
- [Directories and edge identity](directories.md): LDAP, client certificates,
  and sign-in handled by a proxy in front of DocUp.
- [Sessions](sessions.md): how long a reader stays signed in.
