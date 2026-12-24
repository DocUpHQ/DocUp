<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Docs;

use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Command\Command as SymfonyCommand;

/**
 * §8.19.7's command inventory, read from the registry rather than written down.
 *
 * ## 🛑 Why this is a class and not a table in a markdown file
 *
 * §8.19.7 asks for three things at once: `--json` on **every** read command, a
 * stability promise, and the whole set "inventoried in one place in the
 * documentation". A hand-written inventory satisfies the third and quietly
 * breaks the first two, because the page and the registry are then two sources
 * of truth and the page is the one that goes stale — which is exactly what
 * §8.7.13's mode matrix did before {@see GeneratedBlocks} existed.
 *
 * So the page is generated from the registry, and
 * `Tests\Feature\Cli\CliInventoryTest` holds that registry to the promise.
 *
 * 🛑 Written as a plain name rather than `{@see}`, because Pint's
 * `fully_qualified_strict_types` fixer turns a `{@see}` reference into a real
 * `use` statement — and the Pest `laravel` preset then refuses application code
 * depending on a test class, correctly. `ContainmentCommand` records the same
 * trap for the same reason.
 *
 * ## 🛑 The declaration is inverted on purpose
 *
 * A command is assumed to be a **read**, and therefore to owe `--json`, unless
 * it appears in {@see self::WRITERS} or {@see self::GATES} with the reason it
 * does not. The other arrangement — a list of reads — fails silently: a new
 * read command simply never gets added to it, and the test passes while the
 * requirement is violated. This phase has found that shape fifteen times, in
 * audiences, in presenters, in capability sets and in route tables; a control
 * that is correct everywhere it is called and is not called everywhere.
 *
 * Inverting it makes the default outcome a failure, which is the only
 * arrangement where forgetting is visible.
 */
final class CommandInventory
{
    /** Everything first-party carries this prefix; the rest is the framework's. */
    public const string PREFIX = 'docup:';

