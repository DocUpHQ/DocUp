# TLS and certificates

Every serving host needs a certificate, and DocUp will not serve one without.
There is no "disable TLS" switch for documentation hosts: the reader handoff in
[who may read it](access.md) sets a cookie on a second registrable domain, and
a cookie that crosses origins in clear text is not a boundary.

What you configure depends on who holds the private key. Three answers, and most
installations pick the first by doing nothing.

## 1. The proxy obtains them on demand (the default)

Nothing to configure. When a handshake arrives for a hostname the proxy has no
certificate for, it asks DocUp two questions before going to a CA:

| Endpoint | Question |
|---|---|
| `DOCUP_TLS_PERMISSION_ENDPOINT` | may this hostname have a certificate at all? |
| `DOCUP_TLS_CERTIFICATE_ENDPOINT` | do you already hold one for it? |

The permission endpoint is the whole of the issuance policy, and it answers no
for a hostname that is not a verified mount of a live project. That is what
stops a stranger pointing `docs.their-domain.example` at your installation and
spending your rate budget.

🛑 It **fails closed on everything** — an unparseable hostname, a resolver that
will not answer, a cache returning nonsense. If you see denials you did not
expect, look for a broken dependency before you look for a policy mistake: a
permission endpoint that failed open would hand your budget to whoever found
the failure.

Its checks run cheapest-first, and the order is about abuse rather than
speed: an attacker opens handshakes with invented SNI values and every one
reaches this code, so an invented hostname is refused from a shared cache entry
before any database read or DNS lookup happens. Nothing in your configuration
changes that order; it is mentioned so that an unexpectedly *fast* denial does
not look like a bug.

🛑 **Both endpoints must be `http` on the loopback, not `https` on a hostname
you serve.** That configuration is an unrecoverable startup deadlock — the
proxy cannot reach the endpoint without a certificate and cannot get a
certificate without the endpoint. DocUp refuses to boot on it rather than
discovering it at the first handshake, where nothing would be logged.

🛑 **Port 80 must stay published.** An ACME `http-01` validation reaches a
hostname that has no certificate yet. Close 80 and every public issuance fails
at the CA with nothing logged on this side — the most confusing failure in this
whole area, because the installation looks healthy and new domains simply never
work.

```dotenv
DOCUP_HTTP_PORT=80
DOCUP_HTTPS_PORT=443
```

## 2. DocUp holds the ACME account

Set a directory URL and DocUp obtains and renews certificates itself, sealing
the account key with `APP_KEY`. This is the answer for an internal CA
(`step-ca`, Vault) or an air-gapped installation.

```dotenv
DOCUP_ACME_DIRECTORY=https://acme-v02.api.letsencrypt.org/directory
DOCUP_ACME_CONTACT=ops@example.com
DOCUP_ACME_KIND=public
```

```bash
docker compose exec app php artisan docup:tls:account
```

🛑 **Nothing is auto-registered.** An ACME account is an agreement to a CA's
terms and a rate budget that is yours to spend, so it is yours to create. The
command is explicit for that reason, not because registration is hard.

### The rate budget, and why a retry loop is the real danger

Issuance is paced by a token bucket per registrable domain: **50 permits**,
refilling one every 202 minutes, warning below 10. The figures come from the
public CA rate limits, and the bucket exists so a bulk onboarding cannot
exhaust them and lock out **renewals** — the failure that takes a working
installation offline one certificate at a time.

🛑 DocUp does not bundle the Public Suffix List — a stale copy is a silently
wrong rate limiter — and groups by the last two labels instead. That
**over**-groups a multi-label suffix such as `co.uk`, so DocUp blocks *earlier*
than the CA would. Wrong in the safe direction. Name the suffixes you serve
under to get the CA's own bucketing back:

```dotenv
DOCUP_PUBLIC_SUFFIXES=co.uk,com.au
```

