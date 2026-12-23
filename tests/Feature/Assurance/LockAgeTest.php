<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use LockAge;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 🛑 §9.3.6: CI refuses a JavaScript dependency younger than `.npmrc`'s
 * cooldown, which `npm ci` never checks (RM-324).
 *
 * The ticket's done-when: "A pull request that locks a package published
 * yesterday turns CI red and says which package." The script runs in CI
 * against git revisions and the live registry. Here it runs against locks
 * built in the test and registry answers recorded in
 * tests/Fixtures/LockAge, trimmed to the fields it reads, so no case needs
 * the network.
 */
final class LockAgeTest extends TestCase
{
    /** When tw-animate-css 1.5.0 was published, per the recorded answer. */
    private const string TW_1_5_0 = '2026-12-15T08:07:42.322Z';

    protected function setUp(): void
    {
        parent::setUp();

        require_once base_path('.github/scripts/lock-age.php');
    }

    /** The done-when: a package published yesterday is refused, by name. */
    public function test_a_package_published_yesterday_is_refused_by_name(): void
    {
        $problems = \LockAge::problems(
            self::lock(['tw-animate-css' => '1.4.0']),
            self::lock(['tw-animate-css' => '1.5.0']),
            7,
            self::recorded(...),
            $this->at(self::TW_1_5_0, '+1 day'),
        );

        $this->assertSame(['tw-animate-css@1.5.0 was published 2026-12-15 08:07 UTC, 1 day ago: younger than the 7-day cooldown in .npmrc'], $problems);
    }

    /**
     * Seven days to the second is old enough, and a second less is not: the
     * window is the one `.npmrc` states, not a rounding of it.
     */
    public function test_the_window_is_exactly_the_cooldown(): void
    {
        $base = self::lock(['tw-animate-css' => '1.4.0']);
        $head = self::lock(['tw-animate-css' => '1.5.0']);

        $this->assertSame([], \LockAge::problems($base, $head, 7, self::recorded(...), $this->at(self::TW_1_5_0, '+7 days')));
        $this->assertCount(1, \LockAge::problems($base, $head, 7, self::recorded(...), $this->at(self::TW_1_5_0, '+7 days') - 1));
        $this->assertStringContainsString('23 hours ago', \LockAge::problems($base, $head, 7, self::recorded(...), $this->at(self::TW_1_5_0, '+23 hours'))[0]);
    }

    /**
     * Only what the pull request adds or changes is dated. An entry the base
     * already had, at the same version from the same place, is not asked
     * about: it was judged when it arrived, and asking again would fail every
     * pull request for a package that was already in.
     */
    public function test_only_added_or_changed_entries_are_dated(): void
    {
        $asked = [];
        $published = static function (string $name, string $version) use (&$asked): ?int {
            $asked[] = "{$name}@{$version}";

            return self::recorded($name, $version);
        };

        $problems = \LockAge::problems(
            self::lock(['cn' => '0.5.2', 'tw-animate-css' => '1.4.0']),
            self::lock(['cn' => '0.5.2', 'tw-animate-css' => '1.5.0', 'nested/node_modules/tw-animate-css' => '1.5.0']),
            7,
            $published,
            $this->at(self::TW_1_5_0, '+30 days'),
        );

        $this->assertSame([], $problems);
        $this->assertSame(['tw-animate-css@1.5.0'], $asked, 'an unchanged entry was dated, or one version was asked for twice');
    }

    /** A lock with no base, the first one, has every entry dated. */
    public function test_a_first_lock_has_every_entry_dated(): void
    {
        $problems = \LockAge::problems(null, self::lock(['cn' => '0.5.2', 'tw-animate-css' => '1.5.0']), 7, self::recorded(...), $this->at(self::TW_1_5_0, '+2 days'));

        $this->assertCount(1, $problems);
        $this->assertStringStartsWith('tw-animate-css@1.5.0 was published', $problems[0]);
    }

