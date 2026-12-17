# The command line

Everything DocUp can be told to do from a shell is here. This page is the
inventory, and the table below is generated from the application's own command
registry — so a command that exists and is missing from this page fails CI
rather than going unmentioned.

```bash
# Inside the application container
php artisan docup:doctor --json
```

## The stability promise

🛑 **The CLI is a public interface.** People put these commands in cron, in
systemd units, in Ansible playbooks and in runbooks that nobody rereads. So:

1. **A command's name does not change** inside a major version. If a command is
   renamed, the old name keeps working and says what to use instead.
2. **An option is not removed or given a new meaning** inside a major version.
   New options are added with defaults that preserve the previous behaviour.
3. **`--json` output is a contract.** Keys are added, never removed or
   repurposed, inside a major version. Parse it by key and ignore what you do
   not recognise.
4. **Exit codes are part of the interface.** `0` is success. Non-zero is
   failure. A command that reports a problem it was *asked* to look for — a
   stale generated block, an unclassified column, a failed mail check — exits
   non-zero, because that is what makes it usable as a gate.
5. **Human output is not a contract.** The tables, colours and wording of the
   default output change whenever they can be made clearer. If you are parsing
   it, use `--json`.

Anything not on this list is not promised. In particular, the *order* of rows
in human output, the exact wording of a warning, and the presence of a
progress bar are all free to change.

## Reading versus writing

Every command that only reports offers `--json`. A command that changes
something may offer it too, and then describes what it did.

🛑 A handful of commands are **gates** rather than reads: `--check` is their
whole interface and their answer is the exit code. They do not offer `--json`
because there is nothing to parse — a stale generated block is a `1`, and a
machine asking the question wants the status, not a document.

## The inventory

<!-- BEGIN GENERATED: command-inventory -->

