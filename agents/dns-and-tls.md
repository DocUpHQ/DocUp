<!-- SPDX-FileCopyrightText: 2026 The DocUp contributors -->
<!-- SPDX-License-Identifier: Apache-2.0 -->

# Hostnames and HTTPS (for AI agents)

Point the hostnames at the installation and give them a certificate. Do this after step 6 of [Install DocUp](install.md). A trial on `.localhost` names needs none of it.

Replace the example names: `docs-admin.example.com` is `DOCUP_APP_HOST`, `docs.example.net` is `DOCUP_DOCS_APEX`, and `203.0.113.10` is the server's public address.

## DNS records

Give the person this table, with their names filled in. They add the records at their DNS provider.

| Name | Type | Value | Serves |
|---|---|---|---|
| `docs-admin.example.com` | `A` | `203.0.113.10` | The dashboard |
| `docs.example.net` | `A` | `203.0.113.10` | The index of public projects |
| `*.docs.example.net` | `A` | `203.0.113.10` | Every project, such as `handbook.docs.example.net` |

- Add `AAAA` records too if the server has a public IPv6 address.
- 🛑 The wildcard is required. Without it, no project can be reached.
- Behind a proxy, a load balancer or a tunnel, the records point at that instead.

Check, from the server:

```bash
for name in docs-admin.example.com docs.example.net any-name.docs.example.net; do echo "$name $(getent ahostsv4 "$name" | awk 'NR==1{print $1}')"; done
```

Expect the same address on all three lines. A new record can take from a minute to a day to appear. If a name is blank, wait and check again: do not change anything else meanwhile.

### Names that work only inside a network

Ask which the person wants if the check above works and `dig +short docs-admin.example.com @1.1.1.1` answers nothing. The records are then on their own DNS server alone, and nobody outside their network can open DocUp.

- **If that is what they want,** set `DOCUP_INGRESS_ADDRESSES` in `.env` to the address the check above printed, and run `docker compose up -d` if DocUp is already running. Without it, `docup:doctor` warns on every run that the names are not on the internet.
- **If it is not,** the same records have to go into the domain's public DNS.

## Choose how HTTPS arrives

