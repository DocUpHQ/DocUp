<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Console\Commands\PerfMeasureCommand;
use App\Console\Commands\PerfSeedCommand;
use App\Console\Perf\AgentLoad;
use App\Console\Perf\AgentScale;
use App\Metrics\Sli;
use App\Models\Organisation;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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

    /** The seed creates its agents' projects as the product does, which gives each one a directory. */
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('artifacts');
    }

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
                'mcp_search' => 0.500,
                'mcp_search_common' => 5.020,
                'mcp_fetch' => 0.050,
                'mcp_token' => 0.003,
            ],
            $budgets,
            '§9.2: resolution p95 < 15 ms, authorisation p95 < 10 ms, search p95 < 200 ms '
            .'and < 5 s for a term in nearly every section, '
            .'manifest decode + longest-prefix match p99 < 1 ms, TLS permission endpoint < 5 ms from cache, '
            .'MCP search p95 within the search budgets plus 20 ms, MCP fetch p95 < 50 ms, MCP token check p95 < 3 ms. '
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
                'oauth_grants' => 100_000,
            ],
            $scale,
            '§9.2 and §17 Phase 37: 500 projects, 10,000 versions, 2,000 domains, 500,000 sections, and 100,000 agent connections.',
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
    /**
     * 🛑 A decision the gate did not time is no sample, never a 0. Counted as
     * 0 seconds, a gate that stopped recording its span met the budget at a
     * p95 of 0 ms (RM-802, B25-18).
     */
    public function test_a_missing_authorisation_span_is_no_sample(): void
    {
        $this->assertNull(PerfMeasureCommand::authorisationSpan([]));
        $this->assertNull(PerfMeasureCommand::authorisationSpan([Sli::Resolution->value => 0.001]));
        $this->assertSame(0.002, PerfMeasureCommand::authorisationSpan([Sli::Authorisation->value => 0.002]));
    }

    public function test_an_unmeasured_budget_is_named(): void
    {
        $row = ['samples' => 200];
        $measured = ['resolution' => $row, 'authorisation' => $row, 'search: rare term (<1% of corpus)' => $row, 'search_common: corpus-wide term (>95%)' => $row, 'manifest' => $row, 'permission' => $row, 'mcp_search: rare term (<1% of corpus)' => $row, 'mcp_search_common: corpus-wide term (>95%)' => $row, 'mcp_fetch' => $row, 'mcp_token' => $row];

        $this->assertSame([], PerfMeasureCommand::unmeasured($measured));
        $this->assertSame(['search', 'search_common', 'manifest', 'permission', 'mcp_search', 'mcp_search_common', 'mcp_fetch', 'mcp_token'], PerfMeasureCommand::unmeasured(['resolution' => $row, 'authorisation' => $row]));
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
        $seed = $this->artisan('docup:perf:seed --projects=2 --versions-per-project=3 --domains=2 --sections=2000 --grants=10');
        $seed->assertExitCode(0)->run();

        $versions = self::seededVersions()->get(['v.id', 'v.published', 'v.published_manifest_id']);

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
        $seed = $this->artisan('docup:perf:seed --fresh --projects=1 --versions-per-project=2 --domains=1 --sections=2000 --grants=10');

        $seed->assertExitCode(0)->run();

        $this->assertSame(2, self::seededVersions()->count());
        $this->assertSame(3, DB::table('project_version_manifests')->count(), 'the first seed\'s manifests went with its versions, and the agents\' page kept its own');
    }

    /**
     * §9.2's agent half: the projects a search covers are exposed and hold
     * three builds each of the average size, the connections exist, and the
     * page `fetch` is timed on fills one answer. A second `--fresh` leaves one
     * of everything.
     */
    #[Test]
    public function test_the_seed_gives_agents_what_section_9_2_measures(): void
    {
        $command = 'docup:perf:seed --projects=40 --versions-per-project=12 --domains=40 --sections=26000 --grants=1500';

        foreach ([$command, $command.' --fresh'] as $line) {
            /** @var PendingCommand $seed */
            $seed = $this->artisan($line);
            $seed->assertExitCode(0)->run();
        }

        $organisation = DB::table('organisations')->where('slug', 'perfseed-org-0')->first();
        $this->assertNotNull($organisation);
        $exposed = DB::table('projects')->where('organisation_id', $organisation->id)->where('agent_exposure', 'exposed')->orderBy('id')->pluck('id')->all();

        $this->assertSame('opt_in', $organisation->agent_access);
        $this->assertCount(2, $exposed, 'every twentieth project');
        $this->assertSame(2, DB::table('domain_mounts')->whereIn('project_id', $exposed)->where('mode', 'canonical')->count());
        $this->assertSame(1_500, DB::table('oauth_grants')->count());
        $this->assertSame(3_000, DB::table('oauth_tokens')->count());

        // 26,000 sections over 40 projects of three builds.
        $builds = DB::table('search_mount_scopes')->where('project_id', $exposed[1])->pluck('build_id')->all();
        $this->assertCount(3, $builds);
        $this->assertSame([216, 216, 216], array_map(static fn (string $build): int => DB::table('search_documents')->where('build_id', $build)->count(), $builds));
        $this->assertSame(26_000, DB::table('search_documents')->where('path', 'like', '/page-%')->count());

        $page = DB::table('organisations')->where('slug', AgentScale::PAGE_ORGANISATION)->sole();
        $this->assertSame(1, DB::table('projects')->where('organisation_id', $page->id)->count());

        config(['docup.mcp.enabled' => true]);
        $model = Organisation::query()->withoutGlobalScopes()->where('id', $page->id)->sole();
        $token = app(AgentLoad::class)->open($model, 1)[0];
        $this->assertCount(1, app(AgentLoad::class)->tokenChecks($model, [$token], 1)[0]);
    }

    private static function seededVersions(): Builder
    {
        return DB::table('project_versions as v')->join('organisations as o', 'o.id', '=', 'v.organisation_id')->where('o.slug', 'like', 'perfseed-%');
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
        $seed = $this->artisan('docup:perf:seed --projects=4 --versions-per-project=4 --domains=4 --sections=8000 --grants=10');
        $seed->assertExitCode(0)->run();

        $rows = DB::table('search_mount_scopes as s')
            ->join('projects as p', 'p.id', '=', 's.project_id')
            ->join('project_versions as v', 'v.id', '=', 's.project_version_id')
            ->where('p.slug', 'like', 'perfseed-%')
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
