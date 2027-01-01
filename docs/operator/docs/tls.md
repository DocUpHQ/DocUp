# Domains and certificates

Serve a project on its own domain, and give every domain a certificate. This
page covers adding a custom domain, the three ways to provide certificates,
and how to check them.

Every host that serves documentation needs a certificate, and there is no
setting that turns TLS off. Signing a reader in sets a cookie on a second
domain, and a cookie sent across domains in clear text protects nothing.

## Before you begin

Two things are yours to set up before any project can be served:

- **A wildcard DNS record** under the documentation apex, such as
  `*.docs.example.net`, pointing at this installation. Without it, no
  project's own address resolves, whatever its certificate.
  [Install DocUp](installing.md#the-dns-wildcard) shows how `docup:doctor`
  checks it.
- **The installation's own certificates**, for the dashboard, the
  documentation apex and the names below it. DocUp does not obtain these,
  because a wildcard needs a credential that can change your DNS.
  [The next section](#the-installations-own-certificates) shows how to get one
  and import it.

DocUp obtains certificates for custom domains itself, as
[the three ways to provide certificates](#provide-certificates) describe.

## The installation's own certificates

These names belong to the installation rather than to a project:

| Name | From |
|---|---|
| `docs-admin.example.com` | `DOCUP_APP_HOST` |
| `docs.example.net` and `*.docs.example.net` | `DOCUP_DOCS_APEX` |
| `assets.docs.example.net` | `DOCUP_ASSET_HOST`. The wildcard covers it when it is directly below the apex |
| `previews.example.org` and `*.previews.example.org` | `DOCUP_PREVIEW_APEX`, if you set it |

If a proxy, load balancer or tunnel in front of DocUp provides HTTPS, give it
the certificates, and follow
[A proxy, load balancer or tunnel in front](#a-proxy-load-balancer-or-tunnel-in-front)
instead. Otherwise DocUp serves them itself, once you import them.

### Get a certificate

One certificate can cover every name. A public certificate authority issues a
wildcard only after a **DNS challenge**: you prove you control the domain by
adding a `TXT` record. `certbot` asks for each record in turn:

```bash
sudo certbot certonly --manual --preferred-challenges dns \
    -d docs-admin.example.com -d docs.example.net -d '*.docs.example.net'
```

`certbot` also has plug-ins that add the records for you at the larger DNS
providers. Use one if you can, because then `certbot renew` works without you.

### Import it

Copy the certificate and its key into the container, import them under each
name, then remove the copies. Run this from the DocUp directory, with your own
names in the list:

```bash
sudo cat /etc/letsencrypt/live/docs-admin.example.com/fullchain.pem | docker compose exec -T app sh -c 'umask 077; cat > /run/docup/import-chain.pem'
sudo cat /etc/letsencrypt/live/docs-admin.example.com/privkey.pem | docker compose exec -T app sh -c 'umask 077; cat > /run/docup/import-key.pem'
for name in docs-admin.example.com docs.example.net '*.docs.example.net'; do
  docker compose exec -T app php artisan docup:tls:certificate "$name" --source=upload --chain=/run/docup/import-chain.pem --key=/run/docup/import-key.pem </dev/null
done
docker compose exec -T app rm /run/docup/import-chain.pem /run/docup/import-key.pem
```

For each name, DocUp prints that it `now serves the uploaded certificate`, and
the date it is valid until. It takes effect at the next connection: nothing
needs restarting. The key is stored encrypted, in the database. `/run/docup` is
held in memory, so the copies are never written to the container's disk.

🛑 Run the import again each time you renew. Your certificate tool renews the
files on the host, and DocUp serves the copy you imported. DocUp emails the
installation's owners
[before the certificate expires](#when-the-wildcard-certificate-is-about-to-expire).

## Add a custom domain to a project

A **custom domain** is a hostname you control, such as `docs.example.com`,
that serves a project in addition to the address DocUp gives it. You need to
be able to add a DNS record for it, and to manage your organisation's domains.

1. Open the project in the dashboard, and select **Domains**.
2. Under **Add a domain**, enter the **Domain**, such as `docs.example.com`,
   then select **Add domain**. The domain appears as **Waiting for DNS**.
3. In the domain's row, select **DNS records**. Add the record DocUp shows at
   your DNS provider.
4. Select **Check DNS now**.

When DocUp finds the record, the domain's state changes to **Live**, and the
dashboard shows **docs.example.com is proved and live.** A DNS change can take
from a few minutes to a day or two to reach every DNS server, so if the check
fails, wait and check again.

If you cannot add the record DocUp asks for, the **DNS records** window also
shows a record that proves the domain is yours in its place. You then point
the domain at this installation yourself.

The organisation's own **Domains** page, in the sidebar, lists every domain
the organisation holds and which projects each one serves.

### Domain states

| State | What it means | What to do |
|---|---|---|
| **Waiting for DNS** | DocUp has not found the domain's DNS record, so nothing is served there. | Add the record, then select **Check DNS now**. |
| **Proved** | DocUp found the record, so the domain is proved to be yours. | Nothing. |
| **Live** | The domain is proved, and the project is served there. | Nothing. Keep the record in place. |
| **DNS check failing** | DocUp checks every live domain each day, and the last checks could not find the record. The domain keeps working for seven days from the first failed check. | Put the record back, then select **Check DNS now**. |
| **Suspended** | The record was missing for more than seven days, so DocUp stopped serving there. | Put the record back, then select **Check DNS now**. |

An organisation that proved a whole parent domain, such as `example.com`,
through the API binds hosts beneath it without a record for each. DocUp checks
that parent's `_docup-challenge` record every day too. If it is missing for more
than seven days, DocUp withdraws the claim: each domain beneath it must then
be proved by its own record, and another organisation may claim the parent.

DocUp refuses a parent domain inside or around one another organisation has
proved, as `domain.parent_claimed`. With `example.com` proved by one
organisation, another cannot claim `eng.example.com`, and the other way
round. Two such claims would each block the other's hostnames for good.

### Hostnames DocUp refuses

DocUp refuses a hostname that an address bar would show as a different name,
as `domain.host_confusable`:

- **Mixed scripts in one label**, such as `dоcs.example.com` with a Cyrillic
  `о`.
- **A label that reads as ASCII.** `аррӏе.com` is entirely Cyrillic, yet reads
  as `apple`. DocUp refuses a label when every non-ASCII character in it looks
  like an ASCII letter or digit, as Unicode's confusables data (UTS 39) defines
  them.

- **A character that draws nothing**, such as a zero-width joiner, anywhere
  in a label.

A label with even one character that has no ASCII look-alike is accepted, so
Russian, Greek, German, Korean, Hebrew and Japanese names work as they should.
Japanese may mix kanji, hiragana and katakana in one label. The `xn--`
spelling of a name gets the same answer as the name itself.

### Keep browsers on HTTPS

HSTS tells a browser to use only HTTPS for a domain. It is off by default,
because the hostname may serve other applications of yours too. To turn it on
for a domain you own whole:

```bash
docker compose exec app php artisan docup:domains:hsts docs.example.com --max-age=31536000
```

Add `--include-subdomains` to cover every hostname beneath it, and `--preload`
as well to ask browsers to preload it. DocUp refuses `--include-subdomains`
when the hostname is shared with another project, or when another organisation
has a hostname beneath it, and never sends it on a hostname that becomes
shared later. `--off` turns HSTS off.

### Add response headers to a domain

You can add security headers, such as a Content-Security-Policy or a
Referrer-Policy, to every documentation page a domain serves. Set them with
the API, with a token that has the `organisation.domain.manage` capability:

```bash
HEADER=referrer-policy
curl -X PUT https://docs-admin.example.com/api/v3/domains/$DOMAIN/header-policies/$HEADER \
  -H "Authorization: Bearer $DOCUP_TOKEN" -H 'Content-Type: application/json' \
  -d '{"value": "strict-origin-when-cross-origin"}'
```

`GET .../header-policies` lists the domain's headers and the names you may
set: Content-Security-Policy and its report-only form, the three
Cross-Origin policies, Permissions-Policy, Referrer-Policy, Report-To,
X-DNS-Prefetch-Control, X-Frame-Options and X-Permitted-Cross-Domain-Policies.
DocUp refuses any other name. Send `"enabled": false` to keep a header without
sending it, and `DELETE` to remove it. A change reaches readers at their next
request.

🛑 **A header you set can make a page stricter, never looser.** DocUp already
sends a Content-Security-Policy on every page, and keeps it. Yours is sent
beside it, and browsers apply both, so you can tighten DocUp's policy but not
relax it. A header DocUp sets for itself is never replaced. DocUp refuses a
Content-Security-Policy with `sandbox`, because it would sign out every reader
of private documentation.

### Remove or give up a domain

To stop serving a project at a domain, select **Remove** in the domain's row
on the project's **Domains** page. The domain stays with your organisation.

To give a domain up entirely, select **Give up** on the organisation's
**Domains** page. Every project served there stops being served there. For 90
days, only your organisation can take the domain back, so nobody else can take
over the readers' links.

## Provide certificates

What you set up depends on who holds the certificate's private key. Most
installations use the first way, which needs no setup.

### 1. The edge obtains them on demand (the default)

When a reader connects to a custom domain the edge has no certificate for, the
edge asks DocUp two questions before it asks a certificate authority:

| Endpoint | Question |
|---|---|
| `DOCUP_TLS_PERMISSION_ENDPOINT` | Can this hostname have a certificate at all? |
| `DOCUP_TLS_CERTIFICATE_ENDPOINT` | Does DocUp already hold one for it? |

DocUp says no for any hostname that is not a verified domain of a live
project. That stops a stranger from pointing their own domain at your
installation and spending your certificate budget.

Each yes counts against the certificate budget for that registrable domain,
once a week per hostname, so retries do not count again. When a hostname
still has no certificate after a yes, `docup:tls:probe` stops the edge from
asking for it again for a while, and tells the organisation's owners. A
certificate that works resets that wait.

The permission check fails closed: an unreadable hostname, a DNS server that
does not answer, or a broken cache all mean no. If you see refusals you did
not expect, look for a broken dependency before you look for a policy mistake.
DocUp checks the cheapest things first, so a made-up hostname is refused
before any database read or DNS lookup.

!!! warning "Two settings that stop certificates from being issued"

    🛑 **Both endpoints must be `http` on the loopback, not `https` on a
    hostname you serve.** Otherwise the edge cannot reach the endpoint without
    a certificate, and cannot get a certificate without the endpoint: a
    deadlock that no restart fixes. DocUp refuses to boot with that setting,
    rather than fail at the first connection with nothing logged.

    🛑 **Keep port 80 published.** A certificate authority checks a new
    hostname with an `http-01` challenge on port 80. With port 80 closed, every
    new certificate fails at the authority, with nothing logged on this side.
    The installation looks healthy, and new domains never work.

```dotenv
DOCUP_HTTP_PORT=80
DOCUP_HTTPS_PORT=443
```

The edge asks Let's Encrypt. To use another ACME certificate authority, such
as an internal one on an air-gapped or corporate network (step-ca, Vault,
ADCS), set its directory URL, then run `docker compose up -d`:

```dotenv
DOCUP_EDGE_ACME_DIRECTORY=https://ca.internal.example/acme/acme/directory
```

If that host is on a private address, name it in
`deploy/internal-destinations.conf` too.

### 2. DocUp holds the ACME account

Set an ACME directory, and DocUp obtains and renews certificates itself. It
seals the account key with `APP_KEY`. Use this for an internal certificate
authority, such as `step-ca` or Vault, or an installation with no internet
access.

```dotenv
DOCUP_ACME_DIRECTORY=https://acme-v02.api.letsencrypt.org/directory
DOCUP_ACME_CONTACT=ops@example.com
DOCUP_ACME_KIND=public
```

Then create the account:

```bash
docker compose exec app php artisan docup:tls:account
```

DocUp never creates an account by itself. An ACME account means agreeing to a
certificate authority's terms, and a rate budget that is yours to spend, so
the decision is yours.

Request each certificate once with `docup:tls:certificate`. After that, the
scheduler renews it: `docup:tls:renew` runs every day and renews each
certificate DocUp obtained this way once two thirds of its life has passed.
A renewal counts against the same budget as a first request, and a failed
renewal tells the organisation's owners. To see what is due without renewing
anything:

```bash
docker compose exec app php artisan docup:tls:renew --dry-run
```

#### The rate budget

DocUp paces new certificates for each registered domain: 50 permits, with one
more every 202 minutes, and a warning below 10. The figures follow the public
certificate authorities' rate limits. The pacing stops a large migration from
using up the budget that **renewals** need. Without it, a working installation
goes offline one certificate at a time.

DocUp groups hostnames by their last two labels, because it does not bundle
the Public Suffix List: a stale copy would make a wrong rate limiter. That
groups too much for a suffix like `co.uk`, so DocUp holds back earlier than the
authority would, which is the safe direction. To get the authority's own
grouping, name the suffixes you serve under:

```dotenv
DOCUP_PUBLIC_SUFFIXES=co.uk,com.au
```

After repeated failures for one hostname, DocUp backs off from it. Leave it
backed off. The danger here is never a slow certificate. It is a retry loop
that uses up a week's budget in an afternoon, and takes every other domain
under the same registered domain down with it. [Incident
runbooks](incidents.md#certificates-have-stopped-issuing) says what to do when
certificates have stopped.

### 3. You bring the certificate

Import a certificate for a custom domain, and DocUp serves it from the
database like one it obtained. [Import it](#import-it) shows how to copy the
two files into the container first:

```bash
docker compose exec app php artisan docup:tls:certificate docs.example.com --source=upload --chain=/run/docup/import-chain.pem --key=/run/docup/import-key.pem
```

The chain and the key can be one file. DocUp stores only the certificates from
the chain file, and the key sealed. The command prints the certificate's
SHA-256 fingerprint, the same value `openssl x509 -noout -fingerprint -sha256`
shows, in lower case without colons. An import works while ACME is failing for
the host, and a failed import does not hold up ACME. When the domain is
removed, its certificate goes out of service with it, and DocUp hands the edge
a certificate only for a host it serves.

Or end TLS in front of DocUp, at your own proxy, load balancer or tunnel. The
certificate is then your proxy's job, and DocUp's certificate path is never
used. The trusted-proxy settings then decide every reader's address, as the
next section describes.

#### A proxy, load balancer or tunnel in front

Your proxy holds the certificates and sends plain HTTP to the `app`
container's port 80. Three settings make that work:

1. Set `DOCUP_TRUSTED_PROXIES` to the proxy's address or network, as CIDR.
   DocUp refuses `*` and `private` at boot.
2. Have the proxy send `X-Forwarded-Proto: https`, and the reader's address
   in `X-Forwarded-For`. Cloudflare's tunnel does both.
3. Keep the `Host` header the reader sent. DocUp picks the project from it,
   and never from `X-Forwarded-Host`.

DocUp serves a plain-HTTP request that carries `X-Forwarded-Proto` only when
it comes from a trusted address that says the reader used HTTPS. A request
from anywhere else is redirected to HTTPS, whatever the header says.

Send the containment self-test the same way, through the proxy. Otherwise it
connects to the `app` container directly, is redirected to HTTPS, and fails
on every start, because a redirect proves nothing about private pages. Set
the edge to nothing in `.env`, so the self-test looks the documentation host
up in DNS and reaches your proxy:

```dotenv
DOCUP_CONTAINMENT_EDGE=
```

If every page redirects to itself, the proxy's address is not in
`DOCUP_TRUSTED_PROXIES`.

If it also asks people to sign in, as Cloudflare Access does, it stops programs
too. That includes the API and [AI agents](agents.md#behind-a-proxy-or-a-tunnel).

#### One custom domain's HTTPS ends in front of DocUp

A custom domain can end its HTTPS at a load balancer or CDN of its own while
the rest of the installation keeps DocUp's certificates. Tell DocUp, so that
it stops asking for a certificate for that hostname:

```bash
docker compose exec app php artisan docup:domains:tls-mode docs.example.org passthrough
```

🛑 **Only for a hostname where every page is public.** A device in front of
DocUp may cache a page, and then serve the first reader's page to the next
reader without asking DocUp. So DocUp refuses passthrough while any project on
the hostname has a page that needs a sign-in, and afterwards refuses any
change that would add one: a private project mounted there, a project or
version made private, or a reader policy that turns anonymous readers away.
To undo it, set the mode back to `managed`.

## The nginx edge terminates no TLS

The nginx edge (`compose.nginx.yaml` and `deploy/nginx.conf`) serves
documentation exactly as the default Caddy edge does, but it cannot provide
certificates. It listens on port 80 only:

- **The first two ways, and the import in the third, need Caddy.** Caddy asks
  `/_/edge/tls-permission` before it requests a certificate, and fetches each
  certificate from `/_/edge/certificate` when a reader connects. nginx has no
  way to call out while a connection starts, so it never asks either one.
- **So the nginx edge needs a TLS proxy in front of it.** That is the
  "proxy in front" case. Its certificates are yours to obtain and renew, and
  DocUp's rate budget and `docup:tls:*` commands play no part.
- **A request that reaches nginx without `X-Forwarded-Proto` is redirected
  to HTTPS**, as with Caddy: your TLS proxy must send that header. Names under
  `.localhost`, the loopback addresses, the ACME challenge path,
  `/_/edge/` and `/_/health` are never redirected.

Choosing the edge is choosing who manages certificates: Caddy if you want
DocUp to, nginx if you already run a TLS proxy you trust.

🛑 **Do not run the TLS proxy inside the application's network.** The
`/_/edge/` routes and `/.well-known/docup-epochs` answer only requests from
the application's own loopback address, because they hand out the stored
certificates and their private keys, the list of hostnames and every project's
identifier. A proxy that shares that loopback, such as a tunnel container with
`network_mode: service:app`, or a proxy on the same machine as a bare-metal
installation, makes every visitor's request look local. DocUp refuses a request
on these routes that carries `X-Forwarded-For`, `X-Forwarded-Proto` or
`Forwarded`, but a proxy that sends none of those would still get through. Run
the proxy in its own container or on its own machine.

`compose.nginx.yaml` is a whole installation, as `compose.yaml` is: it runs the
queue worker and the scheduler beside the application, and keeps the database
in a named volume. Start it with `docker compose -f compose.nginx.yaml up -d`.

🛑 **After every update of the checkout, recreate the nginx container.** It
reads `deploy/nginx.conf` when it starts and keeps the old file until then, so
a security fix in that file does nothing before this:

```bash
docker compose -f compose.nginx.yaml up -d --force-recreate edge
```

If you run your own copy of `deploy/nginx.conf`, compare it with the new one at
each update. One line matters most. In the `/_notfound` location, a copy that
says `error_page 404` lets anyone who knows a build's ID read any stored page
without signing in. It must say `error_page 418 =404`, with `return 418;` below
it. To check a running edge, use the ID of a private build and one of its pages:

```bash
curl -s "$DOCS_URL/_notfound/builds/$BUILD_ID/html/index.html"
```

nginx's own short "404 Not Found" page is the right answer. Your page's text
means the old file is still in use.

## Tell your authors where to point DNS

```dotenv
DOCUP_INGRESS_ADDRESSES=203.0.113.10,2001:db8::10
```

This setting is empty by default, because DocUp cannot find out its own
public address. Without it, custom-domain instructions point at the
documentation apex, which is what every `CNAME` record points at anyway. With
it, DocUp also gives **A-record** instructions, for an apex domain whose DNS
provider does not allow a `CNAME` record.

**If readers reach DocUp on a private network, you must set it.** DocUp counts
a DNS answer only if it is a public address, or one listed here. Without it,
on an internal installation, no hostname counts as pointing at DocUp, so none
gets a certificate. `docup:doctor` then warns that the wildcard "answers only
with private, link-local or reserved addresses".

The certificate check below uses the same list: it checks a domain on a
private address only if every address the domain resolves to is listed here.
Without the list, on a private network, it reports every domain as failing.

## Check certificates

```bash
docker compose exec app php artisan docup:tls:probe
```

`docup:tls:probe` connects to every serving domain and records each
certificate's expiry date, issuer and any error. Run it from cron, and alert
on it. From inside the application, a certificate that expires in six days is
invisible, because nothing in a request reads an expiry date.
`docup:doctor` checks the configuration, and the probe checks what readers
actually get. You need both.

### When the wildcard certificate is about to expire

Every six hours, DocUp reads the certificate that each of your apexes, the
dashboard and the asset host is serving. It emails the installation's owners:

- 30, 14 and 7 days before it expires;
- then every day, until a new certificate is being served. It does not stop
  on the day the certificate expires.

Each message names the addresses and the date. After you renew, import the
new certificate, or reload the proxy that provides HTTPS. DocUp reads what is
served, not the file, so the messages continue if the new file was never
loaded. `docup:doctor` shows the same dates
at any time, one row per address.

🛑 DocUp must be able to reach its own addresses from the `app` container. If
it cannot, `docup:doctor` says `cannot read what is served` for that address,
and **no warning is ever sent**. Put the date in your own calendar until that
row passes. An address on your private network works. One that resolves to the
container itself, `127.0.0.1`, does not.

## Next steps

- [The public project index](project-index.md): why a project whose domain is
  not yet live is missing from the index.
- [Incident runbooks](incidents.md#certificates-have-stopped-issuing): what to
  do when certificates stop being issued.
- [Monitoring](monitoring.md): the certificate metrics to alert on.