| The person has | Do |
|---|---|
| A server with ports 80 and 443 free and open to readers | [DocUp serves HTTPS itself](#docup-serves-https-itself) |
| A reverse proxy, load balancer or tunnel | [Behind a proxy or tunnel](#behind-a-proxy-or-tunnel) |

DocUp gets certificates for customers' own domains by itself. It does not get one for its own names, because a wildcard needs access to change DNS. So you get that one and import it.

## DocUp serves HTTPS itself

### Get a free certificate

This is for Let's Encrypt. If the person's organisation issues its own, go to [Use a certificate the person already has](#use-a-certificate-the-person-already-has).

One certificate covers every name. The person accepts the certificate authority's terms, so ask them before you run this. Install `certbot` on the server first.

A wildcard is proved through DNS. **If the DNS provider has a certbot plug-in**, use it, because then renewal needs nobody. The person creates an API token that can edit that one zone, and puts it in a file on the server that only `root` can read. They do not paste it into chat. For Cloudflare, with the `certbot` and `python3-certbot-dns-cloudflare` packages:

```sh
sudo certbot certonly --non-interactive --agree-tos -m grace@example.com \
  --dns-cloudflare --dns-cloudflare-credentials /root/.secrets/cloudflare.ini \
  --cert-name docup -d docs-admin.example.com -d docs.example.net -d '*.docs.example.net'
```

**Without a plug-in**, the person adds the proof records by hand, and must do it again for every renewal: the certificate lasts 90 days at most, so repeat this section about every 60. Tell them so before they choose. Start certbot in the background, with a hook that writes each record to a file and waits:

```bash
sudo rm -rf /run/docup-dns && sudo install -d -m 755 /run/docup-dns
printf '%s\n' '#!/bin/sh' 'echo "_acme-challenge.$CERTBOT_DOMAIN TXT $CERTBOT_VALIDATION" >> /run/docup-dns/records' '[ "$CERTBOT_REMAINING_CHALLENGES" -gt 0 ] && exit 0' 'touch /run/docup-dns/ready' 'while [ ! -e /run/docup-dns/added ]; do sleep 2; done' | sudo tee /run/docup-dns/hook >/dev/null
sudo chmod 755 /run/docup-dns/hook
sudo sh -c 'nohup certbot certonly --non-interactive --agree-tos --force-renewal -m grace@example.com --manual --preferred-challenges dns --manual-auth-hook "sh /run/docup-dns/hook" --cert-name docup -d docs-admin.example.com -d docs.example.net -d "*.docs.example.net" > /run/docup-dns/log 2>&1 &'
for i in $(seq 60); do [ -e /run/docup-dns/ready ] && break; sleep 1; done; cat /run/docup-dns/records
```

The hook is run as `sh /run/docup-dns/hook` because Debian and Ubuntu mount `/run` with `noexec`, and certbot refuses a hook it cannot execute there.

Expect three `TXT` records. Two have the same name and different values: both must exist at once. Give all three to the person. When they have added them, check each with `dig +short TXT _acme-challenge.docs.example.net @1.1.1.1`, then let certbot go on:

```bash
sudo touch /run/docup-dns/added
for i in $(seq 90); do sudo test -e /etc/letsencrypt/live/docup/fullchain.pem && break; sleep 1; done
sudo openssl x509 -in /etc/letsencrypt/live/docup/fullchain.pem -noout -enddate -ext subjectAltName
```

Expect the expiry date and the three names. If the file never appears, read `/run/docup-dns/log`. The person can then remove the `TXT` records.

### Use a certificate the person already has

If their IT department issues certificates, or they bought one, they need to get these. Give them the list, with their own names in it:

- **One certificate for three names:** `docs-admin.example.com`, `docs.example.net` and `*.docs.example.net`.
- **`fullchain.pem`:** the server's certificate first, then any intermediate ones.
- **`privkey.pem`:** its private key, with no passphrase.
- **The date it expires.** Nothing renews it: before that date, they need new files.

Make a directory for the two files. The person copies them into it, with `scp` for example, and never pastes the key into chat:

```bash
sudo install -d -m 700 -o "$(id -un)" -g "$(id -gn)" /srv/docup-tls
```

When they have, check the files:

```bash
cd /srv/docup-tls && chmod 600 fullchain.pem privkey.pem
openssl x509 -in fullchain.pem -noout -enddate -ext subjectAltName
[ "$(openssl x509 -in fullchain.pem -noout -pubkey)" = "$(openssl pkey -in privkey.pem -passin pass: -pubout 2>/dev/null)" ] && echo "key=matches" || echo "key=WRONG, or it has a passphrase"
```

Expect the three names, a date that is months away, and `key=matches`. Readers' devices must trust the authority that issued it. Those the organisation manages usually do.

### Import it, now and at every renewal

This writes a script that imports a certificate into DocUp, from the directory it is given. Put the person's names in the `for` line:

```bash
sudo tee /usr/local/sbin/docup-certificate >/dev/null <<'EOS'
#!/bin/sh
set -eu
live=${1:-/etc/letsencrypt/live/docup}
cd /srv/docup
docker compose exec -T app sh -c 'umask 077; cat > /run/docup/chain.pem' < "$live/fullchain.pem"
docker compose exec -T app sh -c 'umask 077; cat > /run/docup/key.pem' < "$live/privkey.pem"
for name in docs-admin.example.com docs.example.net '*.docs.example.net'; do
  docker compose exec -T app php artisan docup:tls:certificate "$name" --source=upload --chain=/run/docup/chain.pem --key=/run/docup/key.pem < /dev/null
done
docker compose exec -T app rm /run/docup/chain.pem /run/docup/key.pem < /dev/null
EOS
sudo chmod 755 /usr/local/sbin/docup-certificate
```

**From certbot**, run it, and have certbot run it after each renewal:

```bash
sudo ln -sf /usr/local/sbin/docup-certificate /etc/letsencrypt/renewal-hooks/deploy/docup
sudo /usr/local/sbin/docup-certificate
```

**From the person's own files**, run it now, and give them this command to run each time they replace the two files:

```bash
sudo /usr/local/sbin/docup-certificate /srv/docup-tls
```

Expect `now serves the uploaded certificate` three times, with the expiry date. Nothing needs restarting. With a certbot plug-in, check that renewal works with `sudo certbot renew --dry-run`.

Check what is served:

```bash
for name in docs-admin.example.com docs.example.net any-name.docs.example.net; do echo "$name $(openssl s_client -connect 127.0.0.1:443 -servername "$name" </dev/null 2>/dev/null | openssl x509 -noout -enddate)"; done
```

Expect the same date three times. DocUp also emails the installation's owners 30, 14 and 7 days before it expires, once mail is set up. Until then nothing warns them, so tell the person the date.

## Behind a proxy or tunnel

The proxy holds the certificates and sends plain HTTP to DocUp. Publish DocUp to the host itself, so that nobody can go round the proxy, and tell DocUp which address the proxy connects from:

```bash
cd /srv/docup
sed -i 's/^DOCUP_HTTP_PORT=.*/DOCUP_HTTP_PORT=127.0.0.1:8080/; s/^DOCUP_HTTPS_PORT=.*/DOCUP_HTTPS_PORT=127.0.0.1:8443/' .env
docker compose up -d --quiet-pull --wait --wait-timeout 600 app
sed -i "s#^DOCUP_TRUSTED_PROXIES=.*#DOCUP_TRUSTED_PROXIES=$(docker network inspect docup_app --format '{{(index .IPAM.Config 0).Subnet}}')#" .env
docker compose up -d --wait --wait-timeout 300 app
grep '^DOCUP_TRUSTED_PROXIES=' .env
```

Expect one network, such as `172.19.0.0/16`. A proxy on the same host reaches the container from there. **If the proxy is on another machine**, publish DocUp on the server's private address instead of `127.0.0.1`, and set `DOCUP_TRUSTED_PROXIES` to the proxy's own address. DocUp refuses `*` and `private`.

The proxy must do four things:

1. Answer for all three names: the dashboard, `docs.example.net` and `*.docs.example.net`.
2. Pass the `Host` header on unchanged. DocUp chooses the project from it.
3. Send `X-Forwarded-Proto: https`.
4. Add the reader's address to `X-Forwarded-For`.

For nginx, on the same host:

```nginx
server {
    listen 443 ssl;
    server_name docs-admin.example.com docs.example.net *.docs.example.net;
    ssl_certificate     /etc/letsencrypt/live/docup/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/docup/privkey.pem;
    client_max_body_size 1g;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-Proto https;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    }
}
```

- **Caddy** does 2, 3 and 4 by itself with `reverse_proxy 127.0.0.1:8080`.
- **A Cloudflare tunnel** does too. Route all three names to `http://localhost:8080`. Cloudflare's free certificate covers `*.example.net` and not `*.docs.example.net`, so either use `example.net` itself as `DOCUP_DOCS_APEX`, or add a certificate for the deeper name there.

Check, on the server:

```bash
curl -s -o /dev/null -w '%{http_code}\n' -H 'Host: docs-admin.example.com' -H 'X-Forwarded-Proto: https' http://127.0.0.1:8080/login
```

Expect `200`. A `308` means DocUp does not trust the address the request came from: check `DOCUP_TRUSTED_PROXIES`. If every page redirects to itself in a browser, the cause is the same.

`docup:doctor` then warns that port 80 is not published. That warning is expected here.

## When a gateway asks people to sign in

Cloudflare Access, or another gateway of its kind, may ask everybody to sign in before a request reaches the dashboard. People get past it in a browser. Programs do not, and DocUp cannot see that they were stopped: `docup:doctor` passes.

**Publishing through the API is stopped.** Run the commands in [Publish documentation](publish.md) on the server, with `DOCUP=http://127.0.0.1:8080`, and add `-H 'Host: docs-admin.example.com' -H 'X-Forwarded-Proto: https'` to each `curl`.

**AI assistants are stopped.** If the person wants them to read the documentation, these five paths on the dashboard's hostname must get past the gateway:

| Path | What an AI application does there |
|---|---|
| `/mcp/*` | Searches and reads |
| `/oauth/token` | Gets and renews its access |
| `/oauth/revoke` | Ends its access |
| `/.well-known/oauth-authorization-server` | Finds out how to sign in |
| `/.well-known/oauth-protected-resource/*` | Finds out which address its access is for |

🛑 **Only the person can change the gateway.** Do not ask for their login to it. Give them the five paths and this:

- **In Cloudflare Access,** edit the application that covers the dashboard, under **Zero Trust** > **Access controls** > **Applications**. Go to **Destinations**, and under **Public path overrides** select **Manage public paths**. Add the five paths as they are written above, each with **Add path pattern**. Select **Apply**, then **Save** on the application: nothing changes before that.
- **Let nothing else past.** `/oauth/authorize` opens in the reader's own browser and stays behind the gateway, like the rest of the dashboard. So somebody who cannot get past the gateway cannot connect an assistant.
- **Anybody on the internet can then reach the five paths.** DocUp's own checks protect them: nobody reads anything there without signing in, unless an operator allows it.

Then [check the five paths from outside](operate.md#check-it-from-outside).

## Next

Go back to [step 8 of Install DocUp](install.md#8-have-the-person-create-their-account).