    /**
     * Commands that change something, and the reason each owes no `--json`.
     *
     * 🛑 A reason per entry, not a bare list. §6 of the operating rules puts
     * it plainly for code comments and it applies with more force to an
     * allowlist: "a constraint whose reason is missing gets deleted by someone
     * who cannot see what it was protecting". An entry here with no reason is
     * an entry nobody can audit.
     *
     * @var array<string, string>
     */
    public const array WRITERS = [
        'docup:install' => 'Writes the installation. Its output is a transcript of what it did, and there is nothing to poll afterwards because the thing it reports on is the filesystem it just changed.',
        'docup:dogfood' => 'Provisions DocUp’s own documentation as a project. A development and release-gate tool; its answer is the project it created.',
        'docup:perf:seed' => 'Writes §9.2’s measurement scale — 500 projects, 10,000 versions, 2,000 domains and 500,004 search sections. A development and release-gate tool whose answer is the database it just filled, and there is nothing to poll afterwards. It refuses to run in production with no flag to override, so a machine-readable report of what it wrote would describe a state no production installation can reach.',
        'docup:runner' => 'The build worker. A long-running claim loop with no terminal state to report — its output is a log, and §8.5 puts the machine-readable build record in the database rather than on stdout.',
        'docup:builds:settle-lost' => 'Marks builds whose worker is gone as failed, once a minute on the scheduler’s behalf (§10.3). Its answer is the build record, which `GET /api/v3/builds/{build}` reads with `infra.runner_lost` in it.',
        'docup:development-services' => 'Looks for MailPit and phpMyAdmin once a minute and keeps the answer, which a production page reads before it serves (§8.1.3). `docup:doctor --json` reports the same finding and is the read half.',
        'docup:auth:map-group' => 'Maps a sign-in provider\'s group to a reader group or a dashboard role, or removes a mapping (RM-502). Each change is one row, reported by its id, and is in the audit log as `authz.group_mapping.added` or `authz.group_mapping.removed`.',
        'docup:readers:revoke' => 'Ends reader sessions now: every one on a project, every one a reader holds (RM-373), or every one a dashboard user holds (RM-491). One side effect, reported as a count; what it ended is in the audit log as `reader.session.revoked_all`, `reader.session.revoked_identity` or `reader.session.revoked_user`.',
        'docup:readers:maintain' => 'Retires expired grant keys and prunes reader sessions on the scheduler’s behalf. What it did is in the audit log, which is where §8.22 requires it to be readable from.',
        'docup:reingest-chrome' => 'Re-ingests the reader chrome bundle after an upgrade. One side effect, reported as a count.',
        'docup:generated-files' => 'Rebuilds §8.11.6’s four generated files for every domain mount (RM-243). Its answer is the files themselves, served at the four URLs they belong to, and a count of mounts written; there is nothing else to poll.',
        'docup:search-index' => 'Rebuilds the search index for a project, or every project. Each build it reads becomes a new generation in `search_build_index`; `docup:search-retention --report --json` reads the result without changing it.',
        'docup:search-retention' => 'Deletes orphaned search generations before it reports, every run, so a monitor that polled it would delete as it watched (RM-795, B27-16). `--report` reads the same figures and deletes nothing; that is the read half.',
        'docup:tls:account' => 'Registers or rotates the ACME account key. §8.10.14 keeps the key material out of every output, so there is nothing to serialise.',
        'docup:tls:renew' => 'Renews each certificate DocUp obtained over ACME once two thirds of its life has passed (§8.10.14, RM-609), through `docup:tls:certificate`, whose output and attempts rows are the record. The scheduler runs it daily; `--dry-run` lists what is due.',
        'docup:tls:certificate' => 'Requests or renews one certificate. `docup:tls:probe --json` is the read half, and it is the half §8.10.17 makes authoritative.',
        'docup:backup' => 'Writes the §15.2 backup set to a directory. The manifest it writes IS the machine-readable record, and `--json` is offered on top of it so the restore drill can assert against one object rather than parse a table — being here is about the kind, not about withholding output.',
        'docup:restore' => 'Drops and replaces every table named in a dump. In the same class of irreversibility as `docup:erase`, and it takes the same shape: pre-flight, print, then require `--confirm`. `--json` is offered anyway, because the CI restore drill is the thing §15.2 asks to exist and it reads the findings.',
        'docup:keys:rotate' => 'Re-wraps every sealed data key under the current APP_KEY. 🛑 A dry run by default and `--confirm` to write, because the operator runs it immediately after editing APP_KEY and APP_PREVIOUS_KEYS — which is exactly when a typo in either is most likely. `--json` is offered, since the report is the thing a runbook reads before retiring the old key (§15.2).',
        'docup:keys:export' => 'Writes the operator-held keys to a file for escrow (§15.2). A writer because it creates that file; 🛑 with no `--out` it writes nothing and prints fingerprints only, since a key printed to a terminal is a key in three places by evening.',
        'docup:upgrade' => 'Runs the release migrations, inside a maintenance window it opens itself (§15.3). 🛑 A dry run by default — the pre-flight is the product, and `--confirm` is the whole difference between reading and doing. `--json` is offered because the plan is what a runbook and CI read, and `--strict` is what CI runs: a hot-table warning an operator may weigh and accept is a release this project has not finished.',
        'docup:audit:export' => 'Writes the signed export to a path. The export file **is** the machine-readable output, and a second serialisation of it on stdout would be a second format to keep in step (§8.22.9).',
        // §8.19.7's operator CLI. The creators beside these — `auth:create`, `roles:assign`, `policy:rule-add`, `share-links:issue` — offer `--json` because each returns an identifier its caller needs next; these return none, and each names the read half that shows what it did.
        'docup:auth:delete' => 'Deletes an authentication binding nothing depends on (§8.12.2). Its answer is the binding’s absence, which `docup:auth:list --json` reads; the deletion itself is in the audit log (§8.22).',
        'docup:auth:transition' => 'Moves an authentication binding to another state (§8.12.6). `docup:auth:list --json` reports every binding’s state and is the read half.',
        'docup:organisations:inheritance-approval' => 'Turns §8.2.9’s second-approver requirement on or off. One setting, recorded in the audit log, which is where §8.22 makes a change of who-may-approve readable; there is nothing else to report.',
        'docup:policy:create' => 'Gives a project an empty reader policy (§8.12.9), which refuses every reader until a rule is added. `docup:policy:show --json` is the read half.',
        'docup:policy:rule-remove' => 'Removes one rule from a reader policy. `docup:policy:show --json` is the read half, and it shows the policy that remains — the thing that decides access.',
        'docup:organisations:delete' => 'Deletes an organisation (§8.2.8), as docup:projects:delete deletes a project: it prints what deletion does for a person to read and then asks, or takes `--force`. The deletion is in the audit log and restorable for the recovery window.',
        'docup:projects:delete' => 'Deletes a project (§8.2.8). In the class of `docup:erase`: it prints what deletion does for a person to read and then asks, or takes `--force`. The deletion is in the audit log and restorable for the recovery window, and a report of an absence would carry nothing a caller can act on.',
        'docup:projects:inheritance' => 'Opts a project out of organisation role inheritance or back in (§8.2.9). Where a second approver is required it prints the request’s id for that approver, a person, to pass to `--approve`: separation of duty is by design not something one script completes. Both steps are in the audit log.',
        'docup:roles:revoke' => 'Revokes a directly held role (§8.13.1). `docup:roles:list --json` is the read half.',
        'docup:users:sign-out' => 'Ends every dashboard and documentation session one person holds, for somebody who has left or whose session may be stolen (§8.13.3). 🛑 Writes nothing without `--confirm`. It is recorded in the audit log as `user.sessions.ended`, with how many of each ended.',
        'docup:users:reset-two-step' => 'Removes an account’s two-step sign-in, for somebody who has lost both their authenticator and their recovery codes (§8.13.4). 🛑 Writes nothing without `--confirm`, because it removes a protection. It is recorded in the audit log as `user.two_factor.reset`; there is nothing else to report.',
        'docup:share-links:revoke' => 'Revokes a share link or reader token at once (§8.12.16). Its answer is that the credential admits nobody; `docup:share-links:list --json` lists what remains, and the revocation is in the audit log.',
    ];