    /**
     * 🛑 It fails closed: an entry from anywhere but the npm registry, or a
     * version the registry gives no date for, cannot be shown to be old
     * enough, so it is refused.
     */
    public function test_what_cannot_be_dated_is_refused(): void
    {
        $head = self::lock(['cn' => '9.9.9']);
        $head = (string) json_encode([...self::decode($head), 'packages' => [...self::decode($head)['packages'], 'node_modules/forked' => ['version' => '1.0.0', 'resolved' => 'git+ssh://git@example.test/forked.git#abc']]]);

        $problems = \LockAge::problems(self::lock([]), $head, 7, self::recorded(...), $this->at(self::TW_1_5_0, '+1 year'));

        $this->assertSame([
            'cn@9.9.9: the registry gives no publication date for this version',
            'node_modules/forked is not a package from https://registry.npmjs.org/, so its age cannot be read',
        ], $problems);
    }

    /**
     * 🛑 RM-730: a lock that dates one package and installs another is
     * refused. The review's lock: node_modules/cn at 0.5.2, long published,
     * resolved to a tarball published today. Dated by name it passed, and
     * npm ci installed the new tarball.
     */
    public function test_a_tarball_that_is_not_the_locked_version_is_refused(): void
    {
        $head = self::decode(self::lock(['cn' => '0.5.2']));
        $head['packages']['node_modules/cn']['resolved'] = \LockAge::REGISTRY.'published-today/-/published-today-9.9.9.tgz';

        $problems = \LockAge::problems(null, (string) json_encode($head), 7, static fn (): int => 0, time());

        $this->assertCount(1, $problems);
        $this->assertStringContainsString('locks cn@0.5.2 but installs', $problems[0]);

        // The control: the same lock with the registry's own URL passes.
        $this->assertSame([], \LockAge::problems(null, self::lock(['cn' => '0.5.2']), 7, static fn (): int => 0, time()));
    }

    /**
     * A lock that lost an entry something still asks for is the lock a
     * platform-specific npm writes, and `npm ci` on Linux cannot install it.
     * An entry nobody asks for any more is an ordinary removal, and one moved
     * from a nested path to the top is a dedupe; neither is refused.
     */
    public function test_an_entry_still_asked_for_must_not_be_lost(): void
    {
        $base = self::lock(['vue' => '3.5.0', 'gone' => '1.0.0', 'nested/node_modules/moved' => '1.0.0']);
        $head = self::decode(self::lock(['vue' => '3.5.0', 'moved' => '1.0.0']));
        $head['packages']['']['dependencies'] = ['vue' => '^3.5.0'];
        $head['packages']['node_modules/vue']['optionalDependencies'] = ['@vue/linux-only' => '1.0.0'];
        $head['packages']['node_modules/vue']['peerDependencies'] = ['maybe' => '*'];
        $head['packages']['node_modules/vue']['peerDependenciesMeta'] = ['maybe' => ['optional' => true]];

        $base = self::decode($base);
        $base['packages']['node_modules/@vue/linux-only'] = ['version' => '1.0.0', 'resolved' => \LockAge::REGISTRY.'@vue/linux-only/-/linux-only-1.0.0.tgz', 'optional' => true];
        $base['packages']['node_modules/maybe'] = ['version' => '1.0.0', 'resolved' => \LockAge::REGISTRY.'maybe/-/maybe-1.0.0.tgz'];

        $problems = \LockAge::problems((string) json_encode($base), (string) json_encode($head), 7, static fn (): int => 0, time());

        $this->assertSame(["@vue/linux-only is in the base's lock and missing from this one, and node_modules/vue still asks for it: `npm ci` cannot install this lock"], $problems);
    }

    /** A lock written anywhere but the repository's root carries another name. */
    public function test_a_lock_with_another_name_is_refused(): void
    {
        $head = self::decode(self::lock([]));
        $head['name'] = 'wtd4';

        $this->assertSame(
            ['the lock is named "wtd4", not "DocUp": it was not written where it lives'],
            \LockAge::problems(self::lock([]), (string) json_encode($head), 7, self::recorded(...), time()),
        );
    }

