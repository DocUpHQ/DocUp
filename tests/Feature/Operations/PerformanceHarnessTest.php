<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Commands\PerfMeasureCommand;
use App\Console\Commands\PerfSeedCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The §9.2 performance harness: `docup:perf:seed` and `docup:perf:measure`.
 *
 * 🛑 These tests guard the *refusals*, not the figures.
 *
 * A performance number cannot be asserted in CI — the runner's disk and the
 * developer's are different machines, and a threshold that passes on one is
 * noise on the other. What can be asserted, and what this phase learned the
 * hard way, is that the harness declines to produce a number it cannot stand
 * behind: an unseeded database, a search that matches nothing, a production
 * environment. Round 11 of the build log records four separate occasions on
 * which this command reported a fast figure for an empty query, so the guards
 * are the behaviour under test.
 *
 * The seeded scale itself (500 projects, 10,000 versions, 500,004 sections) is
 * far too large to build inside a test, which is exactly why the refusal path
 * is the thing worth asserting: it is the path a developer hits.
 */
final class PerformanceHarnessTest extends TestCase
{
    use RefreshDatabase;

    /**
     * 🛑 §9.2's figures are meaningless below §9.2's scale, and a fast number
     * from an empty table is the one most likely to be quoted.
     */
    #[Test]
    public function test_measuring_an_unseeded_database_is_refused(): void
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:perf:measure');