    /**
     * Commands whose whole interface is an exit code, and why.
     *
     * 🛑 A gate is not a read. `--check` answers one question with `0` or `1`,
     * and that answer is already machine-readable — a document describing it
     * would be a second thing to parse, and the thing a CI job wants is the
     * status. §8.19.7's "`--json` on every read command" does not reach these,
     * and stretching it to would mean inventing output nobody consumes.
     *
     * @var array<string, string>
     */
    public const array GATES = [
        'docup:docs:render' => '`--check` reports a stale generated block as a non-zero exit. The difference itself goes to stderr for a human; CI wants the status.',
        'docup:branding-reference' => '`--check` reports a branding reference page that has drifted from the token registry (§8.15.3).',
        'docup:branding-sync' => 'Records the theme token registry in `token_definitions`; `docup:install` and `docup:upgrade` run it, and `--check` reports a table that no longer matches the registry (§8.14.1, §10.7).',
    ];

    /**
     * §8.19.7's minimum set: the name the specification uses, and what answers it.
     *
     * `command` is the registered name where one exists, `null` where it does
     * not. `expect` is the name the absent one will carry, which is what lets
     * `CliInventoryTest` fail the day it lands without
     * this table being updated — an absent entry that has quietly become
     * present is the same stale-allowlist failure as a present one that has
     * been renamed.
     *
     * @var array<string, array{command: string|null, expect: string|null, note: string}>
     */
    public const array MINIMUM_SET = [
        'install' => ['command' => 'docup:install', 'expect' => null, 'note' => ''],
        'doctor' => ['command' => 'docup:doctor', 'expect' => null, 'note' => ''],
        'audit:verify' => ['command' => 'docup:audit:verify', 'expect' => null, 'note' => ''],
        'audit:export' => ['command' => 'docup:audit:export', 'expect' => null, 'note' => ''],
        'backup' => ['command' => 'docup:backup', 'expect' => null, 'note' => '§15.2. Writes the backup set in §15.2’s order — 🛑 artifacts BEFORE the database, because version rows reference build ids and the reverse order produces a restore that resolves, authorises and 404s. The destination is a directory rather than a tar: what this command owns is knowing what to copy and what is deliberately absent, which is the part no generic snapshot tool can know. 🛑 It does not contain `APP_KEY`, `APP_PREVIOUS_KEYS` or `DOCUP_AUDIT_KEY` — an archive holding both the sealed secrets and the key that unseals them is one object whose theft is total compromise — and records a key check value for each instead.'],
        'restore' => ['command' => 'docup:restore', 'expect' => null, 'note' => '§15.2, with the CI restore drill that proves it on every push — §15.2: "a backup nobody has restored is not a backup". Pre-flight runs before anything is written and `--confirm` is required to write at all: 🛑 the failure that matters is a restore that appears to work, because a wrong `APP_KEY` restores every row perfectly and strands every provider secret (§9.1.7) until a build fails to clone weeks later. The key check value in the manifest is what turns that into a refusal at the start.'],
        'upgrade' => ['command' => 'docup:upgrade', 'expect' => null, 'note' => '§15.3, §10.9. 🛑 A dry run by default: the pre-flight checks are the product, so an operator who types it to find out what would happen must not instead have it happen. Refuses on three grounds that each end with an installation nobody can roll back — an unparseable release stamp, a jump wider than §15.3’s stated maximum of two minors, and a contraction §10.9’s expand/contract rule does not permit. 🛑 There is deliberately no flag to proceed anyway: the damage lands when the upgrade FAILS, which is after the consent, so it is not a thing an operator can agree to on their own behalf. Bounds `lock_wait_timeout`, which MySQL defaults to a year — a DDL that cannot get its metadata lock queues every later query on that table behind it, turning one slow migration into an outage.'],
        'migrate --pretend' => ['command' => 'migrate', 'expect' => null, 'note' => 'The framework’s own, deliberately not wrapped. ~~§15.4 reads its SQL to apply the expand/contract rule~~ 🛑 **CORRECTED IN PLACE (2026-12-08).** Two errors. The section is §10.9, not §15.4 (which is Clocks). And `migrate --pretend` DOES NOT RUN ON THIS PROJECT: while pretending, the framework inlines every binding into the logged SQL, and `Connection::escape()` refuses a string that is not valid UTF-8 — which every `BINARY(16)` UUIDv7 key is (ADR 0006). It aborts on `classify_phase_01_columns`, demonstrated against the real framework. `docup:upgrade` still reads the framework’s own pretend output, through `App\Operations\PretendGrammar`, which declines that cosmetic rewrite; the statements are unchanged and the rule still has one home.'],
        'keys:rotate' => ['command' => 'docup:keys:rotate', 'expect' => null, 'note' => '§15.2. 🛑 Not `docup:readers:rotate`, which advances §8.12.11’s grant keypair: this one re-wraps the data keys of all ten sealed families under a new `APP_KEY`. §15.2 asks whether that happens online and the answer is yes — 60 bytes per record, the payload never decrypted, the installation still serving. `docup:keys:export` is the escrow half, and `SealedRecordTest` is what keeps "all ten" true: an eleventh sealed family with no rotation entry fails CI, because a family the rotation misses becomes unrecoverable the moment the old key is retired.'],
        'retention:report' => ['command' => 'docup:retention:report', 'expect' => null, 'note' => '§8.22.8. Renders the ONE retention table: the period in force per class, §20.3’s bounds, the variable that governs it, and which job sweeps it. 🛑 It names the classes nothing sweeps rather than omitting them, because a published period with no job behind it is the quietly-false compliance claim the clause exists to prevent.'],
        'dsar:export' => ['command' => 'docup:dsar:export', 'expect' => null, 'note' => '§8.22.7. Every personal-data column held about one subject, read from the classification register rather than from a list in the command. 🛑 `ColumnCoverageTest` joins the two, so a column classified as personal data with no export entry fails CI — which is what “verified complete” means here. `--reader` for a reader identity, which is a different data subject (§8.22.9).'],
        'erase' => ['command' => 'docup:erase', 'expect' => null, 'note' => '§8.22.9. Erases PLATFORM personal data; 🛑 refuses without `--confirm` and prints the erasure boundary first, because what erasure does NOT reach — documentation content, git provenance, analytics visitor hashes — is the part an operator must understand BEFORE an irreversible step. Leaves §8.22.9’s tombstone, and `audit:verify` still passes afterwards (§8.22.5).'],
        'reindex' => ['command' => 'docup:search-index', 'expect' => null, 'note' => 'Named for what it indexes, a project or every project, so a bare `reindex` would not say which.'],
        'gc' => ['command' => 'docup:purge', 'expect' => null, 'note' => 'Named for what it does, which includes §8.8.9’s two-phase collection with quarantine.'],
        'auth:list' => ['command' => 'docup:auth:list', 'expect' => null, 'note' => ''],
        'auth:probe' => ['command' => 'docup:auth:probe', 'expect' => null, 'note' => ''],
        'domains:verify' => ['command' => 'docup:domains:verify', 'expect' => null, 'note' => ''],
        'import:rtd' => ['command' => 'docup:import:rtd', 'expect' => null, 'note' => '§8.21.1. It imports projects, versions with their pointers, redirects, subprojects as §8.2.5 collections and translations as §8.6.12 version groups. 🛑 Its default is a dry run and `--commit` writes.'],
        'export' => ['command' => 'docup:export', 'expect' => null, 'note' => '§8.21.3, §8.21.4. `--project` writes the portable bundle; `--static` writes the browsable tree that works with no DocUp present. 🛑 A non-public version is skipped unless `--include-private` is given, because a static tree enforces nothing.'],
        'import' => ['command' => 'docup:import', 'expect' => null, 'note' => '§8.21.3, with the UUID collision policy: re-key by default, `--preserve-ids` behind a flag, and that flag REFUSES rather than overwrites when an identifier is taken. Checks MANIFEST.sha256 before reading a row.'],
    ];