    /**
     * The repository's own lock, compared with itself, asks the registry
     * nothing and has nothing wrong: the check passes on main as it stands.
     */
    public function test_the_repository_lock_passes_against_itself(): void
    {
        // Every committed lock, each under its own name (RM-776, B45-3).
        foreach (\LockAge::LOCKS as $entry) {
            $lock = (string) file_get_contents(base_path($entry['lock']));

            $this->assertSame([], \LockAge::problems($lock, $lock, 7, static function (): never {
                throw new \LogicException('an unchanged lock asked the registry');
            }, time(), $entry['name']), $entry['lock']);
            $this->assertSame(7, \LockAge::cooldown((string) file_get_contents(base_path($entry['npmrc']))), $entry['npmrc']);
        }

        // And the list is every npm lock the repository commits.
        $committed = [];

        foreach ((new Finder)->files()->in(base_path())->name('package-lock.json')
            ->exclude(['node_modules', 'vendor', 'storage', 'tests'])->notPath('node_modules') as $file) {
            $committed[] = str_replace('\\', '/', $file->getRelativePathname());
        }

        $this->assertNotSame([], $committed, 'no locks were found, so this compared nothing');
        $this->assertEqualsCanonicalizing($committed, array_column(\LockAge::LOCKS, 'lock'));
    }

    /**
     * 🛑 A package bundled inside another's tarball has no `resolved` of its
     * own: it passes when the package that bundles it is in the lock and from
     * the registry, whose date covers both, and is refused otherwise
     * (RM-776, B45-4).
     */
    public function test_a_bundled_entry_is_dated_by_the_package_that_bundles_it(): void
    {
        $base = self::lock(['tw-animate-css' => '1.4.0']);
        $head = self::decode(self::lock(['tw-animate-css' => '1.4.0']));
        $head['packages']['node_modules/tw-animate-css/node_modules/@emnapi/core'] = ['version' => '9.9.9', 'inBundle' => true];

        $this->assertSame([], \LockAge::problems($base, (string) json_encode($head), 7, self::recorded(...), $this->at(self::TW_1_5_0, '+1 year')));

        // A bundled entry under a package that is not from the registry is refused.
        $head['packages']['node_modules/tw-animate-css']['resolved'] = 'https://example.com/tw.tgz';
        $problems = \LockAge::problems($base, (string) json_encode($head), 7, self::recorded(...), $this->at(self::TW_1_5_0, '+1 year'));
        $this->assertContains('node_modules/tw-animate-css/node_modules/@emnapi/core is not a package from '.\LockAge::REGISTRY.', so its age cannot be read', $problems);

        // And one with no package around it at all.
        $orphan = self::decode(self::lock([]));
        $orphan['packages']['node_modules/@emnapi/core'] = ['version' => '9.9.9', 'inBundle' => true];
        $this->assertCount(1, \LockAge::problems(self::lock([]), (string) json_encode($orphan), 7, self::recorded(...), time()));
    }

    /**
     * The cooldown is read from `.npmrc` as npm reads it, and the repository's
     * is seven days. The CI entry point takes the larger of the base's and the
     * head's, so a pull request cannot shorten the window it is judged by.
     */
    public function test_the_cooldown_is_read_from_npmrc(): void
    {
        $this->assertSame(7, \LockAge::cooldown((string) file_get_contents(base_path('.npmrc'))));
        $this->assertSame(3, \LockAge::cooldown("# min-release-age=9\nmin-release-age = 3\n"));
        $this->assertSame(0, \LockAge::cooldown(null));
        $this->assertSame(0, \LockAge::cooldown("before=2026-01-01\n"));
        $this->assertStringContainsString('max(LockAge::cooldown(gate_scope_read($base', (string) file_get_contents(base_path('.github/scripts/lock-age.php')));
    }