| Command | What it does | `--json` |
|---|---|---|
| `docup:analytics-retention` | Purge expired analytics rollups and destroy rotated visitor salts (§8.17.3, §8.17.4) | yes |
| `docup:asvs` | Check the ASVS 5.0.0 self-assessment against the standard and the test suite (SPEC 9.3.1) | yes |
| `docup:audit:anchor` | Write daily signed anchors over the audit chains (SPEC 8.22.1) | yes |
| `docup:audit:export` | Export the audit log as NDJSON (SPEC 8.22.1) | no — writes |
| `docup:audit:verify` | Verify the audit hash chains and daily anchors (SPEC 8.22.1) | yes |
| `docup:auth:create` | Create an authentication binding for a project, in draft (§8.12.2) | yes |
| `docup:auth:delete` | Delete an authentication binding nothing depends on (§8.12.2) | no — writes |
| `docup:auth:list` | List every authentication binding, its state and its warnings (§8.12.2) | yes |
| `docup:auth:probe` | Probe authentication bindings and record the verdict (§8.12.19) | yes |
| `docup:auth:test-login` | Run a binding's human test login: print the OIDC URL to open, or check a credential (§8.12.19) | yes |
| `docup:auth:transition` | Move an authentication binding to another state (§8.12.6) | no — writes |
| `docup:backup` | Write the SPEC 15.2 backup set: artifacts, then the database, with a manifest | yes |
| `docup:branding-reference` | Generate §8.14.14’s api_only reference payload and its rendered chrome | gate — exit code |
| `docup:branding-sync` | Record §8.14.1’s token registry in token_definitions (§10.7) | gate — exit code |
| `docup:classify` | Check that every database column carries a data classification (SPEC 8.22.7) | yes |
| `docup:containment` | Plan and record §8.12.22’s private-asset containment self-test | yes |
| `docup:development-services` | Look for MailPit and phpMyAdmin, which production refuses to serve beside (SPEC 8.1.3) | no — writes |
| `docup:docs:render` | Render the generated blocks of DocUp's own documentation | gate — exit code |
| `docup:doctor` | Check this installation for misconfiguration (SPEC 8.1.9) | yes |
| `docup:dogfood` | Compose DocUp's own manual from its three documentation repositories | no — writes |
| `docup:domains:verify` | Re-verify custom domains' DNS proof (§8.10.6) | yes |
| `docup:dsar:export` | Export every personal-data column held about one subject (SPEC 8.22.7) | yes |
| `docup:erase` | Erase one subject's platform personal data, leaving the audit chain verifiable (SPEC 8.22.9) | yes |
| `docup:export` | Export a portable bundle or a static HTML tree (SPEC 8.21.3, SPEC 8.21.4) | yes |
| `docup:generated-files` | Rebuild robots.txt, sitemap.xml, llms.txt and llms-full.txt for every domain mount (§8.11.6) | no — writes |
| `docup:import` | Import a portable bundle with the SPEC 8.21.3 collision policy | yes |
| `docup:import:rtd` | Import a Read the Docs project, keeping its URLs (SPEC 8.21.1) | yes |
| `docup:install` | Prepare this installation for first use (SPEC 8.1.8) | no — writes |
| `docup:keys:export` | Export the operator-held keys for escrow (SPEC 15.2) | yes |
| `docup:keys:rotate` | Re-wrap every sealed data key under the current APP_KEY (SPEC 15.2) | yes |
| `docup:maintenance` | Take the dashboard down while documentation keeps serving (SPEC 15.3) | yes |
| `docup:notifications:digest` | Send the SPEC 8.18.4 notification digests that are due | yes |
| `docup:organisations:create` | Create an organisation and its first administrator (§8.2.1) | yes |
| `docup:organisations:inheritance-approval` | Require a second approver for role-inheritance changes (§8.2.9) | no — writes |
| `docup:partitions:maintain` | Keep the partition horizon ahead of now, retire the audit log past retention, and alert when either cannot (SPEC 10.9, 8.22.1, 20.3) | yes |
| `docup:perf:measure` | Measure §9.2's resolution, authorisation, search, manifest and permission budgets at seeded scale | yes |
| `docup:perf:seed` | Seed §9.2's measurement scale: 500 projects, 10,000 versions, 2,000 domains | no — writes |
| `docup:policy:create` | Give a project a reader policy (§8.12.9) | no — writes |
| `docup:policy:lint` | Re-validate every reader access rule and alert on reachability changes (SPEC 8.12.22) | yes |
| `docup:policy:rule-add` | Add a rule to a project's reader policy (§8.12.9) | yes |
| `docup:policy:rule-remove` | Remove a rule from a project's reader policy (§8.12.9) | no — writes |
| `docup:policy:show` | Show a project's reader policy and rules (§8.12.9) | yes |
| `docup:previews:purge` | Discard the artifacts of previews closed more than 7 days ago (§8.20.4) | yes |
| `docup:projects:delete` | Delete a project: slug reserved, hostnames quarantined, certificates revoked, search purged (§8.2.8) | no — writes |
| `docup:projects:inheritance` | Opt a project out of organisation role inheritance, or back in (§8.2.9) | no — writes |
| `docup:purge` | Hard-purge rows past the SPEC 8.22.6 recovery window, and sweep the SPEC 20.3 classes this job owns | yes |
| `docup:readers:maintain` | Sweep expired reader sessions and handoff codes, and advance the grant key rotation | no — writes |
| `docup:readers:rotate` | Advance the Ed25519 grant signing key rotation by one state (SPEC 8.12.11) | yes |
| `docup:reingest-chrome` | Re-apply §8.15.1’s chrome tags to artifacts stamped with an older injector (§8.15.4) | no — writes |
| `docup:repositories:poll` | Advertise refs for repositories with no working webhook (SPEC 8.5.3) | yes |
| `docup:restore` | Restore a SPEC 15.2 backup, pre-flight checks first | yes |
| `docup:retention:report` | Report the SPEC 20.3 retention table: what is in force, who enforces it, and what it may be set to | yes |
| `docup:roles:assign` | Grant a role to an existing account (§8.13.1) | yes |
| `docup:roles:list` | List role assignments (§8.13.1) | yes |
| `docup:roles:revoke` | Revoke a directly held role (§8.13.1) | no — writes |
| `docup:runner` | Run build containers from the spool (SPEC 8.5.13). Holds the runtime socket; holds no credentials. | no — writes |
| `docup:schedules:run` | Fire the SPEC 8.5.3 build schedules that are due | yes |
| `docup:search-index` | Index the default, stable and latest versions of every project for §8.16 search | no — writes |
| `docup:search-retention` | Sweep orphaned search document generations and report reclaimable space (§8.16.11) | yes |
| `docup:share-links:issue` | Issue a share link or reader token, printing its secret once (§8.12.16) | yes |
| `docup:share-links:list` | List a project's share links and reader tokens (§8.12.16) | yes |
| `docup:share-links:revoke` | Revoke a share link or reader token (§8.12.16) | no — writes |
| `docup:telemetry` | Show, or send, the SPEC 8.22.12 telemetry payload | yes |
| `docup:tls:account` | Register an ACME account and seal its key (§8.10.14, §8.10.15) | no — writes |
| `docup:tls:certificate` | Obtain or import a certificate and serve it from the database (§8.10.14) | no — writes |
| `docup:tls:probe` | Handshake with every serving domain and record expiry, issuer and error (§8.10.17) | yes |
| `docup:tokens:create` | Mint an API token for a person, printing it once (§8.13.6) | yes |
| `docup:unsafe:report` | Report the SPEC 20.4 unsafe-modes registry and audit any change of posture | yes |
| `docup:upgrade` | Check and run a release upgrade (SPEC 15.3) | yes |
| `docup:users:invite` | Invite a person with a role and print the link to accept it (§8.2.4) | yes |
| `docup:users:reset-two-step` | Remove an account's two-step sign-in so its owner can set it up again (SPEC 8.13.4) | no — writes |
| `docup:webhooks:deliver` | Dispatch the SPEC 8.19.4 webhook deliveries that are due | yes |
| `docup:webhooks:prune` | Remove webhook deliveries past the SPEC 20.3 retention window | yes |