    /**
     * How many of §8.19.7's minimum set are not built yet.
     *
     * 🛑 A committed ceiling of zero, which may never grow. §8.19.7’s
     * minimum set is complete, so any increase means a command was
     * deleted or a requirement added without being built — either of which is
     * the conversation this ceiling exists to force.
     */
    public const int ABSENT_CEILING = 0;

    /**
     * Every first-party command, with what it offers.
     *
     * @return list<array{name: string, description: string, json: bool, kind: string, reason: string}>
     */
    public static function commands(): array
    {
        $out = [];

        foreach (self::registry() as $name => $command) {
            $out[] = [
                'name' => $name,
                'description' => $command->getDescription(),
                'json' => $command->getDefinition()->hasOption('json'),
                'kind' => self::kindOf($name),
                'reason' => self::WRITERS[$name] ?? self::GATES[$name] ?? '',
            ];
        }

        return $out;
    }

    /**
     * The commands that owe `--json` and do not offer it.
     *
     * This is the method §8.19.7's first clause is tested through: anything it
     * returns is a read command without machine-readable output.
     *
     * @return list<string>
     */
    public static function readsWithoutJson(): array
    {
        return array_values(array_map(
            static fn (array $command): string => $command['name'],
            array_filter(
                self::commands(),
                static fn (array $command): bool => $command['kind'] === 'read' && $command['json'] === false,
            ),
        ));
    }

