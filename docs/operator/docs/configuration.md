# Configuration reference

DocUp reads its settings from the `.env` file in the directory you installed
from. This page describes the settings you are most likely to change, grouped
by task, then lists every `DOCUP_` setting with its shipped value.

## How settings take effect

- **Edit `.env`, then run `docker compose up -d`.** Compose reads `.env` only
  when it creates a container. `docker compose restart` keeps the old values.
- **`.env.example` explains each setting** beside the line you edit, with the
  reason for its default. Your `.env` starts as a copy of that file.
- **A setting shown commented out** uses the default in its configuration
  file until you set it.
- **Unsafe settings default to closed.** Write `true`, `1`, `yes` or `on` to
  open one. Any other value, including a typo, is read as closed, and
  `docup:doctor` reports it. [Unsafe modes](operations.md#unsafe-modes) lists
  them.

## Hostnames and ports

| Setting | What it sets | Shipped value |
|---|---|---|
| `DOCUP_APP_HOST` | The dashboard's hostname. | `docup.localhost` |
| `DOCUP_DOCS_APEX` | The documentation apex. Each project is served at `<project>.<apex>`. | `docup-docs.localhost` |
| `DOCUP_PREVIEW_APEX` | The apex that pull-request previews are served under. | `docup-previews.localhost` |
| `DOCUP_ASSET_HOST` | The hostname that serves theme files, such as logos and fonts. | `assets.docup-docs.localhost` |
| `DOCUP_HTTP_PORT` | The host port for HTTP. Use `80` on a real installation. | `8080` |
| `DOCUP_HTTPS_PORT` | The host port for HTTPS. Use `443` on a real installation. | `8443` |
| `DOCUP_TRUSTED_PROXIES` | The address or network, as CIDR, of a proxy or tunnel in front of DocUp. DocUp refuses `*` and `private`. | Empty |

The dashboard host and the documentation apex must be on different
registrable domains. [Operating DocUp](index.md#docup-needs-two-domains)
explains why.

DocUp knows the common public suffixes of more than one label, such as
`co.uk` and `com.au`, but not every one. If DocUp refuses to start because two
domains you registered, such as `acme.com.pl` and `acmedocs.com.pl`, "share"
`com.pl`, name that suffix in `DOCUP_PUBLIC_SUFFIXES`:

```dotenv
DOCUP_PUBLIC_SUFFIXES=com.pl
```

For this check DocUp honours only a country's suffix of this shape: `com`,
`co`, `org`, `net`, `gov`, `edu` or a similar label, then a two-letter country
code. Any other entry still counts towards the certificate budget, but cannot
make two names under one domain count as two domains.

## Keys and passwords

| Setting | What it is | Shipped value |
|---|---|---|
| `APP_KEY` | The key that seals every stored secret. | Empty |
| `APP_PREVIOUS_KEYS` | Earlier `APP_KEY` values, newest first, comma-separated. Set only while you rotate `APP_KEY`. | Empty |
| `DOCUP_AUDIT_KEY` | The key that signs the audit log. | Empty |
| `DB_PASSWORD` | The application's database password. | Empty |
| `DB_ROOT_PASSWORD` | The database's root password. Only the database container's own setup and the append-only step use it. | Empty |
| `DB_MAINTENANCE_PASSWORD` | The password of the account that removes old audit records on schedule. | Empty |

Every one of these ships empty, and Compose refuses to start while
`DB_PASSWORD` or `DB_ROOT_PASSWORD` is empty. [Install DocUp](installing.md)
fills them in. [Keys, escrow and rotation](keys.md) explains the three keys.

## Email

DocUp ships with `MAIL_MAILER=log`, which writes each message to the
application log and sends nothing. It is written whatever `LOG_LEVEL` is, so
`docker compose logs app` shows it.

🛑 **The log then holds working links.** A password-reset or address
confirmation message in the log can be used by anyone who can read the log.
Send real email on any installation that people other than you use. To send
email, set the standard Laravel mail settings:

```dotenv
MAIL_MAILER=smtp
MAIL_HOST=smtp.example.com
MAIL_PORT=587
MAIL_USERNAME=docup@example.com
MAIL_PASSWORD=YOUR_SMTP_PASSWORD
MAIL_FROM_ADDRESS="docup@example.com"
```

[Notifications](notifications.md#if-docup-cannot-send-email) describes what DocUp does
while it cannot send email.

## Certificates and DNS

| Setting | What it sets | Shipped value |
|---|---|---|
| `DOCUP_ACME_DIRECTORY` | The ACME directory DocUp obtains certificates from itself. Unset, the edge obtains them on demand. | Unset |
| `DOCUP_ACME_CONTACT` | The contact address for that ACME account. | Unset |
| `DOCUP_INGRESS_ADDRESSES` | The addresses readers reach DocUp on. With them, DocUp gives authors A-record instructions for custom domains, and accepts a private address when it checks DNS. | Empty |
| `DOCUP_DNS_RESOLVERS` | The DNS-over-HTTPS resolvers DocUp asks when it checks DNS, as `label=url` pairs. | Cloudflare and Google |

[Domains and certificates](tls.md) explains the three ways to provide
certificates.

## Building, storage and search

| Setting | What it sets | Shipped value |
|---|---|---|
| `COMPOSE_FILE` | The Compose files in the stack. Add `compose.builds.yaml` to turn building on. | Unset |
| `DOCUP_BUILD_ISOLATION` | What separates a build from the host: `runc`, or the stronger `gvisor`. | `runc` |
| `DOCUP_ARTIFACT_DRIVER` | Where built documentation is stored: `local`, or `s3` for object storage. | `local` |
| `DOCUP_SEARCH_DRIVER` | The search engine: `mysql_fulltext`, or `meilisearch`. | `mysql_fulltext` |
| `DOCUP_SEARCH_CONCURRENCY` | How many searches the default engine runs at once. `0` means no limit. | `8` |

[Install DocUp](installing.md#building-from-repositories) covers building, and
[Search](search.md#choose-a-search-engine) covers choosing a search engine.

## Running and monitoring

| Setting | What it sets | Shipped value |
|---|---|---|
| `DOCUP_METRICS_TOKEN` | The token Prometheus must present to read `/metrics`. Unset, `/metrics` answers 404. | Empty |
| `DOCUP_MAINTENANCE_WINDOW` | A weekly time when DocUp may run table maintenance that locks tables, such as `sun 04:00`, in UTC. | Unset |
| `DOCUP_MAINTENANCE_WINDOW_MINUTES` | How long that window lasts. | `120` |
| `DOCUP_MCP_ENABLED` | Whether AI agents can connect to this installation over MCP. Each organisation still chooses for itself, and is off until it does. Once an installation owner saves the AI agent access page, or you run `docup:mcp`, that choice is used and this variable is not. | `false` |
| `DOCUP_MCP_ANONYMOUS` | Whether agents with no sign-in may read the public pages of exposed projects. `docup:doctor` warns while it is on. | `false` |
| `DOCUP_MCP_ORIGINS` | Comma-separated browser origins allowed to call the MCP endpoint. Empty, any request carrying an `Origin` header is refused. | Empty |
| `DOCUP_AI_TRAINING_CRAWLERS` | Whether projects that inherit the setting ask AI training crawlers to stay away: `allow` or `refuse`. Refusing also sends the W3C TDMRep reservation. A request, not access control. | `allow` |
| `DOCUP_AI_SEARCH_CRAWLERS` | The same, for AI search crawlers. | `allow` |
| `DOCUP_AI_USER_AGENTS` | The same, for agents that fetch a page because a person asked them to. | `allow` |
| `DOCUP_SENTRY_DSN` | The Sentry project DocUp's server errors are sent to. Empty, nothing is sent. | Empty |
| `DOCUP_SENTRY_ENVIRONMENT` | The environment name those errors carry in Sentry, such as `production`. Empty means `APP_ENV`. | Empty |
| `DOCUP_SENTRY_BROWSER_DSN` | The Sentry project the dashboard's browser errors are sent to. Empty, the dashboard loads no Sentry code. | Empty |
| `DOCUP_SECURITY_CONTACT` | The contacts in `/.well-known/security.txt` on the dashboard and the documentation apex: comma-separated `mailto:` and `https:` addresses. Empty, it names DocUp's own maintainers. Set it if you handle security reports for your installation. | Empty |
| `DOCUP_SECURITY_TXT_EXPIRES` | The date that file expires, such as `2027-06-30`, no more than a year away. Renew it before it passes: a finder distrusts an expired file. Empty, it is a year from the release. | Empty |

[Monitoring](monitoring.md), [Report errors to Sentry](error-reporting.md) and
[Running DocUp](operations.md) explain these.
Retention periods have their own settings: [Storage, quotas and
retention](storage.md) lists them.

## Every `DOCUP_` setting

This table lists every `DOCUP_` setting in `.env.example`, alphabetically,
with the value it ships with and the configuration file that reads it. It is
generated from `.env.example` and the configuration files, so it cannot list a
setting that does not exist.

<!-- BEGIN GENERATED: configuration-reference -->

| Variable | Shipped in `.env.example` | Read by |
|---|---|---|
| `DOCUP_ACCESS_ALLOW_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_ACCESS_DECISION_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_ACKNOWLEDGE_UNSANDBOXED` | `false` | `config/docup.php` |
| `DOCUP_ACME_CONTACT` | *empty* | `config/tls.php` |
| `DOCUP_ACME_DIRECTORY` | *empty* | `config/tls.php` |
| `DOCUP_ACME_KIND` | `public` | `config/tls.php` |
| `DOCUP_ADMISSION` | `simple` | `config/builds.php` |
| `DOCUP_ADMISSION_ORG_SLOTS` | `2` (commented out) | `config/builds.php` |
| `DOCUP_ADMISSION_SLOTS` | `4` (commented out) | `config/builds.php` |
| `DOCUP_ADVISORY_CHECK` | `false` | `config/docup.php` |
| `DOCUP_ADVISORY_ENDPOINT` | *empty* | `config/docup.php` |
| `DOCUP_AGENT_USAGE_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_AI_SEARCH_CRAWLERS` | `allow` | `config/docup.php` |
| `DOCUP_AI_TRAINING_CRAWLERS` | `allow` | `config/docup.php` |
| `DOCUP_AI_USER_AGENTS` | `allow` | `config/docup.php` |
| `DOCUP_ALLOW_RAW_HTML_BRANDING` | `false` | `config/docup.php` |
| `DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES` | `false` | `config/docup.php` |
| `DOCUP_ANALYTICS_BOT_CACHE_SECONDS` | `86400` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_CONSENT_MODE` | `required` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_CONSENT_SIGNAL` | `docupAnalyticsConsent` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_ENABLED` | `false` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_K_ANONYMITY` | `5` (commented out) | `config/analytics.php` |
| `DOCUP_ANALYTICS_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_ANTORA_UI_BUNDLE` | `https://gitlab.com/antora/antora-ui-default/-/jobs/artifacts/HEAD/raw/build/ui-bundle.zip?job=bundle-stable` (commented out) | `config/builds.php` |
| `DOCUP_APP_HOST` | `docup.localhost` | `config/app.php`, `config/docup.php` |
| `DOCUP_ARTIFACT_DRIVER` | `local` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_ARCHIVE_BYTES` | `1073741824` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_COMPRESSION_RATIO` | `100` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_FILES` | `50000` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_FILE_BYTES` | `1073741824` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_MAX_TOTAL_BYTES` | `5368709120` (commented out) | `config/artifacts.php` |
| `DOCUP_ARTIFACT_ROOT` | `/var/lib/docup/artifacts` | `config/artifacts.php`, `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_BUCKET` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_ENDPOINT` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_KEY` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_PATH_STYLE` | `false` (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_REGION` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ARTIFACT_S3_SECRET` | *empty* (commented out) | `config/filesystems.php` |
| `DOCUP_ASSERTED_SECRET_HEADER` | *empty* | `config/docup.php` |
| `DOCUP_ASSERTED_SUBJECT_HEADER` | *empty* | `config/docup.php` |
| `DOCUP_ASSET_HOST` | `assets.docup-docs.localhost` | `config/docup.php` |
| `DOCUP_AUDIT_ANCHOR_DIGEST` | *empty* | `config/docup.php` |
| `DOCUP_AUDIT_EXPORT_RETENTION_DAYS` | `2` (commented out) | `config/retention.php` |
| `DOCUP_AUDIT_EXPORT_ROOT` | `/app/storage/app/private/audit-exports` (commented out) | `config/filesystems.php` |
| `DOCUP_AUDIT_KEY` | *empty* | `config/docup.php` |
| `DOCUP_AUDIT_RETENTION_DAYS` | `400` (commented out) | `config/retention.php` |
| `DOCUP_BACKUP_ROOT` | `/var/lib/docup/backups` | `config/operations.php` |
| `DOCUP_BUILDS_ENABLED` | `false` (commented out) | `config/builds.php` |
| `DOCUP_BUILD_ARTIFACT_COPIES` | `3` (commented out) | `config/retention.php` |
| `DOCUP_BUILD_CPUS` | `1` | `config/builds.php` |
| `DOCUP_BUILD_DISK_MB` | `2048` | `config/builds.php` |
| `DOCUP_BUILD_ISOLATION` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_BUILD_LOG_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_BUILD_LOG_SPOOL` | `/app/storage/docup/build-logs` (commented out) | `config/builds.php` |
| `DOCUP_BUILD_MEMORY_MB` | `4096` | `config/builds.php` |
| `DOCUP_BUILD_PIDS` | `512` | `config/builds.php` |
| `DOCUP_BUILD_TMPFS_MB` | `512` (commented out) | `config/builds.php` |
| `DOCUP_BUILD_WALL_CLOCK` | `1800` | `config/builds.php` |
| `DOCUP_CDN_MAX_AGE` | `60` (commented out) | `config/docup.php` |
| `DOCUP_CGROUP_ROOT` | `/hostcg` (commented out) | `config/builds.php` |
| `DOCUP_CHROME_MAX_HTML_BYTES` | `4194304` (commented out) | `config/artifacts.php` |
| `DOCUP_CLIENT_CERTIFICATE_FORMAT` | `escaped_pem` | `config/docup.php` |
| `DOCUP_CLIENT_CERTIFICATE_HEADER` | *empty* | `config/docup.php` |
| `DOCUP_CLIENT_CERTIFICATE_VERDICT_HEADER` | *empty* | `config/docup.php` |
| `DOCUP_CLIENT_CERTIFICATE_VERDICT_SUCCESS` | `SUCCESS` | `config/docup.php` |
| `DOCUP_COMPONENT_VARIABLE_BYTES` | `65536` | `config/builds.php` |
| `DOCUP_COMPONENT_VARIABLE_COUNT` | `100` | `config/builds.php` |
| `DOCUP_CONTAINMENT_EDGE` | *empty* (commented out) | compose and `deploy/` |
| `DOCUP_CSP_DOCUMENTATION_STRICT` | `false` (commented out) | `config/docup.php` |
| `DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES` | `false` | `config/docup.php` |
| `DOCUP_DNS_RESOLVERS` | `cloudflare=https://cloudflare-dns.com/dns-query,google=https://dns.google/resolve` (commented out) | `config/domains.php` |
| `DOCUP_DOCS_APEX` | `docup-docs.localhost` | `config/docup.php` |
| `DOCUP_DOMAIN_EVENT_RETENTION_DAYS` | `400` (commented out) | `config/retention.php` |
| `DOCUP_DOMAIN_TOMBSTONE_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_EDGE_ACME_DIRECTORY` | `https://acme-v02.api.letsencrypt.org/directory` (commented out) | compose and `deploy/` |
| `DOCUP_EDGE_DRIVER` | `caddy-intercept` | `config/docup.php` |
| `DOCUP_EDGE_EPOCH_FEED_SECONDS` | *empty* (commented out) | `config/docup.php` |
| `DOCUP_EDGE_MAX_THREADS` | `64` (commented out) | compose and `deploy/` |
| `DOCUP_EGRESS_ALLOWLIST` | `/app/deploy/egress-allowlist.conf` (commented out) | `config/builds.php` |
| `DOCUP_ENFORCEMENT_TIER` | `a` (commented out) | `config/docup.php` |
| `DOCUP_GC_AGE_FLOOR_HOURS` | `24` | `config/artifacts.php` |
| `DOCUP_GC_MARK_DWELL_HOURS` | `24` | `config/artifacts.php` |
| `DOCUP_GOVERNOR_THRESHOLD` | `25` (commented out) | `config/builds.php` |
| `DOCUP_HTTPS_PORT` | `8443` | compose and `deploy/` |
| `DOCUP_HTTP_PORT` | `8080` | `config/app.php`, `config/tls.php` |
| `DOCUP_IMAGE_FETCH` | `docup/fetch:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_FETCH_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_MDBOOK` | `docup/build-mdbook:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_MDBOOK_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_MKDOCS` | `docup/build-mkdocs:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_MKDOCS_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_NODE` | `docup/build-node:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_NODE_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_SPHINX` | `docup/build-sphinx:1` (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_SPHINX_DIGEST` | *empty* (commented out) | `config/builds.php` |
| `DOCUP_IMAGE_WARDEN` | `docup/warden:1` (commented out) | `config/builds.php` |
| `DOCUP_INGRESS_ADDRESSES` | *empty* | `config/domains.php` |
| `DOCUP_INVITATION_RETENTION_DAYS` | `30` (commented out) | `config/retention.php` |
| `DOCUP_LIMIT_API_REFUSED` | `30` (commented out) | `config/docup.php` |
| `DOCUP_LIMIT_MCP_ANONYMOUS` | `60` (commented out) | `config/docup.php` |
| `DOCUP_LIMIT_MCP_CLIENT` | `1200` (commented out) | `config/docup.php` |
| `DOCUP_LIMIT_MCP_PRINCIPAL` | `120` (commented out) | `config/docup.php` |
| `DOCUP_LIMIT_OAUTH_AUTHORIZE` | `30` (commented out) | `config/docup.php` |
| `DOCUP_LIMIT_OAUTH_TOKEN` | `60` (commented out) | `config/docup.php` |
| `DOCUP_LIMIT_OAUTH_TOKEN_CLIENT` | `120` (commented out) | `config/docup.php` |
| `DOCUP_LIMIT_READER_SIGN_IN` | `60` (commented out) | `config/docup.php` |
| `DOCUP_LOG_FORMAT` | `json` | `config/docup.php` |
| `DOCUP_LOG_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_MAINTENANCE_WINDOW` | *empty* | `config/docup.php` |
| `DOCUP_MAINTENANCE_WINDOW_MINUTES` | `120` | `config/docup.php` |
| `DOCUP_MANIFEST_REVISIONS` | `20` (commented out) | `config/retention.php` |
| `DOCUP_MCP_ANONYMOUS` | `false` | `config/docup.php` |
| `DOCUP_MCP_ENABLED` | `false` | `config/docup.php` |
| `DOCUP_MCP_ORIGINS` | *empty* | `config/docup.php` |
| `DOCUP_MEILISEARCH_INDEX` | `docup_search` | `config/docup.php` |
| `DOCUP_MEILISEARCH_KEY` | *empty* | `config/docup.php` |
| `DOCUP_MEILISEARCH_TIMEOUT` | `5` | `config/docup.php` |
| `DOCUP_MEILISEARCH_URL` | *empty* | `config/docup.php` |
| `DOCUP_METRICS_TOKEN` | *empty* | `config/docup.php` |
| `DOCUP_MFA_REQUIRED` | `false` (commented out) | `config/docup.php` |
| `DOCUP_NOTIFICATION_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_OPENAPI_MAX_DEPTH` | `128` (commented out) | `config/artifacts.php` |
| `DOCUP_OPENAPI_MAX_FILES` | `200` (commented out) | `config/artifacts.php` |
| `DOCUP_OPENAPI_MAX_FILE_BYTES` | `16777216` (commented out) | `config/artifacts.php` |
| `DOCUP_OPENAPI_MAX_TOTAL_BYTES` | `67108864` (commented out) | `config/artifacts.php` |
| `DOCUP_OPENAPI_MEMORY_MB` | `384` (commented out) | `config/artifacts.php` |
| `DOCUP_PERMITTED_AUTH_TYPES` | *empty* | `config/docup.php` |
| `DOCUP_POLL_BATCH_SIZE` | `50` (commented out) | `config/webhooks.php` |
| `DOCUP_POLL_INTERVAL_MINUTES` | `15` (commented out) | `config/webhooks.php` |
| `DOCUP_PREVIEW_APEX` | `docup-previews.localhost` | `config/docup.php` |
| `DOCUP_PREVIEW_ARTIFACT_DAYS` | `7` (commented out) | `config/retention.php` |
| `DOCUP_PREVIEW_IDLE_DAYS` | `30` (commented out) | `config/retention.php` |
| `DOCUP_PROXY_PORT` | `3128` (commented out) | `config/builds.php` |
| `DOCUP_PUBLIC_SUFFIXES` | *empty* | `config/tls.php` |
| `DOCUP_QUARANTINE_GRACE_DAYS` | `14` | `config/retention.php` |
| `DOCUP_QUOTA_DOMAINS_PER_PROJECT` | *empty* (commented out) | `config/artifacts.php` |
| `DOCUP_QUOTA_ORG_ARTIFACT_BYTES` | *empty* (commented out) | `config/artifacts.php` |
| `DOCUP_QUOTA_PROJECTS_PER_ORGANISATION` | *empty* (commented out) | `config/artifacts.php` |
| `DOCUP_QUOTA_REDIRECTS_PER_PROJECT` | `200` (commented out) | `config/artifacts.php` |
| `DOCUP_QUOTA_VERSIONS_PER_PROJECT` | *empty* (commented out) | `config/artifacts.php` |
| `DOCUP_RECOVERY_WINDOW_DAYS` | `30` (commented out) | `config/retention.php` |
| `DOCUP_REDIRECT_REGEX` | `true` (commented out) | `config/redirects.php` |
| `DOCUP_RTD_TOKEN` | *empty* | `config/docup.php` |
| `DOCUP_RUNNER_SPOOL` | `/var/lib/docup/spool` (commented out) | `config/builds.php` |
| `DOCUP_SANDBOX_EGRESS` | `allowlist` | `config/builds.php` |
| `DOCUP_SANDBOX_NETWORK` | `docup_sandboxes` (commented out) | `config/builds.php` |
| `DOCUP_SEARCH_CONCURRENCY` | `8` | `config/docup.php` |
| `DOCUP_SEARCH_DRIVER` | `mysql_fulltext` | `config/docup.php` |
| `DOCUP_SEARCH_QUERY_RETENTION_DAYS` | `90` (commented out) | `config/retention.php` |
| `DOCUP_SECURITY_CONTACT` | *empty* (commented out) | `config/docup.php` |
| `DOCUP_SECURITY_EVENT_RETENTION_DAYS` | `7` (commented out) | `config/retention.php` |
| `DOCUP_SECURITY_TXT_EXPIRES` | *empty* (commented out) | `config/docup.php` |
| `DOCUP_SELF_TEST_URL` | `https://pypi.org/simple/` (commented out) | `config/builds.php` |
| `DOCUP_SENTRY_BROWSER_DSN` | *empty* | `config/docup.php` |
| `DOCUP_SENTRY_DSN` | *empty* | `config/sentry.php` |
| `DOCUP_SENTRY_ENVIRONMENT` | *empty* | `config/sentry.php` |
| `DOCUP_SOFT_LANDING_SECONDS` | `300` (commented out) | `config/artifacts.php` |
| `DOCUP_TELEMETRY` | `false` | `config/docup.php` |
| `DOCUP_TELEMETRY_ENDPOINT` | *empty* | `config/docup.php` |
| `DOCUP_THEME_ASSET_ROOT` | `/app/storage/app/private/theme-assets` (commented out) | `config/filesystems.php` |
| `DOCUP_TLS_CERTIFICATE_ENDPOINT` | `http://127.0.0.1/_/edge/certificate` | `config/tls.php` |
| `DOCUP_TLS_PERMISSION_ENDPOINT` | `http://127.0.0.1/_/edge/tls-permission` | `config/tls.php` |
| `DOCUP_TRUSTED_PROXIES` | *empty* | `config/docup.php` |
| `DOCUP_UNSAFE_SINGLE_ORIGIN` | `false` | `config/docup.php` |
| `DOCUP_VARIABLE_MAX_BYTES` | `4096` | `config/builds.php` |
| `DOCUP_WEBHOOK_DELIVERY_RETENTION_DAYS` | `30` (commented out) | `config/retention.php` |
| `DOCUP_WEBHOOK_MAX_BODY_BYTES` | `26214400` (commented out) | `config/webhooks.php` |
| `DOCUP_WORKSPACE_ROOT` | `/var/lib/docup/workspaces` | `config/builds.php` |

<!-- END GENERATED: configuration-reference -->

## Next steps

- [Install DocUp](installing.md): set the hostnames, keys and passwords for a
  new installation.
- [Unsafe modes](operations.md#unsafe-modes): the settings that remove a
  protection, and what each one costs.
- [Command line](cli.md): the commands that read and check these settings.
