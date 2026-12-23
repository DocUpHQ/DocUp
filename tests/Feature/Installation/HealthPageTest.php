<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Installation;

use App\Auth\InstallationOwners;
use App\Console\Doctor\Doctor;
use App\Dashboard\HealthExplanations;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The installation's health in the dashboard (§8.1.9, RM-321).
 *
 * 🛑 The page and `docup:doctor` run one list of checks ({@see Doctor}).
 * These hold that they report the same rows, that the page puts what needs
 * doing first, and that nobody but the owner can read it.
 */
final class HealthPageTest extends TestCase
{
    use DatabaseTransactions;

    /** 🛑 The page reports every check the command does, with the same results. */
    public function test_the_page_and_the_command_report_the_same_checks(): void
    {
        $owner = User::factory()->create();
        app(InstallationOwners::class)->grant($owner, 'test');

        Artisan::call('docup:doctor', ['--json' => true]);
        /** @var list<array{status: string, check: string, detail: string, ref: string}> $command */
        $command = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(count(Doctor::CHECKS), array_unique(array_map(static fn (string $c): string => $c, Doctor::CHECKS)));
        $this->assertNotSame([], $command);

        $this->actingAs($owner)->get('/installation/health')->assertOk()
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p
                ->component('Installation/Health')
                ->where('checks', function ($rows) use ($command): bool {
                    $rows = array_values(is_iterable($rows) ? iterator_to_array($rows) : []);
                    $byName = static fn (array $list): array => array_combine(array_column($list, 'check'), array_column($list, 'status'));

                    // The same checks with the same results; only the order differs.
                    $this->assertEqualsCanonicalizing($byName($command), $byName($rows));
                    // RM-335: no specification reference reaches the page.
                    $this->assertSame(['status', 'check', 'key', 'detail'], array_keys($rows[0]));

                    return true;
                })
                ->where('counts.fail', count(array_filter($command, static fn (array $r): bool => $r['status'] === 'fail')))
                ->where('counts.warn', count(array_filter($command, static fn (array $r): bool => $r['status'] === 'warn')))
                ->where('counts.pass', count(array_filter($command, static fn (array $r): bool => $r['status'] === 'pass')))
                ->where('checked_at', fn ($at): bool => is_string($at) && str_ends_with($at, ' UTC')));
    }

    /** Failures first, then warnings, then the rest, keeping the command's order within each. */
    public function test_what_needs_doing_comes_first(): void
    {
        $owner = User::factory()->create();
        app(InstallationOwners::class)->grant($owner, 'test');

        $this->actingAs($owner)->get('/installation/health')
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p->where('checks', function ($rows): bool {
                $statuses = array_column(array_values(is_iterable($rows) ? iterator_to_array($rows) : []), 'status');
                $rank = ['fail' => 0, 'warn' => 1, 'pending' => 2, 'pass' => 3];
                $ranks = array_map(static fn (string $s): int => $rank[$s], $statuses);
                $sorted = $ranks;
                sort($sorted);

                $this->assertSame($sorted, $ranks);

                return true;
            }));
    }

    /** 🛑 §8.2.2: anybody but the owner gets 404, and the page is not run for them. */
    public function test_anybody_else_is_not_found(): void
    {
        $this->get('/installation/health')->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get('/installation/health')->assertNotFound();
    }

    /**
     * RM-335: every check the command can report, under every name it uses,
     * has plain words for what it is for and what to do, in both languages.
     *
     * The names are read from the checks' source, so a check added later
     * without an explanation fails here rather than reaching the page as the
     * generic sentence.
     */
    public function test_every_check_has_plain_words_in_both_languages(): void
    {
        $names = [];

        foreach (glob(app_path('Console/Doctor/Checks/*.php')) ?: [] as $file) {
            $source = (string) file_get_contents($file);
            preg_match_all('/->(?:pass|warn|fail|pending)\(\s*\'([^\']+)\'/', $source, $literal);
            preg_match_all('/\$(?:name|label) = \'([^\']+)\'/', $source, $assigned);
            $names = [...$names, ...$literal[1], ...$assigned[1]];
        }

        // The names a check builds per thing it looks at.
        $names = [...$names, 'Audit log partitions', 'Docs DNS wildcard', 'Unsafe mode: DOCUP_UNSAFE_SINGLE_ORIGIN'];

        $this->assertGreaterThan(50, count(array_unique($names)));

        foreach (['en', 'fr'] as $locale) {
            foreach (array_unique($names) as $name) {
                $key = HealthExplanations::keyFor($name);

                foreach (['about', 'fix'] as $part) {
                    $text = __("dashboard.health.explain.{$key}.{$part}", [], $locale);
                    $this->assertIsString($text);
                    $this->assertNotSame("dashboard.health.explain.{$key}.{$part}", $text, "{$locale}: {$name} has no {$part}");
                    $this->assertDoesNotMatchRegularExpression('/SPEC|§/', $text);
                }
            }
        }
    }

    /**
     * 🛑 RM-693 (§8.22.1): a fix names only files and commands that exist.
     * One sent owners to `deploy/build-network-self-test.sh`, which does
     * not exist, and one told them to run migrations that create no guard.
     */
    public function test_every_fix_names_only_files_and_commands_that_exist(): void
    {
        $commands = array_keys(Artisan::all());
        $checked = 0;

        foreach (['en', 'fr'] as $locale) {
            $explanations = __('dashboard.health.explain', [], $locale);
            $this->assertIsArray($explanations);

            foreach ($explanations as $key => $parts) {
                $fix = is_array($parts) && is_string($parts['fix'] ?? null) ? $parts['fix'] : '';

                preg_match_all('#\bdeploy/[\w./-]+\w#', $fix, $paths);
                foreach ($paths[0] as $path) {
                    $checked++;
                    $this->assertFileExists(base_path($path), "{$locale}: {$key} sends the owner to {$path}");
                }

                preg_match_all('/\bdocup:[a-z:-]+[a-z]/', $fix, $named);
                foreach ($named[0] as $command) {
                    $checked++;
                    $this->assertContains($command, $commands, "{$locale}: {$key} names {$command}, which does not exist");
                }
            }
        }

        $this->assertGreaterThan(0, $checked, 'no fix names a file or a command, so this measured nothing');
    }

    public function test_a_check_named_per_thing_shares_one_explanation(): void
    {
        $this->assertSame('partitions', HealthExplanations::keyFor('Audit events partitions'));
        $this->assertSame('dns_wildcard', HealthExplanations::keyFor('Preview DNS wildcard'));
        $this->assertSame('unsafe_mode', HealthExplanations::keyFor('Unsafe mode: DOCUP_UNSAFE_SINGLE_ORIGIN'));
        $this->assertSame('private_asset_containment', HealthExplanations::keyFor('Private-asset containment'));
        $this->assertSame('hsts', HealthExplanations::keyFor('HSTS'));
    }

    /** Every word the page shows has a French twin. */
    public function test_every_message_has_both_languages(): void
    {
        $en = __('dashboard.health', [], 'en');
        $fr = __('dashboard.health', [], 'fr');

        $this->assertIsArray($en);
        $this->assertIsArray($fr);
        $this->assertSame(array_keys($en), array_keys($fr));
        $this->assertSame('Passing', __('dashboard.health.states.pass', [], 'en'));
    }
}