    /** @return list<string> Declared exemptions that name no registered command. */
    public static function staleExemptions(): array
    {
        $registered = array_keys(self::registry());

        return array_values(array_filter(
            [...array_keys(self::WRITERS), ...array_keys(self::GATES)],
            static fn (string $name): bool => ! in_array($name, $registered, true),
        ));
    }

    /** The inventory table, for `docs/operator/docs/cli.md`. */
    public static function toMarkdown(): string
    {
        $out = "| Command | What it does | `--json` |\n";
        $out .= "|---|---|---|\n";

        foreach (self::commands() as $command) {
            $out .= '| `'.$command['name'].'`'
                .' | '.self::cell($command['description'])
                .' | '.self::jsonCell($command)
                ." |\n";
        }

        return $out;
    }

    /**
     * §8.19.7's minimum set, at its declared type rather than its literal one.
     *
     * 🛑 The declared return type is the point of this method. {@see MINIMUM_SET}
     * is a populated `const array`, so static analysis knows every value
     * exactly - and every entry has a command, which makes each
     * `command === null` test provably false and the "not built yet" handling
     * provably dead. A widening `@var` is refused (it is not a subtype of the
     * literal), so the type is declared here, where it is authoritative.
     *
     * The absent-entry handling is kept rather than deleted because
     * {@see ABSENT_CEILING} reaching zero is a floor, not the end of the
     * mechanism: the next requirement §8.19.7 gains arrives absent, and the
     * machinery for reporting it should already be there and already tested.
     *
     * @return array<string, array{command: string|null, expect: string|null, note: string}>
     */
    public static function minimumSet(): array
    {
        return self::MINIMUM_SET;
    }

    /**
     * Every registered first-party command, keyed by name and sorted.
     *
     * Sorted because the output is committed to a page and compared by
     * `docup:docs:render --check`: registry order is an implementation detail
     * of the autoloader, and a reordering would read as a documentation
     * change.
     *
     * @return array<string, SymfonyCommand>
     */
    private static function registry(): array
    {
        $commands = [];

        foreach (Artisan::all() as $name => $command) {
            // A hidden command is one another command runs, not an operator.
            if (! str_starts_with($name, self::PREFIX) || $command->isHidden()) {
                continue;
            }

            $commands[$name] = $command;
        }

        ksort($commands);

        return $commands;
    }

    /** `write`, `gate` or `read` — read being the default, per this class's docblock. */
    private static function kindOf(string $name): string
    {
        if (array_key_exists($name, self::WRITERS)) {
            return 'write';
        }

        if (array_key_exists($name, self::GATES)) {
            return 'gate';
        }

        return 'read';
    }

    /** @param array{name: string, description: string, json: bool, kind: string, reason: string} $command */
    private static function jsonCell(array $command): string
    {
        if ($command['json']) {
            return 'yes';
        }

        return $command['kind'] === 'gate' ? 'gate — exit code' : 'no — writes';
    }

    /** A markdown table cell: pipes escaped, newlines flattened. */
    private static function cell(string $text): string
    {
        return $text === ''
            ? '—'
            : str_replace(['|', "\n"], ['\|', ' '], $text);
    }
}