A per-host breaker trips after repeated failures and backs off. Leave it
tripped. The danger in this area is never a slow issuance; it is a retry loop
that exhausts a weekly budget in an afternoon and takes every *other* domain on
the same registered domain down with it.
[What to do when issuance has stopped](incidents.md#certificates-have-stopped-issuing).

## 3. You bring the certificate

Import one and DocUp serves it from the database like any other:

```bash
docker compose exec app php artisan docup:tls:certificate
```

Or terminate TLS in front of DocUp entirely and pass through. Then the
certificate is your proxy's business and DocUp's issuance path is never
consulted — but [the trusted-proxy settings](incidents.md#a-flood-docup-cannot-cache-its-way-out-of)
become load-bearing, because every reader IP and every `X-Forwarded-Proto` now
arrives from your terminator.

### A terminator, load balancer or tunnel in front

Your terminator holds the certificates and sends plain HTTP to the `app`
container's port 80. Three things make that work:

1. Set `DOCUP_TRUSTED_PROXIES` to the terminator's address or network, as a
   CIDR. DocUp refuses `*` and `private` at boot.
2. Have the terminator send `X-Forwarded-Proto: https` and the reader's
   address in `X-Forwarded-For`. Cloudflare's tunnel does both.
3. Keep the `Host` header the reader sent. DocUp picks the project from it and
   never from `X-Forwarded-Host`.

A plaintext request that carries `X-Forwarded-Proto` is decided by DocUp
rather than redirected by the edge. It is served only when it comes from a
trusted address that says the reader used HTTPS. A request from anywhere else
is redirected to HTTPS, whatever the header says, so the header cannot switch
the redirect off.

If every page answers with a redirect to itself, the terminator's address is
not in `DOCUP_TRUSTED_PROXIES`.

## The nginx edge terminates no TLS

The nginx edge (`compose.nginx.yaml`, `deploy/nginx.conf`) is an equal
alternative for **serving**: the same handoff, the same re-emitted headers, and
its own leg of the CI matrix. It is not one for **certificates**. It listens on
port 80 only, and none of the three answers above reaches it as written:

- Answers 1 and 2, and the import in 3, are delivered at the handshake by
  Caddy. Before issuing it asks `/_/edge/tls-permission` whether the hostname
  is one of yours, and for each handshake it fetches the certificate from
  `/_/edge/certificate`, which reads it from the database. nginx has no hook
  that calls out during a handshake, so neither endpoint is ever consulted.
- So the nginx edge needs a TLS terminator in front of it, and that is the
  "terminate in front" case above. Its certificates are yours to obtain and
  renew. DocUp's issuance path, its rate budget and the `docup:tls:*` commands
  play no part, and the trusted-proxy settings become load-bearing.

Choosing the edge is therefore also choosing who manages certificates: Caddy
if you want DocUp to, nginx if you already run a terminator you trust.

## Telling your readers where to point DNS

```dotenv
DOCUP_INGRESS_ADDRESSES=203.0.113.10,2001:db8::10
```

Empty by default, and that is honest: DocUp cannot discover its own public
address, and guessing it from a request would print whatever the last proxy hop
happened to be. Where it is unset, custom-domain instructions resolve the
documentation apex instead — which is what every `CNAME` points at anyway.

Set it and your authors also get **A-record** instructions, which lets them put
documentation on an apex domain their DNS provider will not `CNAME`.

**If your ingress is on a private network, you must set it.** DocUp counts a
DNS answer only if it is a public address or one you declared here. Private,
link-local and reserved answers are refused (§8.10.6). Left unset on an
internal installation, the documentation apex resolves to a private address
that is not counted. No hostname then reads as pointed at DocUp, so none is
certified, and `docup:doctor` warns that the wildcard "answers only with
private, link-local or reserved addresses".

## Hostnames that look like other hostnames

A custom domain is refused as `domain.host_confusable` when an address bar would
show it as a different name:

- **Mixed scripts in one label.** `dоcs.example.com` with a Cyrillic `о`.
- **A label that reads as ASCII.** `аррӏе.com` is wholly Cyrillic, yet it reads as
  `apple`. It is refused when every non-ASCII character in the label is a
  look-alike of an ASCII letter or digit, as Unicode's confusables data (UTS 39)
  defines them.

A label with even one character that has no ASCII double stands, so Russian,
Greek, German, Korean, Hebrew and Japanese names work as they should. The
`xn--` spelling of a name gets the same answer as the name itself.

## Checking it

```bash
docker compose exec app php artisan docup:tls:probe
```

Handshakes with every serving domain and records expiry, issuer and error
per host. Run it from cron and alert on it: a certificate that will expire in
six days is invisible from inside the application, because nothing in a request
path reads an expiry date.

`docup:doctor` reports the configuration — the deadlock above, port 80, the
account — and the probe reports reality. Both, not either.

## The wildcard, before any of this

`*.docs.example.net` must resolve to this installation, or per-project
subdomains are unreachable whatever their certificates say.
[How to check it](installing.md#the-dns-wildcard).

The certificate for `*.docs.example.net` is **yours to obtain and renew**. So
are the ones for the preview zone, the dashboard and the asset host; one
certificate can cover them all. DocUp does not issue it: that would mean giving
DocUp a credential that can rewrite your DNS.

### When it is about to expire

DocUp reads the certificate each of those addresses is really serving, every
six hours. It mails the installation's owners:

- at 30 days, 14 days and 7 days before it expires;
- then every day, until a new one is being served. It does not stop on the day
  the certificate expires.

The message names the addresses and the date. Once you have renewed, reload
whatever terminates TLS: DocUp reads what is served, not the file, so the
messages carry on if the new file was never loaded.

`docup:doctor` shows the same dates at any time, one row per address.

🛑 DocUp has to be able to reach its own addresses from the app container. If it
cannot, doctor says `cannot read what is served` for that address and **no
warning is ever sent**. Put the date in your own calendar until that row is
green. An address on your private network works; one that resolves to the
container itself (`127.0.0.1`) does not.

