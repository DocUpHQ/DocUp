# Command line

Every task an operator can do from a shell is a `docup:` command. This page
explains how to run them, what DocUp promises about them, and lists every
command.

## Run a command

There is no `docup` program on the host. Every command is an Artisan command
that runs in the application container:

```bash
docker compose exec app php artisan docup:doctor --json
```

To see a command's options, run it with `--help`, such as
`docker compose exec app php artisan docup:backup --help`.

## What DocUp promises

🛑 **The command line is a public interface.** People put these commands in
cron jobs, systemd units, Ansible playbooks and runbooks that nobody rereads.
So, within a major version:

1. **A command's name does not change.** If a command is renamed, the old
   name keeps working and says what to use instead.
2. **An option is not removed or given a new meaning.** New options have
   defaults that keep the previous behaviour.
3. **`--json` output is a contract.** Keys are added, never removed or
   repurposed. Parse it by key, and ignore keys you do not recognise.
4. **Exit codes are part of the interface.** `0` is success, and anything
   else is failure. A command that finds a problem it was asked to look for,
   such as a stale generated file or a failed mail check, exits with a
   non-zero code, so you can use it as a check in a script.
5. **Human output is not a contract.** The tables, colours and wording of the
   default output change whenever they can be made clearer. If you parse
   output, use `--json`.

Nothing else is promised. In particular, the order of rows in human output,
the wording of a warning and whether a progress bar appears can all change.

## Commands that read, write or check

Commands come in three kinds:

- **Read**: reports something and changes nothing. Every read command
  offers `--json`.
- **Write**: changes something. It may offer `--json`, to describe what it
  did.
- **Check**: answers with its exit code alone, such as `--check` on a command
  that compares generated files. A check offers no `--json`, because the exit
  code is the whole answer.

## Every command

This table lists every `docup:` command, generated from the application's own
list of commands, so it cannot miss one.

<!-- BEGIN GENERATED: command-inventory -->

