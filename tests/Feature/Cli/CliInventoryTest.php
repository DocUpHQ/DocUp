<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Cli;

use App\Docs\CommandInventory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * §8.19.7: the CLI is a public interface with a stability promise.
 *
 * The requirement has three halves and each one fails differently, so each one
 * gets its own test rather than a single "the CLI is documented":
 *
 *   1. `--json` on **every** read command. Fails by omission — somebody adds a
 *      command and nobody adds a flag.
 *   2. "inventoried in one place in the documentation". Fails by drift — the
 *      page and the registry disagree and the page is the one people read.
 *   3. A minimum set. Fails by forgetting — a name on §8.19.7's list is never
 *      built and nothing says so.
 *
 * 🛑 The declaration {@see CommandInventory} reads is inverted: a command is a
 * read, and therefore owes `--json`, unless it is declared a writer or a gate.
 * That is the whole reason this test can be trusted. A list of reads would be a
 * list somebody forgets to extend, and the test would pass while the
 * requirement was violated — which is this phase's recurring finding, a
 * control correct everywhere it is called and not called everywhere.
 */
final class CliInventoryTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * The page §8.19.7 means by "one place".
     */
    private const string PAGE = 'docs/operator/docs/cli.md';

    /**
     * §8.19.7's minimum set, typed out from the specification.
     *
     * 🛑 A second independent derivation, and the duplication is the point.
     * {@see CommandInventory::MINIMUM_SET} is a table somebody can shorten to
     * make {@see CommandInventory::ABSENT_CEILING} fit; this list is what
     * notices. §18 asks for an assumption to have "a test and a pre-decided
     * consequence", and the consequence of these two disagreeing is that the
     * specification and the inventory are out of step, which is an amendment
     * conversation rather than an edit.
     *
     * @var list<string>
     */
    private const array SPECIFIED = [
        'install', 'doctor', 'audit:verify', 'audit:export', 'backup', 'restore',
        'upgrade', 'migrate --pretend', 'keys:rotate', 'retention:report',
        'dsar:export', 'erase', 'reindex', 'gc', 'auth:list', 'auth:probe',
        'domains:verify', 'import:rtd', 'export', 'import',
    ];

    /**
     * The commands this test actually runs with `--json`, and the mode it runs them in.
     *
     * 🛑 A declared list rather than every read command, because invoking a
     * read is not always free: `docup:readers:rotate` with no `--status`
     * **advances the key rotation**, and `docup:purge` deletes. A test that
     * swept every read would either mutate the installation it was asserting
     * about or need a second allowlist of commands not to run — and the
     * second allowlist is the one that goes stale.
     *
     * So the sweep proves the flag is **declared** and this proves it is
     * **implemented**, for the commands this phase touched plus `docup:doctor`,
     * which §17's Phase 33 exit criterion names.
     *
     * `exit` is the status the command owes; null where its status reports a
     * finding rather than its own success.
     *
     * @var array<string, array{arguments: array<string, bool>, exit: int|null}>
     */
    private const array INVOKED = [
        'docup:containment' => ['arguments' => [], 'exit' => 0],
        'docup:readers:rotate' => ['arguments' => ['--status' => true], 'exit' => 0],
        'docup:tls:probe' => ['arguments' => [], 'exit' => 0],
        'docup:search-retention' => ['arguments' => [], 'exit' => 0],
        'docup:domains:verify' => ['arguments' => [], 'exit' => 0],

        /*
         * 🛑 null, and not 0: `docup:doctor` exits non-zero when it finds a
         * problem, which is the whole reason it is worth running from cron.
         * Pinning 0 here would assert that the database this suite runs
         * against is a healthy installation -- a claim about the fixture, not
         * about the command -- and it would be a gate that the next real
         * finding breaks.
         *
         * The repair that suggests itself -- grant an installation owner in
         * `setUp()` so 0 becomes true -- is the one to refuse. It is the exact
         * device that hid the defect §12's role had for thirty-two phases: every
         * test that needed the role inserted it, so nothing noticed that
         * nothing granted it. A test that stages the missing thing cannot see
         * it missing.
         *
         * The exit code is not left untested: it is covered in both
         * directions by Tests\Feature\Install\InstallationOwnerTest, which
         * asserts non-zero with no installation owner and zero with one, and
         * by Tests\Feature\Notifications\MailDoctorTest for §17's Phase 33
         * mail criterion. What this test owns is the JSON document, and the
         * harder case for it is exactly a command that is reporting a
         * failure: it must still answer in JSON rather than switching to a
         * human sentence.
         */
        'docup:doctor' => ['arguments' => [], 'exit' => null],
    ];

    // ------------------------------------------------- the --json requirement

    /**
     * 🛑 Every `php artisan docup:…` the application names is a command that
     * exists. `docup:dogfood` told operators to run `docup:poll-repositories`,
     * which Artisan did not know (RM-801, B25-16).
     */
    public function test_every_command_the_application_names_is_registered(): void
    {
        $named = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php'
                && preg_match_all('/php artisan (docup:[a-z0-9:-]+)/', (string) file_get_contents($file->getPathname()), $matches) > 0) {
                foreach ($matches[1] as $command) {
                    $named[$command] = true;
                }
            }
        }

        $this->assertNotSame([], $named, 'the sweep must have found the commands the application names');
        $this->assertSame([], array_values(array_diff(array_keys($named), array_keys(Artisan::all()))));
    }

    public function test_every_read_command_offers_json(): void
    {
        $missing = CommandInventory::readsWithoutJson();

        $this->assertSame(
            [],
            $missing,
            '§8.19.7 requires --json on every read command. These report and do not offer it: '
                .implode(', ', $missing)
                .'. Either add the flag, or declare the command in CommandInventory::WRITERS '
                .'or ::GATES with the reason it owes none.',
        );
    }

    public function test_a_declared_json_flag_is_a_working_one(): void
    {
        foreach (self::INVOKED as $command => $expected) {
            $output = new BufferedOutput;

            $exit = Artisan::call($command, [...$expected['arguments'], '--json' => true], $output);

            if ($expected['exit'] !== null) {
                $this->assertSame($expected['exit'], $exit, $command.' --json must succeed');
            }

            $printed = trim($output->fetch());

            $this->assertNotSame('', $printed, $command.' --json printed nothing');
            $this->assertIsArray(
                json_decode($printed, true),
                $command.' --json must print one parseable JSON document and nothing else. '
                    .'§8.19.7 calls --json output a contract, and a contract with a human '
                    .'sentence in front of it is not parseable.',
            );
        }
    }

    // ------------------------------------------- the allowlists stay honest

    public function test_no_exemption_names_a_command_that_does_not_exist(): void
    {
        $stale = CommandInventory::staleExemptions();

        $this->assertSame(
            [],
            $stale,
            'These are declared as writers or gates and are not registered: '
                .implode(', ', $stale)
                .'. A renamed or deleted command leaves an entry behind that exempts nothing, '
                .'and the next command to take that name inherits the exemption silently.',
        );
    }

    public function test_every_exemption_carries_its_reason(): void
    {
        foreach ([...CommandInventory::WRITERS, ...CommandInventory::GATES] as $command => $reason) {
            $this->assertNotSame('', trim($reason), $command.' is exempt with no stated reason');
        }
    }

    public function test_a_command_declared_a_gate_answers_with_an_exit_code(): void
    {
        $registry = $this->registered();

        foreach (array_keys(CommandInventory::GATES) as $command) {
            $this->assertArrayHasKey($command, $registry);

            $this->assertTrue(
                $registry[$command]->getDefinition()->hasOption('check'),
                $command.' is declared a gate, so it must offer --check. A gate without one is '
                    .'a read command with an exemption it has not earned.',
            );
        }
    }

    // ----------------------------------------------------- the minimum set

    public function test_the_minimum_set_is_the_one_the_specification_names(): void
    {
        $this->assertSame(
            self::SPECIFIED,
            array_keys(CommandInventory::MINIMUM_SET),
            '§8.19.7 names twenty commands, in this order. An entry removed from the '
                .'inventory is an entry nobody has to account for.',
        );
    }

    public function test_every_provided_entry_names_a_registered_command(): void
    {
        foreach (CommandInventory::minimumSet() as $asked => $entry) {
            if ($entry['command'] === null) {
                continue;
            }

            $this->assertTrue(
                $this->isRegistered($entry['command']),
                '§8.19.7 asks for "'.$asked.'" and the inventory answers "'.$entry['command']
                    .'", which is not registered.',
            );
        }
    }

    /**
     * 🛑 The staleness check in the other direction.
     *
     * An absent entry that has quietly become present is the same failure as a
     * present one that has been renamed: the page says "not built yet" about
     * something an operator could be running. The next requirement §8.19.7
     * gains arrives absent, and when its command lands, this is what makes
     * the table say so.
     */
    public function test_an_absent_entry_has_not_quietly_landed(): void
    {
        foreach (CommandInventory::minimumSet() as $asked => $entry) {
            /*
             * Asserted for EVERY entry, absent or not, so this test still says
             * something once the set is complete. With no absent entries left
             * the loop body below never ran, which PHPUnit reported as a risky
             * test performing no assertions — a test that cannot fail, sitting
             * in the file whose job is to notice when the set changes.
             *
             * Every entry names something: the command that provides it, or
             * the command to watch for if it does not exist yet.
             */
            $this->assertNotNull(
                $entry['command'] ?? $entry['expect'],
                $asked.' names neither a command that provides it nor one to watch for.',
            );

            if ($entry['command'] !== null) {
                continue;
            }

            /*
             * ~~🛑 Not a runtime assertion that `expect` is set. The inventory
             * is a literal constant, so `?string` narrows statically and level
             * 8 refuses a `null` reaching `isRegistered()`.~~ **CORRECTED IN
             * PLACE (2026-12-08).** That held only while some entry
             * was absent. `docup:upgrade` was the last one, so every entry now
             * carries a command, the literal no longer contains a `null`, and
             * analysis began reporting these comparisons as provably false
             * rather than enforcing anything. The set is read through a widened
             * local above, so the mechanism stays alive for the next
             * requirement §8.19.7 gains — and the `null` guard below is a
             * runtime one, which is what it has to be now.
             */
            $expect = $entry['expect'];

            $this->assertNotNull(
                $expect,
                $asked.' is absent with no `expect` naming what to watch for.',
            );

            $this->assertFalse(
                $this->isRegistered($expect),
                $expect.' is registered, so §8.19.7\'s "'.$asked.'" is no longer '
                    .'missing. Move it to the provided column and drop '
                    .'CommandInventory::ABSENT_CEILING by one.',
            );
        }
    }

    public function test_the_absent_count_sits_at_its_committed_ceiling(): void
    {
        $absent = array_filter(
            CommandInventory::minimumSet(),
            static fn (array $entry): bool => $entry['command'] === null,
        );

        $this->assertSame(
            0,
            CommandInventory::ABSENT_CEILING,
            '§8.19.7\'s minimum set is complete and the ceiling must never grow: a '
                .'command deleted, or a requirement added unbuilt, means amending §8.19.7, '
                .'which is a conversation rather than an edit.',
        );

        $this->assertCount(
            CommandInventory::ABSENT_CEILING,
            $absent,
            'The number of unbuilt commands and the committed ceiling disagree.',
        );
    }

    // ------------------------------------------------- one place, in step

    /**
     * 🛑 A hidden command is left off the page, so hiding one must not be a
     * way to skip documenting it. Only these are: each is started by another
     * command, and is no use to an operator.
     */
    public function test_only_these_commands_are_left_off_the_page(): void
    {
        $hidden = array_filter(
            Artisan::all(),
            static fn (Command $command, string $name): bool => str_starts_with($name, CommandInventory::PREFIX) && $command->isHidden(),
            ARRAY_FILTER_USE_BOTH,
        );

        $this->assertSame(['docup:perf:agent-client'], array_keys($hidden));
    }

    public function test_the_page_and_the_registry_agree_in_both_directions(): void
    {
        /*
         * 🛑 The inventory block, not the whole page. The page's prose may
         * name a command for another reason, such as `schedule:run`, which
         * is Laravel's and not registered here.
         */
        $page = $this->block('command-inventory');

        foreach (array_keys($this->registered()) as $command) {
            $this->assertStringContainsString(
                '`'.$command.'`',
                $page,
                $command.' is registered and absent from '.self::PAGE.'. §8.19.7 asks for the '
                    .'CLI "inventoried in one place", and a command missing from that place is '
                    .'a command an operator does not know exists.',
            );
        }

        preg_match_all('/`(docup:[a-z0-9:-]+)`/', $page, $matches);

        foreach (array_unique($matches[1]) as $mentioned) {
            $this->assertArrayHasKey(
                $mentioned,
                $this->registered(),
                self::PAGE."'s inventory documents ".$mentioned.', which is not registered. '
                    .'A page naming a '
                    .'command that does not exist is worse than one omitting a command that '
                    .'does: somebody puts it in a cron entry.',
            );
        }
    }

    public function test_the_generated_tables_are_not_stale(): void
    {
        $this->assertSame(
            0,
            Artisan::call('docup:docs:render', ['--check' => true]),
            'A generated block in the documentation differs from what the application renders. '
                .'Run `php artisan docup:docs:render`.',
        );
    }

    public function test_the_stability_promise_is_stated_on_the_page(): void
    {
        $page = $this->page();

        foreach ([
            "A command's name does not change",
            'An option is not removed',
            '`--json` output is a contract',
            'Exit codes are part of the interface',
            'Human output is not a contract',
        ] as $clause) {
            $this->assertStringContainsString(
                $clause,
                $page,
                '§8.19.7 asks for a stability promise, and this clause of it is missing from '
                    .self::PAGE.'. The promise is what makes the interface public; without it '
                    .'the inventory is a list of things that might be renamed.',
            );
        }
    }

    // ------------------------------------------------------------- fixtures

    private function page(): string
    {
        $path = base_path(self::PAGE);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** One generated block of the page, markers excluded. */
    private function block(string $name): string
    {
        $matched = preg_match(
            '/<!-- BEGIN GENERATED: '.preg_quote($name, '/').' -->(.*?)<!-- END GENERATED:/s',
            $this->page(),
            $found,
        );

        $this->assertSame(1, $matched, 'the '.$name.' block is missing from '.self::PAGE);

        return $found[1];
    }

    /** Is this name registered? Framework commands included, for `migrate`. */
    private function isRegistered(string $name): bool
    {
        return array_key_exists($name, Artisan::all());
    }

    /**
     * Every registered first-party command, keyed by name.
     *
     * @return array<string, Command>
     */
    private function registered(): array
    {
        $commands = [];

        foreach (Artisan::all() as $name => $command) {
            if (str_starts_with($name, CommandInventory::PREFIX) && ! $command->isHidden()) {
                $commands[$name] = $command;
            }
        }

        return $commands;
    }
}