<!-- END GENERATED: command-inventory -->

## What the specification asks for, and what is here

§8.19.7 names a minimum set, and every command in it exists. The table is
generated from the same registry as the commands, so a command that went
missing would be listed here as absent rather than left to be discovered:

<!-- BEGIN GENERATED: command-minimum-set -->

| §8.19.7 asks for | Provided by | Note |
|---|---|---|
| `install` | `php artisan docup:install` | — |
| `doctor` | `php artisan docup:doctor` | — |
| `audit:verify` | `php artisan docup:audit:verify` | — |
| `audit:export` | `php artisan docup:audit:export` | — |
| `backup` | `php artisan docup:backup` | §15.2. Writes the backup set in §15.2’s order — 🛑 artifacts BEFORE the database, because version rows reference build ids and the reverse order produces a restore that resolves, authorises and 404s. The destination is a directory rather than a tar: what this command owns is knowing what to copy and what is deliberately absent, which is the part no generic snapshot tool can know. 🛑 It does not contain `APP_KEY`, `APP_PREVIOUS_KEYS` or `DOCUP_AUDIT_KEY` — an archive holding both the sealed secrets and the key that unseals them is one object whose theft is total compromise — and records a key check value for each instead. |
| `restore` | `php artisan docup:restore` | §15.2, with the CI restore drill that proves it on every push — §15.2: "a backup nobody has restored is not a backup". Pre-flight runs before anything is written and `--confirm` is required to write at all: 🛑 the failure that matters is a restore that appears to work, because a wrong `APP_KEY` restores every row perfectly and strands every provider secret (§9.1.7) until a build fails to clone weeks later. The key check value in the manifest is what turns that into a refusal at the start. |
| `upgrade` | `php artisan docup:upgrade` | §15.3, §10.9. 🛑 A dry run by default: the pre-flight checks are the product, so an operator who types it to find out what would happen must not instead have it happen. Refuses on three grounds that each end with an installation nobody can roll back — an unparseable release stamp, a jump wider than §15.3’s stated maximum of two minors, and a contraction §10.9’s expand/contract rule does not permit. 🛑 There is deliberately no flag to proceed anyway: the damage lands when the upgrade FAILS, which is after the consent, so it is not a thing an operator can agree to on their own behalf. Bounds `lock_wait_timeout`, which MySQL defaults to a year — a DDL that cannot get its metadata lock queues every later query on that table behind it, turning one slow migration into an outage. |
| `migrate --pretend` | `php artisan migrate` | The framework’s own, deliberately not wrapped. ~~§15.4 reads its SQL to apply the expand/contract rule~~ 🛑 **CORRECTED IN PLACE (2026-12-08).** Two errors. The section is §10.9, not §15.4 (which is Clocks). And `migrate --pretend` DOES NOT RUN ON THIS PROJECT: while pretending, the framework inlines every binding into the logged SQL, and `Connection::escape()` refuses a string that is not valid UTF-8 — which every `BINARY(16)` UUIDv7 key is (ADR 0006). It aborts on `classify_phase_01_columns`, demonstrated against the real framework. `docup:upgrade` still reads the framework’s own pretend output, through `App\Operations\PretendGrammar`, which declines that cosmetic rewrite; the statements are unchanged and the rule still has one home. |
| `keys:rotate` | `php artisan docup:keys:rotate` | §15.2. 🛑 Not `docup:readers:rotate`, which advances §8.12.11’s grant keypair: this one re-wraps the data keys of all ten sealed families under a new `APP_KEY`. §15.2 asks whether that happens online and the answer is yes — 60 bytes per record, the payload never decrypted, the installation still serving. `docup:keys:export` is the escrow half, and `SealedRecordTest` is what keeps "all ten" true: an eleventh sealed family with no rotation entry fails CI, because a family the rotation misses becomes unrecoverable the moment the old key is retired. |
| `retention:report` | `php artisan docup:retention:report` | §8.22.8. Renders the ONE retention table: the period in force per class, §20.3’s bounds, the variable that governs it, and which job sweeps it. 🛑 It names the classes nothing sweeps rather than omitting them, because a published period with no job behind it is the quietly-false compliance claim the clause exists to prevent. |
| `dsar:export` | `php artisan docup:dsar:export` | §8.22.7. Every personal-data column held about one subject, read from the classification register rather than from a list in the command. 🛑 `ColumnCoverageTest` joins the two, so a column classified as personal data with no export entry fails CI — which is what “verified complete” means here. `--reader` for a reader identity, which is a different data subject (§8.22.9). |
| `erase` | `php artisan docup:erase` | §8.22.9. Erases PLATFORM personal data; 🛑 refuses without `--confirm` and prints the erasure boundary first, because what erasure does NOT reach — documentation content, git provenance, analytics visitor hashes — is the part an operator must understand BEFORE an irreversible step. Leaves §8.22.9’s tombstone, and `audit:verify` still passes afterwards (§8.22.5). |
| `reindex` | `php artisan docup:search-index` | Named for what it indexes. §8.16.9 scopes a rebuild to a version rather than the installation, so a bare `reindex` would promise more than the command does. |
| `gc` | `php artisan docup:purge` | Named for what it does, which includes §8.8.9’s two-phase collection with quarantine. |
| `auth:list` | `php artisan docup:auth:list` | — |
| `auth:probe` | `php artisan docup:auth:probe` | — |
| `domains:verify` | `php artisan docup:domains:verify` | — |
| `import:rtd` | `php artisan docup:import:rtd` | §8.21.1. It imports projects, versions with their pointers, redirects, subprojects as §8.2.5 collections and translations as §8.6.12 version groups. 🛑 Its default is a dry run and `--commit` writes. |
| `export` | `php artisan docup:export` | §8.21.3, §8.21.4. `--project` writes the portable bundle; `--static` writes the browsable tree that works with no DocUp present. 🛑 A non-public version is skipped unless `--include-private` is given, because a static tree enforces nothing. |
| `import` | `php artisan docup:import` | §8.21.3, with the UUID collision policy: re-key by default, `--preserve-ids` behind a flag, and that flag REFUSES rather than overwrites when an identifier is taken. Checks MANIFEST.sha256 before reading a row. |

<!-- END GENERATED: command-minimum-set -->

A test holds both tables to the registry in both directions, so this page
cannot quietly disagree with the application.

## Scheduling

Everything that needs to run periodically is already on DocUp's own scheduler,
and `compose.yaml` runs it: the `scheduler` service is `php artisan
schedule:work`. You need nothing in cron for it.

🛑 Do not also add the usual Laravel `schedule:run` cron line. On the host it
fails, because the host has no PHP and no DocUp. Pointed into a container with
`docker compose exec`, it runs every task a second time beside the `scheduler`
service. The one cron entry an operator does need is a backup, which is
deliberately not scheduled for you ([Backup](backup.md#scheduling)).

See [Running it](operations.md) for what that scheduler actually runs and
which parts of DocUp stop working if it does not.
