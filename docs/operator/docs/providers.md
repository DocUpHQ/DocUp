# Private documentation without an identity provider

Keep documentation private without an identity provider: with a password, a
share link, a reader token or an IP allowlist. All four work on a new
installation, with no OpenID Connect, no SAML and no directory.

A small team that wants one private guide should not have to set up an
identity provider first. [Who can read your documentation](access.md)
explains how DocUp decides; this page covers what a reader presents.

## Sign-in methods

Each way a reader can prove who they are is a **binding**: one configured
sign-in method. Every binding has:

- **A scope**: the whole installation, one organisation, or one project. The
  dashboard and the command line create all three.
- **A type**, such as `password`, `shared_link`, `reader_token`,
  `ip_allowlist` or `oidc`.
- **A name**, which readers see when the binding breaks, so choose one they
  can quote to you.
- **A state**, from `draft` to `active`, as [Binding states](#binding-states)
  describes.
- **Whether it is shareable**: whether share links can be issued on it. The
  default is no.

A binding's secrets, such as a password's hash or a client secret, are
encrypted. No API, screen or command ever returns them, even redacted.

### When a project has more than one

A project uses the most specific binding **of each type**. If an installation
had a sign-in method of its own, it and a project's own password would both
apply, so the project would get both.

🛑 **Of each type, not overall.** If DocUp picked one most-specific binding, a
project that added its own password would switch off the installation's
identity provider for its documentation, without anyone deciding that. So a
project's binding only ever replaces another binding of its own type.

## Set up a sign-in method

### In the dashboard

1. Open the project in the dashboard, and select **Access**.
2. Under **Authentication bindings**, choose a **Type**: **OIDC**,
   **Share link**, **Reader token** or **Password**.
3. Enter a **Name**. For a share link or reader token, select
   **Shareable across the organisation** if other projects should use it.
4. For **Password**, enter the **Shared password** and type it again. It needs
   at least 10 characters, with a lower-case letter, an upper-case letter, a
   number and a symbol. DocUp keeps only its hash.
5. Select **Create binding**. The binding starts as `draft`, and the dashboard
   shows **Binding created. It starts as a draft: verify it before readers can
   use it.**
6. In the binding's row, select **verifying**, then **Probe**, then
   **Test login**. When both pass, select **active**.

### For a whole organisation or the installation

A binding for an organisation serves every project in it, and one for the
installation serves every organisation. They are set up the same way, on
their own pages:

- **For an organisation**: open the organisation and select **Sign-in
  methods**. You need to be an administrator of the organisation.
- **For the installation**: select **Sign-in methods** under
  **Installation**. You need the **security administrator** role, which is
  held apart from the installation owner's. LDAP, client certificates and a
  trusted header exist only here, and DocUp offers them only once
  `DOCUP_PERMITTED_AUTH_TYPES` names them, for example
  `DOCUP_PERMITTED_AUTH_TYPES=ldap,header_trust`.

Each page also maps your provider's groups to reader groups. On the
installation's page, choose the organisation each group is for: a reader in
the group becomes a member of that organisation and no other.

A project's **Access** page lists the organisation's and the installation's
bindings too, read-only, with a link to where each is changed.

To change a password binding's password, select **Change password** in its
row. Every reader who signed in with the old password is signed out.

### From the command line

`docup:auth:create` creates a binding in `draft`. It reads each secret named
with `--secret` from standard input, never from the command line. This creates
a password binding for the `handbook` project:

```bash
printf '%s' "$READER_PASSWORD" | docker compose exec -T app php artisan docup:auth:create handbook password "Handbook password" --secret=password
```

For a binding every project in an organisation uses, add `--scope=organisation`
and give the organisation's slug in place of the project. For one the whole
installation uses, add `--scope=installation` and write `installation` in place
of the project; [Directories and edge identity](directories.md) has an example.
Through the API, an organisation's own bindings are at
`/api/v3/organisation/bindings`, and need `organisation.update` to change.

Then move the binding to `active`, using the identifier the command printed:

```bash
docker compose exec app php artisan docup:auth:transition <binding-id> verifying
docker compose exec app php artisan docup:auth:probe <binding-id>
printf '%s' "$READER_PASSWORD" | docker compose exec -T app php artisan docup:auth:test-login <binding-id> --as=you@example.com --password
docker compose exec app php artisan docup:auth:transition <binding-id> active
```

## Binding states

A binding moves through five states:

```text
draft → verifying → active → degraded → disabled
```

A binding leaves `verifying` only when both of these have passed:

1. **A probe**, which checks that the sign-in method could work:
   `docup:auth:probe`, or **Probe** in the dashboard.
2. **A test login**, in which a person signs in through it: `docup:auth:test-login`,
   or **Test login** in the dashboard. [What you do](#complete-a-test-login)
   depends on the method.

A probe alone is not enough, and it cannot make a binding active by itself. A
sign-in method set up against the wrong directory passes every probe: only a
person signing in can show that it admits the right people.

Only `active` and `degraded` bindings count when DocUp chooses which one applies
to a project. A project's own binding takes the place of the organisation's or
the installation's **of the same type** once it is active, so you can set one up
beside a working one without locking anybody out.

A change to a binding takes effect at the next request. A new password, a
disabled binding or a deleted one ends the sign-ins it had made.

### Complete a test login

Start every one with `docup:auth:test-login <binding-id> --as=<your email>`, and
add what the method needs:

| Method | Add | What happens |
|---|---|---|
| `oidc`, `saml` | Nothing | DocUp prints your provider's address. Open it and sign in. |
| `password` | `--password` | DocUp checks the password you type. |
| `shared_link`, `reader_token` | `--credential` | DocUp checks a credential you have issued. |
| `ldap` | `--username=<name> --password` | DocUp signs that person in to the directory, and creates no reader. |
| `ip_allowlist` | `--address=<IP address>` | DocUp checks that the ranges let the address in. |
| `mtls`, `header_trust` | `--host=<documentation host>` | DocUp prints an address on that host. Open it with your certificate, or through your proxy. |
| `portal_session`, `public` | Nothing | It passes. There is nothing to present. |

The dashboard's **Test login** does the same for the methods it can test. An IP
allowlist is tested there with the address you are connected from.

A test login makes no reader and signs nobody in.

### A degraded binding refuses readers

DocUp probes every sign-in method in service every five minutes, by itself.
After five probes in a row fail, an `active` binding becomes `degraded`, so an
outage shows within half an hour. `docup:doctor`, and the dashboard's Health
page, then warn under **Sign-in methods** and name it. A degraded binding
answers readers with a `503` that names the binding, and:

- it does **not** fall back to another sign-in method;
- it does **not** fall back to public;
- it offers the reader no way round, such as "continue as guest";
- the page is never cached, so the outage ends when the binding recovers.

🛑 This is the behaviour operators most often expect to be different. Suppose a
project has a working IP allowlist and a broken password page. Falling back
would keep serving the office network, so a reader at home gets a `503` while a
reader in the office gets the documentation: a privacy setting nobody chose. A
broken sign-in method means DocUp cannot tell who the reader is, and the
honest answer is a `503`.

A passing probe moves a degraded binding back to `verifying`, not to
`active`. A sign-in method that failed five times and then answered once has
not been fixed.

To bring a degraded binding back, probe it, complete a test login, then move
it to `active`. The audit log records each state change.

A binding you move back to `verifying` from `disabled`, `degraded` or `active`
needs a new probe and a new test login before it can be `active` again. Its old
ones are cleared. So are they when you change its secrets: an active binding
stays active with the new secret, but if it is later disabled or degraded, it
comes back only through a new probe and test login.

## What a reader can present

### A password

One password, shared with everyone who should read the documentation. DocUp
hashes it with Argon2id, at or above the strength OWASP recommends
(`m=19456, t=2, p=1`), and `docup:doctor` checks the setting.

A reader enters it once, on a page the dashboard host serves, and gets a reader
session. The password is never stored in the browser and never put in an
address: a password added to a page's address opens nothing. A script reads
the documentation with a reader token instead. Each sign-in is a separate session, so a second reader does not sign
the first one out.

🛑 **Changing the password ends every session the old one opened.** You change
a shared password to shut somebody out, and a session that outlived the change
would let them stay.

A password grants whatever the policy rule that names its binding grants. It
has no scope of its own.

### A share link

A share link is a secret in an address, for sending documentation to someone
outside your organisation. A share link has:

- **An expiry date, which is required.** There is no "never expires".
- **An optional scope** of versions and paths, such as `/guide/` and not
  `/internal/`.
- **An optional password**, on top of the link.
- **An optional number of uses**, enforced so that a one-use link admits
  exactly one reader, even when two open it at once. A use is one opening of
  the link. The browser that opened it then reads every page and file the link
  covers, until it expires or you revoke it.
- **A rate limit**, for each link and each address.

A share link works only on a binding marked shareable, so a binding nobody
considered in those terms cannot gain a new kind of credential by default.

To issue one in the dashboard, open the project's **Access** page. Under
**Share links and reader tokens**, choose the **Binding**, the **Kind**, a
**Label**, an **Expires** date and, if you want them, **Maximum uses** and a
**Password (optional)**, then select **Issue**. Copy the link straight away:
DocUp shows it once. From the command line, use `docup:share-links:issue`:

```bash
docker compose exec app php artisan docup:share-links:issue handbook <binding-id> "Contractor access" --expires="+14 days" --path=/guide/
```

#### The secret moves from the address into a cookie

A reader who opens `https://docs.example.com/en/v1/?docup_share=…` is
redirected to the same address without the secret, which is moved into a
cookie. Any query of their own, such as `?highlight=…`, is kept. The response is
never cached, sends no referrer, and the secret is removed from the logs.

DocUp does this even when the secret is invalid, because the aim is to get it
out of the address. It then sets no cookie.

Signing out, with `POST /_/auth/logout`, clears that cookie with the rest, so a
share link does not outlast a sign-out on a shared computer. Opening the link
again sets it again.

#### An expired link gives a 404 page

A share link that does not work, because it expired, was revoked, was used up
or never existed, gets the project's ordinary refusal, with no sign-in prompt.

🛑 A dead link that answered "sign in here" would tell whoever holds it that the
page is real and protected. An expired link is your revocation taking effect,
so its holder is someone you decided should not have access.

A live link with a password gets a sign-in prompt until its password is typed,
so that the password page can be shown. The difference is proof of the link.

#### A link with a password asks for it once

The reader opens the link, selects **Sign in** on the page that asks for it, and
types the password on the link's own password page. DocUp checks it once, with
the link's limit on attempts, and records in the link's cookie that this browser
typed it. That record works for this one link only, in this browser. The reader
then reads every page and file the link covers. Revoking the link, or its
expiry, ends it as it ends any link. The password is never put in an address.

### A reader token

`Authorization: Bearer <token>`, for a CI job, a link checker or a script. A
reader token has a version and path scope, like a share link. It is sent with
every request, which DocUp does not count, so DocUp refuses a maximum number of
uses for it: limit it with an expiry date, or revoke it. The one exception is a
token for AI agents, where each request is counted and a maximum holds. It
creates **no session**: a CI job has nowhere to keep a cookie.

Issue one as you would a share link: choose **Reader token** as the **Kind** in
the dashboard, or add `--reader-token` to `docup:share-links:issue`.

🛑 DocUp accepts the `Bearer` form only. Read the Docs' `Authorization: Token
<T>` form, and a token sent as a Basic username, are **not** supported. A
parser that accepts several forms is one whose form an attacker can choose.
Anything other than exactly one `Bearer` token counts as no token at all.

### An IP allowlist

A list of address ranges, IPv4 and IPv6, in CIDR form. The dashboard cannot
create one, so use the command line. This lets in one network for the
`handbook` project:

```bash
docker compose exec app php artisan docup:auth:create handbook ip_allowlist "Office network" \
    --config='ranges=["203.0.113.0/24"]'
```

`ranges` is a JSON list, even for one range. Then probe it, test it and make it
`active`, as [From the command line](#from-the-command-line) shows. The test
login takes an address that the list should let in:

```bash
docker compose exec app php artisan docup:auth:test-login <binding-id> --as=you@example.com --address=203.0.113.9
```

🛑 If a proxy or tunnel stands in front of DocUp, set
[`DOCUP_TRUSTED_PROXIES`](configuration.md) first. Without it, every reader
appears to come from the proxy's address.

🛑 **An allowlist is a gate, never an identity.** It narrows where a reader can
be, and says nothing about who they are, so a reader who passes it is still
the public. DocUp refuses a rule that rests on an allowlist alone, unless the
project has explicitly allowed access by network alone, which is marked as weak
and recorded in the audit log.

Watch for the rule that reads "from the office **or** signed in". It reads as
an extra condition, and means "from the office".

An IPv6 address never matches an IPv4 range, and the other way round, including
the IPv4-mapped form `::ffff:10.0.0.1`. An allowlist written in IPv4 cannot be
met from IPv6.

## A credential narrows, never widens

Two limits apply to every credential, and both must allow the request:

1. **The rule's**: the versions and paths the policy rule admits.
2. **The credential's**: the versions and paths this link or token carries.

A link issued for `/guide/`, under a rule that admits every path, is still
refused on `/internal/`. A credential can only narrow what a rule already
allows.

🛑 A rule can also name a particular binding. A reader who holds both a share
link and a session is judged on the credential that met the rule, not on the
strongest one they hold.

## See what is configured

```bash
docker compose exec app php artisan docup:auth:list
```

`docup:auth:list` shows every binding, with its scope, type and state, whether
its probe passed, and whether someone has completed a test login. Add
`--project` with a project's slug to see the bindings that apply to that
project, including the installation's and the organisation's.

It also shows two warnings. A project's **Access** page shows both for that
project, and `docup:auth:list` shows them for the whole installation:

- **A degraded binding**, which is answering readers with a `503` right now.
- **A reader policy with no rules**, which refuses every reader.

`--check` exits with an error when either is true, so you can use it from
monitoring:

```bash
docker compose exec app php artisan docup:auth:list --check
```

## Delete a sign-in method

DocUp does not delete a binding that a policy rule names. The refusal names
each rule, as the project and the rule's position: remove or change those rules
first. To take a binding out of service and keep the rule, move it to
`disabled`. Readers it signed in are refused from their next request, without
DocUp reporting an outage.

A binding that readers have used has their records attached: their sign-ins and
any share links or reader tokens issued on it. DocUp refuses to delete it while
it is in service. Move it to `disabled` first, then delete it. That removes its
readers' records, their sessions and its credentials together. The audit log
keeps when each credential was issued and revoked.

DocUp also refuses to delete an OIDC or SAML binding while a reader's sign-in
through it is in progress. The refusal says how many. Try again after ten
minutes, when the attempt has expired, or move the binding to `disabled`
first, which stops the attempt.

The scheduled `docup:readers:maintain` job removes expired credentials 30 days
after they expire. Until then, you can still answer "who had access to this,
and when did it end?": the audit log records when a credential was issued and
revoked, but not its scope.

## Next steps

- [Who can read your documentation](access.md): write the policy rules that
  name these sign-in methods.
- [Connect an OpenID Connect provider](oidc.md): sign readers in with your
  organisation's accounts.
- [Check your access rules](assurance.md): test a rule as a particular reader
  before you rely on it.
