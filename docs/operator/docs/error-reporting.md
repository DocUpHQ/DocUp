# Report errors to Sentry

Send DocUp's unhandled errors to a Sentry project, so you hear about a failure
without reading the logs. This is off until you set a DSN, and DocUp removes
credentials and personal data from each report before it leaves.

Errors still go to the logs and to `/metrics` as before. Sentry adds an alert
and a place to see each error once; it replaces neither. See
[Monitoring](monitoring.md) for those.

## Before you begin

- A Sentry project for DocUp's server errors. On sentry.io or a Sentry you host
  yourself, a **PHP** or **Laravel** project.
- Its DSN, from the project's **Settings** > **Client Keys (DSN)** page. It
  looks like `https://<key>@o123456.ingest.sentry.io/4507654321`.
- Access to DocUp's `.env` file and the right to restart it.

## Turn on error reporting

1. Copy the DSN from the project's **Client Keys (DSN)** page.

2. Add it to `.env`:

    ```dotenv
    DOCUP_SENTRY_DSN=https://<key>@o123456.ingest.sentry.io/4507654321
    ```

3. Optional: name this installation in Sentry, so you can tell production from
   staging. Empty means DocUp's `APP_ENV`.

    ```dotenv
    DOCUP_SENTRY_ENVIRONMENT=production
    ```

4. Apply the change:

    ```bash
    docker compose up -d
    ```

The web app, the queue worker and the scheduler all read the same settings, so
errors from all three now reach Sentry.

## Check that it works

1. Run the health check:

    ```bash
    docker compose exec app php artisan docup:doctor
    ```

    The **Error reporting** row says `on: unhandled errors are sent to` and the
    host from your DSN.

2. Send a test event:

    ```bash
    docker compose exec app php artisan docup:error-reporting:test
    ```

    It prints `sent` and an event ID.

3. In Sentry, open the project's **Issues**. Within a minute it shows
   `DocUp error reporting test, sent by docup:error-reporting:test`.

The test event takes the same path a real error does, so seeing it in Sentry
shows real errors will arrive too. Use this command rather than Sentry's own
`sentry:test`, which builds a separate client and skips DocUp's cleaning.

## What DocUp sends, and what it never sends

Each report holds:

- the error's type, its message and its stack trace, with a few lines of
  source code around each frame (DocUp's and its libraries', all of it
  published);
- for a web request, its method, its host and the **route** it matched, such
  as `/invitations/{code}`, never the address the browser asked for;
- the request identifier, so you can find the matching lines in DocUp's logs
  (see [Follow one request through DocUp](monitoring.md#follow-one-request-through-docup));
- DocUp's release, the environment name, the server's hostname, and the PHP
  packages installed with their versions.

DocUp never sends:

- credentials of any kind: passwords, API and provider tokens, share-link
  tokens, invitation and reset codes, `Authorization` headers, private keys;
- email addresses, which are replaced with `[email]`;
- query strings, cookies, request bodies or form values;
- IP addresses, user agents or who was signed in;
- the values a function was called with.

DocUp removes these before the report leaves the server, using the same
redaction as its logs, plus the email and address rules above. The rules hold
whatever else you set.

Only errors are sent. DocUp turns off Sentry's performance tracing, profiling,
log forwarding and metrics.

🛑 The pages readers see never load Sentry. Only DocUp's own server, and the
dashboard if you choose the next section, report to it.

## Report the dashboard's browser errors too

The dashboard is the set of pages people sign in to. Errors in its pages happen
in people's browsers, which the server-side setting can't see. Reporting them
is a separate choice, because the reports come from your users' browsers rather
than from your server.

1. In Sentry, create a second project for them, a **Vue** project, and copy its
   DSN. You can use the server's DSN instead, if you want both kinds of error
   in one project.

2. Add it to `.env`, then run `docker compose up -d`:

    ```dotenv
    DOCUP_SENTRY_BROWSER_DSN=https://<key>@o123456.ingest.sentry.io/4507654322
    ```

`docup:doctor`'s **Browser error reporting** row then says `on`, and names the
host.

With it set, the dashboard downloads Sentry's script and allows Sentry's host
in its Content-Security-Policy, for sending only. Each report names the
dashboard screen, such as `Organisations/Members`, never its address. It holds
no user, no click or navigation history, no form value and no page data. With
it empty, the dashboard loads no Sentry code at all.

## Turn error reporting off

Remove the DSN, or leave it empty, then run `docker compose up -d`:

```dotenv
DOCUP_SENTRY_DSN=
DOCUP_SENTRY_BROWSER_DSN=
```

DocUp stops sending at once. Reports already in Sentry stay there; delete them
in Sentry if you need to.

## Limitations

- Sentry can only receive reports DocUp could send. If Sentry is down or
  unreachable, those errors reach the logs only; DocUp doesn't queue them for
  later.
- Sending gives up after two seconds, so an unreachable Sentry adds at most two
  seconds to a request that has already failed.
- DocUp doesn't create Sentry projects for you. That would mean storing a
  Sentry administrator token in DocUp.
- A self-hosted Sentry on a private address works: the DSN is your own setting,
  and DocUp sends to it directly.

## Troubleshooting

### No errors arrive in Sentry

Run `docker compose exec app php artisan docup:doctor` and read the **Error
reporting** row:

- `off`: `DOCUP_SENTRY_DSN` is empty in the environment DocUp started with. Set
  it, then run `docker compose up -d`.
- `is not a Sentry DSN DocUp can send to`: copy the DSN again from **Client Keys
  (DSN)**. It must start with `https://` or `http://` and include the key before
  the `@`.
- `nothing answers at`: see the next entry.

If the row says `on`, run `docup:error-reporting:test` and check the project's
**Issues**, including its filters for environment and release.

### Doctor says nothing answers at the Sentry host

DocUp's server can't reach that host. Check that the server can resolve the
host's name and that outgoing HTTPS is allowed to it from the container
network. For a self-hosted Sentry, check that it is running.

### The dashboard's errors don't arrive

Check that **Browser error reporting** in `docup:doctor` says `on`. Then open
the dashboard in a browser, open the developer tools' **Network** tab, and look
for requests to your Sentry host when an error happens. A browser extension
that blocks trackers often blocks Sentry too.

## Related tasks

- [Monitoring](monitoring.md): metrics, logs and the request identifier.
- [Data protection and retention](data-protection.md): everything DocUp can send
  to anyone, and how to turn it off.
- [Configuration reference](configuration.md): every setting, with its default.