        $command
            ->expectsOutputToContain('Not at')
            ->expectsOutputToContain('docup:perf:seed')
            ->assertExitCode(1);
    }

    /**
     * The refusal names every table that is short, not merely the first.
     *
     * A developer who is told only about `projects` will seed projects, re-run,
     * and be told about `project_versions` — so the message lists all four.
     */
    #[Test]
    public function test_the_refusal_names_what_is_missing(): void
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:perf:measure');

        $command
            ->expectsOutputToContain('projects')
            ->expectsOutputToContain('search_documents')
            ->assertExitCode(1);
    }

    /**
     * 🛑 The seeder refuses in production, and there is no flag that overrides
     * it.
     *
     * The rows it writes are indistinguishable from real projects to
     * everything that lists, serves, bills or backs them up, so the refusal is
     * unconditional rather than a confirmation prompt. This test would fail if
     * somebody added a `--force`.
     */
    #[Test]
    public function test_the_seeder_refuses_in_production_with_no_override(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');

        /** @var PendingCommand $command */
        $command = $this->artisan('docup:perf:seed');

        $command
            ->expectsOutputToContain('Refusing to run in production')
            ->assertExitCode(1);

        $this->assertSame(
            0,
            DB::table('projects')->count(),
            'The production refusal must happen before anything is written.',
        );

        /*
         * The signature is read directly rather than inferred from behaviour:
         * a `--force` option would make the refusal above conditional, and the
         * test that proves the refusal would still pass while the guarantee
         * had gone.
         */
        $signature = (new \ReflectionClass(PerfSeedCommand::class))
            ->getDefaultProperties()['signature'] ?? '';

        $this->assertIsString($signature);
        $this->assertStringNotContainsString(
            '--force',
            $signature,
            '§9.2 seeding must have no production override. If one is genuinely '
            .'needed, that is an amendment, not a flag.',
        );
    }

    /**
     * Counts below one are rejected before any insert.
     *
     * Not pedantry: `--projects=0` would seed domains and sections with no
     * projects to hang them on, and the measurement would then refuse for a
     * reason that pointed at the wrong command.
     */
    #[Test]
    public function test_non_positive_counts_are_rejected(): void
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:perf:seed --projects=0');

        $command
            ->expectsOutputToContain('Counts must be positive')
            ->assertExitCode(1);
    }

    /**
     * 🛑 The budgets in the command are §9.2's, unmodified.
     *
     * §9.4 forbids lowering a committed threshold to make a phase pass, and a
     * benchmark is the easiest place in the codebase to do it quietly — one
     * edited constant and every run goes green. This test is the tripwire: the
     * three figures are §9.2's own, and changing one here fails CI rather than
     * producing a passing run.
     */
    #[Test]
    public function test_the_budgets_are_the_specified_ones(): void
    {
        $budgets = (new \ReflectionClass(PerfMeasureCommand::class))
            ->getConstant('BUDGETS');

        $this->assertSame(
            [
                'resolution' => 0.015,
                'authorisation' => 0.010,
                'search' => 0.200,
                'search_common' => 5.0,
                'manifest' => 0.001,
                'permission' => 0.005,
            ],
            $budgets,
            '§9.2: resolution p95 < 15 ms, authorisation p95 < 10 ms, search p95 < 200 ms '
            .'and < 5 s for a term in nearly every section, '
            .'manifest decode + longest-prefix match p99 < 1 ms, TLS permission endpoint < 5 ms from cache. '
            .'Lowering one of these to make a run pass is the thing §9.4 exists to prevent.',
        );
    }

    /**
     * 🛑 The scale the measurement demands is §9.2's stated scale.
     *
     * The same tripwire from the other side: a measurement that quietly
     * accepted 50,000 sections would report a comfortable search figure and
     * mean nothing, because §9.2's budget is defined at 500,000.
     */
    #[Test]
    public function test_the_required_scale_is_the_specified_one(): void
    {
        $scale = (new \ReflectionClass(PerfMeasureCommand::class))
            ->getConstant('REQUIRED_SCALE');

        $this->assertSame(
            [
                'projects' => 500,
                'project_versions' => 10_000,
                'domains' => 2_000,
                'search_documents' => 500_000,
            ],
            $scale,
            '§9.2 and §17 Phase 37: 500 projects, 10,000 versions, 2,000 domains, 500,000 sections.',
        );
    }

    /**
     * 🛑 A budget that was not measured is named, so the command fails
     * rather than exiting 0 without it (RM-148).
     *
     * Search printed its refusal and returned no rows, and the command still
     * exited 0. A caller reading the exit status saw a pass for a budget
     * nobody timed.
     */
    #[Test]
    public function test_an_unmeasured_budget_is_named(): void
    {
        $row = ['samples' => 200];
        $measured = ['resolution' => $row, 'authorisation' => $row, 'search: rare term (<1% of corpus)' => $row, 'search_common: corpus-wide term (>95%)' => $row, 'manifest' => $row, 'permission' => $row];

        $this->assertSame([], PerfMeasureCommand::unmeasured($measured));
        $this->assertSame(['search', 'search_common', 'manifest', 'permission'], PerfMeasureCommand::unmeasured(['resolution' => $row, 'authorisation' => $row]));
        $this->assertSame(['resolution'], PerfMeasureCommand::unmeasured(array_diff_key($measured, ['resolution' => true])));
        $this->assertSame(
            ['authorisation', 'search'],
            PerfMeasureCommand::unmeasured([...$measured, 'authorisation' => ['samples' => 0], 'search: mid term' => ['samples' => 0]]),
        );
        // A label that only begins with a budget's name is not that budget.
        $this->assertSame(['search'], PerfMeasureCommand::unmeasured([...array_diff_key($measured, ['search: rare term (<1% of corpus)' => true]), 'searchable' => $row]));
    }

    /**
     * 🛑 Every seeded version is published, as a completed build leaves it,
     * and `--fresh` removes the manifests with the versions (RM-148).
     *
     * An unpublished version is not servable. The resolver returns early for
     * it and search leaves it out of every scope, so a seed of unpublished
     * versions timed an early exit as resolution and left search with
     * nothing to find.
     */
    #[Test]
    public function test_every_seeded_version_is_published_and_a_fresh_seed_removes_it(): void
    {
        /** @var PendingCommand $seed */
        $seed = $this->artisan('docup:perf:seed --projects=2 --versions-per-project=3 --domains=2 --sections=2000');
        $seed->assertExitCode(0)->run();

        $versions = DB::table('project_versions')->get(['id', 'published', 'published_manifest_id']);

        $this->assertCount(6, $versions);

        foreach ($versions as $version) {
            $this->assertSame(1, (int) $version->published);
            $this->assertSame(
                $version->id,
                DB::table('project_version_manifests')->where('id', $version->published_manifest_id)->value('project_version_id'),
                'each version is published through its own manifest',
            );
        }

        /** @var PendingCommand $seed */
        $seed = $this->artisan('docup:perf:seed --fresh --projects=1 --versions-per-project=2 --domains=1 --sections=2000');

        $seed->assertExitCode(0)->run();

        $this->assertSame(2, DB::table('project_versions')->count());
        $this->assertSame(2, DB::table('project_version_manifests')->count(), 'the first seed\'s manifests went with its versions');
    }

    /**
     * 🛑 The seeded search scope carries the levels the indexer writes
     * (RM-148).
     *
     * A NULL ceiling reads as `restricted`, failing closed since B-02, so a
     * seed that wrote one made every anonymous search a refusal, and the
     * search budget was never measured.
     */
    #[Test]
    public function test_seeded_search_scopes_carry_the_indexers_levels(): void
    {
        /** @var PendingCommand $seed */
        $seed = $this->artisan('docup:perf:seed --projects=4 --versions-per-project=4 --domains=4 --sections=8000');
        $seed->assertExitCode(0)->run();

        $rows = DB::table('search_mount_scopes as s')
            ->join('projects as p', 'p.id', '=', 's.project_id')
            ->join('project_versions as v', 'v.id', '=', 's.project_version_id')
            ->get(['s.scope', 's.min_access', 'p.visibility as project', 'v.visibility as version']);

        $this->assertCount(4, $rows);

        $order = ['public', 'authenticated', 'members', 'restricted'];

        foreach ($rows as $row) {
            $this->assertSame($row->project, $row->min_access, "the default component's ceiling is the project's visibility");
            $this->assertSame(
                $order[max(array_search($row->project, $order, true), array_search($row->version, $order, true))],
                $row->scope,
                'the scope is the strongest of project and version',
            );
        }

        $this->assertContains('public', array_column($rows->all(), 'scope'), 'an anonymous reader has something to search');
    }

    /** The manifest budget is judged at p99, as §9.2 states it; others at p95. */
    #[Test]
    public function test_the_gated_figure_is_the_stated_percentile(): void
    {
        $this->assertSame(0.002, PerfMeasureCommand::gatedFigure(['p95' => 0.001, 'p99' => 0.002, 'gated' => 'p99']));
        $this->assertSame(0.001, PerfMeasureCommand::gatedFigure(['p95' => 0.001, 'p99' => 0.002]));
        $this->assertSame(
            ['manifest' => 'p99', 'permission' => 'p99'],
            (new \ReflectionClass(PerfMeasureCommand::class))->getConstant('GATED'),
        );
    }
}