    /** The registry's answer is read as the registry writes it. */
    public function test_a_registry_answer_is_read_for_its_date(): void
    {
        $document = (string) file_get_contents(base_path('tests/Fixtures/LockAge/tw-animate-css.json'));

        $this->assertSame(strtotime(self::TW_1_5_0), \LockAge::publishedIn($document, '1.5.0'));
        $this->assertNull(\LockAge::publishedIn($document, '0.0.1'));
        $this->assertNull(\LockAge::publishedIn('{"name":"x"}', '1.0.0'));
    }

    /**
     * Only a package name reaches the registry URL, and a scoped name is
     * encoded as the registry expects. A lock is pull-request input: a key
     * shaped like a path or a query must not choose what is fetched.
     */
    public function test_only_a_package_name_reaches_the_registry(): void
    {
        $this->assertSame('https://registry.npmjs.org/@lucide%2fvue', \LockAge::documentUrl('@lucide/vue'));
        $this->assertSame('https://registry.npmjs.org/cn', \LockAge::documentUrl('cn'));

        foreach (['../etc', 'a?b=1', 'a/b', '@x/y/z', 'A', 'x#y', ''] as $hostile) {
            try {
                \LockAge::documentUrl($hostile);
                $this->fail("[{$hostile}] reached the registry URL");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * 🛑 The check runs on every pull request, with no path filter, so a
     * ruleset can require it: behind audit.yml's filter a red result could
     * not block a merge (RM-776, B45-3).
     */
    public function test_the_workflow_runs_it_on_every_pull_request(): void
    {
        /** @var array{on: array<string, mixed>, jobs: array<string, array<string, mixed>>} $workflow */
        $workflow = Yaml::parseFile(base_path('.github/workflows/lock-age.yml'));
        $job = $workflow['jobs']['lock-age'] ?? [];
        $steps = is_array($job['steps'] ?? null) ? $job['steps'] : [];
        $run = implode("\n", array_map(static fn (mixed $step): string => is_array($step) && is_string($step['run'] ?? null) ? $step['run'] : '', $steps));

        $this->assertSame(['pull_request' => null], $workflow['on']);
        $this->assertArrayNotHasKey('if', $job);
        $this->assertStringContainsString('php .github/scripts/lock-age.php "$BASE" HEAD', $run);
        $this->assertArrayNotHasKey('continue-on-error', $job);
        $this->assertStringNotContainsString('|| true', $run);

        /** @var array{jobs: array<string, mixed>} $audit */
        $audit = Yaml::parseFile(base_path('.github/workflows/audit.yml'));
        $this->assertArrayNotHasKey('lock-age', $audit['jobs'], 'the check is back behind a path filter');
    }

    /**
     * A lock in npm's format, its entries at `node_modules/<path>`, each from the registry.
     *
     * @param  array<string, string>  $versions  path under node_modules => version
     */
    private static function lock(array $versions): string
    {
        $packages = ['' => ['name' => 'DocUp']];

        foreach ($versions as $path => $version) {
            $full = 'node_modules/'.$path;
            $name = substr($full, (int) strrpos($full, 'node_modules/') + strlen('node_modules/'));
            $packages[$full] = ['version' => $version, 'resolved' => \LockAge::REGISTRY.$name.'/-/'.$name.'-'.$version.'.tgz'];
        }

        return (string) json_encode(['name' => 'DocUp', 'lockfileVersion' => 3, 'requires' => true, 'packages' => $packages]);
    }

    /**
     * @return array{name: string, packages: array<string, array<string, mixed>>}
     */
    private static function decode(string $lock): array
    {
        /** @var array{name: string, packages: array<string, array<string, mixed>>} */
        return json_decode($lock, true, 512, JSON_THROW_ON_ERROR);
    }

    /** The registry, as recorded in tests/Fixtures/LockAge; null for a package not recorded. */
    private static function recorded(string $name, string $version): ?int
    {
        $file = base_path('tests/Fixtures/LockAge/'.$name.'.json');

        return is_file($file) ? \LockAge::publishedIn((string) file_get_contents($file), $version) : null;
    }

    private function at(string $when, string $offset): int
    {
        return (int) strtotime($offset, (int) strtotime($when));
    }
}