| Command | What it does | `--json` |
|---|---|---|
| `docup:agents` | Show or set whether AI agents may read an organisation's or a project's documentation | yes |
| `docup:agents:clients` | Show or change which AI applications an organisation allows, and what is connected | yes |
| `docup:ai-crawlers` | Show or set which AI crawlers a project's robots.txt asks to stay away | yes |
| `docup:analytics-retention` | Purge expired analytics rollups and destroy rotated visitor salts | yes |
| `docup:api-references:renderer` | List or choose the viewer that draws a project's API references | yes |
| `docup:asvs` | Check the ASVS 5.0.0 self-assessment against the standard and the test suite | yes |
| `docup:audit:anchor` | Write daily signed anchors over the audit chains | yes |
| `docup:audit:export` | Export the audit log as NDJSON | no — writes |
| `docup:audit:verify` | Verify the audit hash chains and daily anchors | yes |
| `docup:auth:create` | Create an authentication binding for a project, an organisation or the installation, in draft | yes |
| `docup:auth:delete` | Delete an authentication binding nothing depends on | no — writes |
| `docup:auth:list` | List every authentication binding, its state and its warnings | yes |
| `docup:auth:map-group` | Map a sign-in provider's group to a reader group or a dashboard role, list mappings, or remove one | no — writes |
| `docup:auth:probe` | Probe authentication bindings and record the verdict | yes |
| `docup:auth:test-login` | Run a binding's human test login: print the address to open, or check a credential | yes |
| `docup:auth:transition` | Move an authentication binding to another state | no — writes |
| `docup:backup` | Write a backup: artifacts, then the database, with a manifest | yes |
| `docup:branding-reference` | Generate the api_only reference payload and its rendered chrome | gate — exit code |
| `docup:branding-sync` | Record the theme token registry in token_definitions | gate — exit code |
| `docup:builds:settle-lost` | Fail the builds whose worker is gone, so that their versions can be built again. | no — writes |
| `docup:classify` | Check that every database column carries a data classification | yes |
| `docup:containment` | Plan and record the private-asset containment self-test | yes |
| `docup:development-services` | Look for MailPit and phpMyAdmin, which production refuses to serve beside | no — writes |
| `docup:docs:render` | Render the generated blocks of DocUp's own documentation | gate — exit code |
| `docup:doctor` | Check this installation for misconfiguration | yes |
| `docup:dogfood` | Compose DocUp's own manual from its three documentation repositories | no — writes |
| `docup:domains:hsts` | Set a custom domain's HSTS policy | yes |
| `docup:domains:tls-mode` | Set where a custom domain's TLS ends | yes |
| `docup:domains:verify` | Re-verify custom domains' DNS proof | yes |
| `docup:dsar:export` | Export every personal-data column held about one subject | yes |
| `docup:erase` | Erase one subject's platform personal data, leaving the audit chain verifiable | yes |
| `docup:error-reporting:test` | Send a test event to the Sentry project in DOCUP_SENTRY_DSN | yes |
| `docup:export` | Export a portable bundle or a static HTML tree | yes |
| `docup:generated-files` | Rebuild robots.txt, sitemap.xml, llms.txt and llms-full.txt for every domain mount | no — writes |
| `docup:import` | Import a portable bundle, re-keying identifiers that are already taken | yes |
| `docup:import:rtd` | Import a Read the Docs project, keeping its URLs | yes |
| `docup:install` | Prepare this installation for first use | no — writes |
| `docup:keys:export` | Export the operator-held keys for escrow | yes |
| `docup:keys:rotate` | Re-wrap every sealed data key under the current APP_KEY | yes |
| `docup:limits` | Show the limits on AI agents' requests, or set one organisation's own | yes |
| `docup:maintenance` | Take the dashboard down while documentation keeps serving | yes |
| `docup:mcp` | Show or set MCP for the whole installation, and block AI applications | yes |
| `docup:notifications:bounces` | List the addresses that bounced, or send to one of them again | yes |
| `docup:notifications:digest` | Send the notification digests that are due | yes |
| `docup:organisations:create` | Create an organisation and its first administrator | yes |
| `docup:organisations:delete` | Delete an organisation: hostnames quarantined, certificates revoked, search purged | no — writes |
| `docup:organisations:inheritance-approval` | Require a second approver for role-inheritance changes | no — writes |
| `docup:partitions:maintain` | Keep the partition horizon ahead of now, retire the audit log past retention, and alert when either cannot | yes |
| `docup:perf:measure` | Measure the resolution, authorisation, search, manifest, permission and agent budgets at seeded scale | yes |
| `docup:perf:seed` | Seed the measurement scale: 500 projects, 10,000 versions, 2,000 domains | no — writes |
| `docup:policy:create` | Give a project a reader policy | no — writes |
| `docup:policy:lint` | Re-validate every reader access rule and alert on reachability changes | yes |
| `docup:policy:rule-add` | Add a rule to a project's reader policy | yes |
| `docup:policy:rule-remove` | Remove a rule from a project's reader policy | no — writes |
| `docup:policy:show` | Show a project's reader policy and rules | yes |
| `docup:previews:purge` | Discard the artifacts of previews closed more than 7 days ago | yes |
| `docup:projects:delete` | Delete a project: slug reserved, hostnames quarantined, certificates revoked, search purged | no — writes |
| `docup:projects:inheritance` | Opt a project out of organisation role inheritance, or back in | no — writes |
| `docup:purge` | Hard-purge deleted rows past their recovery window, and sweep the retention classes this job owns | yes |
| `docup:readers:maintain` | Sweep expired reader sessions and handoff codes, and advance the grant key rotation | no — writes |
| `docup:readers:revoke` | End reader sessions now: every one on a project, every one a reader holds, or every one a dashboard user holds | no — writes |
| `docup:readers:rotate` | Advance the Ed25519 grant signing key rotation by one state | yes |
| `docup:reingest-chrome` | Re-apply the reader chrome to artifacts stamped with an older injector | no — writes |
| `docup:repositories:poll` | Advertise refs for repositories with no working webhook | yes |
| `docup:restore` | Restore a backup, pre-flight checks first | yes |
| `docup:retention:report` | Report the retention table: what is in force, who enforces it, and what it may be set to | yes |
| `docup:roles:assign` | Grant a role to an existing account | yes |
| `docup:roles:list` | List role assignments | yes |
| `docup:roles:revoke` | Revoke a directly held role | no — writes |
| `docup:runner` | Run build containers from the spool. Holds the runtime socket; holds no credentials. | no — writes |
| `docup:schedules:run` | Fire the build schedules that are due | yes |
| `docup:search-index` | Index the default, stable and latest versions of every project for search | no — writes |
| `docup:search-retention` | Sweep orphaned search document generations and report reclaimable space | yes |
| `docup:share-links:issue` | Issue a share link or reader token, printing its secret once | yes |
| `docup:share-links:list` | List a project's share links and reader tokens | yes |
| `docup:share-links:revoke` | Revoke a share link or reader token | no — writes |
| `docup:telemetry` | Show, or send, the telemetry payload | yes |
| `docup:tls:account` | Register an ACME account and seal its key | no — writes |
| `docup:tls:certificate` | Obtain or import a certificate and serve it from the database | no — writes |
| `docup:tls:probe` | Handshake with every serving domain and record expiry, issuer and error | yes |
| `docup:tls:renew` | Renew certificates DocUp obtained over ACME once two thirds of their life has passed | no — writes |
| `docup:tokens:create` | Mint an API token for a person, printing it once | yes |
| `docup:unsafe:report` | Report the unsafe-modes registry and audit any change of posture | yes |
| `docup:upgrade` | Check and run a release upgrade | yes |
| `docup:users:invite` | Invite a person with a role and print the link to accept it | yes |
| `docup:users:reset-two-step` | Remove an account's two-step sign-in so its owner can set it up again | no — writes |
| `docup:users:sign-out` | End every dashboard and documentation session one person holds | no — writes |
| `docup:webhooks:deliver` | Dispatch the webhook deliveries that are due | yes |
| `docup:webhooks:prune` | Remove webhook deliveries past their retention period | yes |

<!-- END GENERATED: command-inventory -->

## Scheduling

DocUp's own scheduler already runs everything that has to happen on a
schedule. The `scheduler` service in `compose.yaml` runs
`php artisan schedule:work`, so you need nothing in cron for it.

🛑 Do not add Laravel's usual `schedule:run` cron line as well. On the host,
it fails, because the host has no PHP and no DocUp. Run inside a container with
`docker compose exec`, it runs every task a second time, beside the
`scheduler` service.

The one cron job an operator does need is a backup, which DocUp deliberately
does not schedule for you. [Back up and restore](backup.md#schedule-backups) shows
the cron line.

## Next steps

- [Running DocUp](operations.md): what the scheduler runs, and what stops if
  it does not.
- [Configuration reference](configuration.md): the settings these commands
  read.
- [Back up and restore](backup.md): the commands for backups.
