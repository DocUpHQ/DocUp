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

## Choose how HTTPS arrives

| The person has | Do |
|---|---|
| A server with ports 80 and 443 free and open to readers | [DocUp serves HTTPS itself](#docup-serves-https-itself) |
| A reverse proxy, load balancer or tunnel | [Behind a proxy or tunnel](#behind-a-proxy-or-tunnel) |

DocUp gets certificates for customers' own domains by itself. It does not get one for its own names, because a wildcard needs access to change DNS. So you get that one and import it.

## DocUp serves HTTPS itself

### Get the certificate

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
sudo sh -c 'nohup certbot certonly --non-interactive --agree-tos --force-renewal -m grace@example.com --manual --preferred-challenges dns --manual-auth-hook /run/docup-dns/hook --cert-name docup -d docs-admin.example.com -d docs.example.net -d "*.docs.example.net" > /run/docup-dns/log 2>&1 &'
for i in $(seq 60); do [ -e /run/docup-dns/ready ] && break; sleep 1; done; cat /run/docup-dns/records
```

Expect three `TXT` records. Two have the same name and different values: both must exist at once. Give all three to the person. When they have added them, check each with `dig +short TXT _acme-challenge.docs.example.net @1.1.1.1`, then let certbot go on:

```bash
sudo touch /run/docup-dns/added
for i in $(seq 90); do sudo test -e /etc/letsencrypt/live/docup/fullchain.pem && break; sleep 1; done
sudo openssl x509 -in /etc/letsencrypt/live/docup/fullchain.pem -noout -enddate -ext subjectAltName
```

Expect the expiry date and the three names. If the file never appears, read `/run/docup-dns/log`. The person can then remove the `TXT` records.

### Import it, now and at every renewal

This writes a script that imports the certificate into DocUp, runs it, and has certbot run it after each renewal. Put the person's names in the `for` line:

```bash
sudo tee /etc/letsencrypt/renewal-hooks/deploy/docup >/dev/null <<'EOS'
#!/bin/sh
set -eu
cd /srv/docup
live=/etc/letsencrypt/live/docup
docker compose exec -T app sh -c 'umask 077; cat > /run/docup/chain.pem' < "$live/fullchain.pem"
docker compose exec -T app sh -c 'umask 077; cat > /run/docup/key.pem' < "$live/privkey.pem"
for name in docs-admin.example.com docs.example.net '*.docs.example.net'; do
  docker compose exec -T app php artisan docup:tls:certificate "$name" --source=upload --chain=/run/docup/chain.pem --key=/run/docup/key.pem < /dev/null
done
docker compose exec -T app rm /run/docup/chain.pem /run/docup/key.pem < /dev/null
EOS
sudo chmod 700 /etc/letsencrypt/renewal-hooks/deploy/docup
sudo /etc/letsencrypt/renewal-hooks/deploy/docup
```

Expect `now serves the uploaded certificate` three times, with the expiry date. Nothing needs restarting. With a plug-in, check that renewal works with `sudo certbot renew --dry-run`.

Check what is served:

```bash
for name in docs-admin.example.com docs.example.net any-name.docs.example.net; do echo "$name $(openssl s_client -connect 127.0.0.1:443 -servername "$name" </dev/null 2>/dev/null | openssl x509 -noout -enddate)"; done
```

Expect the same date three times. DocUp also emails the installation's owners 30, 14 and 7 days before it expires, once mail is set up.

If the person already has a certificate from somewhere else, put its two files in `/etc/letsencrypt/live/docup/`, or change `live` in the script to where they are, and run the script after each renewal.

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

## Next

Go back to [step 8 of Install DocUp](install.md#8-have-the-person-create-their-account).
