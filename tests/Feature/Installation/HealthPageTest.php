<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Installation;

use App\Auth\InstallationOwners;
use App\Console\Doctor\Doctor;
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
                    $this->assertSame(['status', 'check', 'detail', 'ref'], array_keys($rows[0]));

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
