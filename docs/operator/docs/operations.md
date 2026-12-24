# Running DocUp

What keeps a DocUp installation healthy day to day: the services that must run,
the settings that weaken a protection, maintenance mode, and what a second host
would need.

[Monitoring](monitoring.md) covers metrics and logs, and [Storage, quotas and
retention](storage.md) covers disk space.

## The services that must run

| Service | What stops if it is not running |
|---|---|
| `worker` | Builds never start, and the queue grows without anyone noticing. |
| `scheduler` | The daily signature on the audit log, and the removal of old data, never run. |
| `runner` | Builds are accepted and never run. It exists only [with building on](installing.md#building-from-repositories). |

The scheduler is the service people forget, and forgetting it is costly. The audit log's daily
signature is what lets you prove later that nobody changed the log, and only
`docup:doctor` notices when it is missing.

A scheduler that runs can still do nothing. Its container says `healthy` when
DocUp starts, whether or not the jobs succeed. The **Scheduled jobs** line of
`docup:doctor` says when one last succeeded, and names each job that has failed
three times in a row. It fails after ten minutes without a success. Read
`docker compose logs scheduler` for the reason, then start it again:

```bash
docker compose restart scheduler
```

🛑 The scheduler also runs `docup:readers:maintain`, which retires grant keys
when their time is up. Without the scheduler, a retired key stays published for
ever: nothing breaks, but a key rotation you thought was finished is not. [Who
can read your documentation](access.md#rotate-the-grant-keys) describes the key
states.

## The build sandbox

This applies only with building on. 🛑 It is off as shipped, and no repository
code runs. [Install DocUp](installing.md#building-from-repositories) explains
what turning it on allows: the service that starts builds can control the whole
host.

Every build runs in a container with no route to the database, no route to
another build, and internet access only through a proxy that allows listed
hosts. The runner refuses to start if a build container could reach the
database. That check is a real connection attempt from inside a sandbox, not a
reading of the configuration, because a network rule that failed to apply looks
exactly like one that works.

Each build gets:

- **A checkout DocUp made**, with no repository code running during it, and the
  repository's credential passed in a way that never appears in an argument list
  or an environment variable.
- **A fixed command template**, so a repository's configuration can supply
  values, but never commands.
- **Fixed limits** on running time, memory, disk and log size. The disk limit is
  `DOCUP_BUILD_DISK_MB`. It counts what a build writes and what it tries to hide:
  deleted files it still has open, files full of holes, and empty files, each of
  which counts as 4 KB. A build that passes the limit fails with
  `resource.disk_quota_exceeded`, although its own commands succeeded.

🛑 **Nothing that belongs to one project reaches a build**: no project setting,
secret, theme value, address or mount path. That is what lets three projects
share one build of one component, and a test enforces it.

## How many builds run at once

The shipped stack has one `worker`, so builds run one at a time. If you add
workers, a build waits in the queue until there is a slot for it:

- `DOCUP_ADMISSION_SLOTS` is how many builds run at once across the
  installation. The default is 4.
- `DOCUP_ADMISSION_ORG_SLOTS` is how many of those one organisation may have.
  The default is 2.
- `DOCUP_ADMISSION` is `simple`, first come first served, or `fair`, which takes
  builds from each organisation in turn so one organisation's fifty builds do
  not hold up everyone else's.

A waiting build says so in its log and shows its place in the queue. It can be
cancelled while it waits. If it waits longer than the longest a build can run,
it fails with `conflict.queued_behind_capacity` and can be started again.

When a build finishes, however it ends, the runner removes its checkout from the
host. Once an hour it also removes any checkout older than the longest build,
which is what a worker that stopped mid-build leaves behind.

## When a build loses its worker

The `worker` waits for the build it is on. If the host restarts, or the worker is
stopped before the build ends, nothing finishes that build. The scheduler looks
for such builds every minute and marks them failed, with `infra.runner_lost`. It
waits a few minutes first, and up to half an hour for a build that was being
stored. The version can then be built again: select **Build now**, or push.

To look at once, which is safe while other builds run:

```bash
docker compose exec app php artisan docup:builds:settle-lost
```

When you upgrade or stop DocUp, `docker compose` gives the worker 10 minutes to
finish the build it is on, so the command can take that long.

## Unsafe modes

Five settings each remove a protection that the rest of DocUp relies on. They
are all listed here, and nowhere else:

<!-- BEGIN GENERATED: unsafe-modes -->

| Flag | Disables / degrades | Audit event |
|---|---|---|
| `DOCUP_UNSAFE_SINGLE_ORIGIN` | Forces every project public; disables private sharing; disables tenant CSS and tenant JS; disables shared-origin mounts | `unsafe_mode.single_origin.{enabled,disabled}` |
| `DOCUP_ACKNOWLEDGE_UNSANDBOXED` | Permits runc with open egress, which production boot otherwise refuses; leaves repository code sharing this host kernel with an unrestricted network | `unsafe_mode.acknowledge_unsandboxed.{enabled,disabled}` |
| `DOCUP_DANGEROUSLY_ALLOW_UNLISTED_AUTH_TYPES` | Permits project-scope configuration of driver types outside the allowlist | `unsafe_mode.allow_unlisted_auth_types.{enabled,disabled}` |
| `DOCUP_ALLOW_RAW_HTML_BRANDING` | Permits installation-scope raw head HTML, which is code execution | `unsafe_mode.allow_raw_html_branding.{enabled,disabled}` |
| `DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES` | Acknowledges build images that are not pinned by digest, which run whether or not it is set | `unsafe_mode.allow_unverified_build_images.{enabled,disabled}` |

<!-- END GENERATED: unsafe-modes -->

When one is set, three things happen, whether you want them or not. A banner
appears on every dashboard page, saying what is now true of the installation.
`docup:doctor` reports it, with how to close it. And the audit log records the
change.

To see the installation's state beside each one:

```bash
docker compose exec app php artisan docup:unsafe:report
```

The scheduler runs that every hour, and it is what writes the audit entry. A
setting is changed in `.env` on the host, not through DocUp, so there is no
request and no person to record. The entry says when DocUp **noticed** the
change, and a setting opened and closed again within the hour is not recorded.

🛑 A value that is neither yes nor no counts as **closed**, and `docup:doctor`
fails on it. Write `true`, `1`, `yes` or `on` to open one, and remove the line
to close it.

Some settings that weaken a protection belong to one project or component, not
to the installation. They are set where the project, component or theme is
edited, and are not settings in `.env`. No screen lists them together;
[Branding and themes](branding.md#weakening-options-in-one-place) does.

## Feature flags

A few features can be switched on or off for the installation, an organisation
or a project. The narrowest level that sets a flag wins, so a feature can be on
for one organisation and off for one of its projects.

| Flag | What it does | Levels | Default |
|---|---|---|---|
| `telemetry` | Sends DocUp's makers a summary of the installation | Installation | Off |
| `advisory_check` | Checks for DocUp security advisories | Installation | Off |
| `analytics` | Records page-view totals | Installation and project | Off |

Analytics has its own switches and consent rules, so the flag hands that
decision to them, as [Analytics and page feedback](analytics.md) describes.

The audit log records every change to a flag. A change made through DocUp is
recorded in the same transaction as the change. A setting in `.env`, such as
`DOCUP_TELEMETRY`, is checked by the scheduler every hour, and a change is
recorded within the hour. Setting a flag to the value it already has records
nothing.

🛑 **No security control sits behind a flag that defaults to open**, and
`docup:doctor` fails if one does. Each flag declares whether it controls a
protection, and which of its values leaves the protection off, and DocUp refuses
a flag whose default is that value.

## Maintenance mode

Take the dashboard down, and keep the documentation serving:

```bash
docker compose exec app php artisan docup:maintenance on --reason="Upgrading to 1.4.0" --retry-after=900
```

The dashboard and the API answer `503`, with a `Retry-After` header. Published
documentation keeps serving.

| | During maintenance |
|---|---|
| Published documentation on every documentation host | Serving |
| `/.well-known/acme-challenge/*` | Serving, so certificates still renew |
| The theme stylesheet and the asset host | Serving |
| `/_/health`, `/_/health/ready` and `/_/health/self-test` | Answering |
| `/metrics` | Answering |
| The dashboard | `503` |
| `/api/v3` | `503`, as JSON |

The health endpoints keep answering on purpose. A container orchestrator that
got a `503` from a health check would restart the container, in the middle of
the migration you turned maintenance mode on for. And `/_/health/self-test` is
how you tell whether the upgrade worked, so it must answer while you are still
in maintenance.

To check the state, or to end maintenance:

```bash
docker compose exec app php artisan docup:maintenance
docker compose exec app php artisan docup:maintenance off
```

`--json` gives the state for a script.

!!! warning "Do not use `php artisan down`"

    🛑 Laravel's own maintenance mode answers `503` for everything, the
    documentation included. Using the familiar command turns an upgrade into a
    documentation outage, and looks as if it worked, because the dashboard is
    indeed down.

Maintenance mode is a file, `storage/framework/docup-maintenance.json`, not a
database row or a cache entry, because it must work while the database schema
is half-changed and the cache might not be working. If the file exists but
cannot be read, the dashboard stays **down**: the file's existence is the
signal. A `503` is never cached, so the dashboard comes back for everyone as
soon as you end maintenance.

## The maintenance window

Two maintenance jobs lock a table, so they need your permission: repairing the
partition layout, and reclaiming space in the search index. [Storage, quotas and
retention](storage.md#partitions) explains the first, and
[Search](search.md#reclaim-index-space) the second.

Neither runs on a schedule until you name a weekly window:

```dotenv
DOCUP_MAINTENANCE_WINDOW=sun 04:00
DOCUP_MAINTENANCE_WINDOW_MINUTES=120
```

Give a three-letter day and a 24-hour **UTC** time. DocUp treats anything it
cannot read as no window at all, rather than guessing, so check
`docup:doctor` after you set it:

```text
ok    Maintenance window    weekly window at Sun 04:00 UTC for 120 minutes
```

Both jobs run when the window opens. The nightly partition job, at 02:40 UTC,
also repairs the layout when that time falls inside your window. A window may
run past midnight: `sat 23:00` for 120 minutes is still open at 00:30 on
Sunday.

🛑 Maintenance mode counts as a window too. While the dashboard is down, the
partition job repairs the layout on its next run, rather than waiting for the
next window.

## More than one host

One host running `docker compose` is the supported setup, and nothing else has
been tested. This is what a second host would need. Each line is either already
true of DocUp or something you would have to provide. None of it has been tried,
so treat it as a list of preconditions, not as instructions.

| Precondition | Why | Where DocUp stands |
|---|---|---|
| Shared artifact storage | Every replica serves the same artifacts and writes the same publish pointers. A per-host directory serves whatever that host happened to ingest. | `DOCUP_ARTIFACT_DRIVER=s3` is built. With `local`, the directory has to be a volume every host mounts read-write. |
| One database, one Valkey | Sessions, the queue, the cache and the scheduler's locks all live there, and a replica with its own copy keeps its own idea of who is signed in. | `compose.yaml` keeps sessions and the queue in the database (`SESSION_DRIVER`, `QUEUE_CONNECTION`) and the cache in Valkey (`CACHE_STORE`), so they are shared as long as every host points at the same two. |
| One scheduler run per task | A sweep that runs on two hosts at once double-sends notifications and writes the same audit anchors twice. | Every scheduled task in `routes/console.php` carries `onOneServer()`, which takes a lock in the shared cache store. Running the scheduler on every host is safe for that reason, and only while the cache store is shared. |
| Exactly one runtime-socket holder per build host | With building on, the `runner` service mounts the container runtime's socket, and the build sandbox's guarantees assume one process on that host starts build containers. | Run one `runner` per build host. Scale out by adding build hosts, not by adding runners on one host. |
| Encrypted links between hosts | On one host, the links to the database, Valkey and the search engine never leave the machine. Across hosts they carry sessions, password hashes and documentation in the clear unless you encrypt them. | The database: set `MYSQL_ATTR_SSL_CA` to the path of the CA certificate inside the container, and mount the file there. `docup:doctor` reports whether the link is encrypted. Valkey and the search engine have no TLS setting in DocUp, so keep them on the application's host, or put an encrypted tunnel you provide between the hosts. |
| Shared certificate storage for the edge | A certificate the proxy obtained on one host is not on the others. No maintained first-party SQL storage module exists for the edge's own certificate store. | Use an RWX volume or an object store for the proxy's storage, or serve certificates from the database (`docup:tls:certificate`), which every replica already reads at handshake. |

No host keeps its own record of who can read what. Every request is decided
against the shared database, so a reader you sign out is refused by every host
on their next request.

The last row is the one most likely to fail without anyone noticing. Each host
can still obtain certificates on demand, which makes it look healthy. In fact,
each host spends the certificate authority's rate limit on its own copy of each
custom domain's certificate.

## When DocUp is down

This manual builds with plain MkDocs, with no DocUp involved, so you can read it
while DocUp is down. From the repository's root:

```bash
mkdocs build -f mkdocs.yml
```

That builds all three guides as one site, in `site/`.

## Delete an organisation

To remove a tenant, run `docup:organisations:delete` as a person who holds
`organisation.delete`, such as one of its administrators:

```bash
docker compose exec app php artisan docup:organisations:delete acme --as admin@example.com
```

DocUp says what deletion does and asks before it does it. Every hostname the
organisation's projects mount goes into a 90-day tombstone, so no other
organisation can claim it while its DNS may still point here, and its
certificates are revoked. Its pages leave search. The organisation can be
restored for 30 days, and is then purged. The audit log records the deletion.

Do not delete an organisation's rows yourself. That skips the tombstones, the
revocation and the audit event.

## Next steps

- [Monitoring](monitoring.md): metrics, alerts and logs.
- [Upgrade DocUp](upgrading.md): when to use maintenance mode.
- [Incident runbooks](incidents.md): what to do during a flood of requests, or
  when certificates stop being issued.
