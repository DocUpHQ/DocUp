<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Auth\OrganisationContext;
use App\Builds\BuildGovernor;
use App\Builds\Jobs\RunBuild;
use App\Builds\LostBuilds;
use App\Builds\Stage;
use App\Builds\StepLease;
use App\Builds\StepRecorder;
use App\Builds\WaitingRequests;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\BuildStep;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 🛑 RM-453: a build whose worker was killed must end, because a version may have
 * one running build of each component (§10.3). It stayed `running` for ever, and
 * every later push and "Build now" was told one was already in flight.
 */
final class LostBuildsTest extends TestCase
{
    use DatabaseTransactions;

    private ProjectVersion $version;

    private Component $component;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $organisation = Organisation::query()->create(['name' => 'Lost Co', 'slug' => 'lost-'.bin2hex(random_bytes(4))]);
        $context->for($organisation->id);

        $project = Project::query()->create(['slug' => 'lost-'.bin2hex(random_bytes(3)), 'name' => 'Docs', 'visibility' => 'public']);
        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $organisation->id, 'project_id' => $project->id,
            'slug' => 'latest', 'kind' => 'channel', 'language' => 'en', 'visibility' => 'public',
        ])->save();
        $project->forceFill(['default_version_id' => $this->version->id, 'consecutive_build_failures' => 3])->save();
        $this->component = $this->newComponent();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    public function test_a_build_whose_worker_was_killed_is_failed_and_the_next_one_can_start(): void
    {
        [$build, $request] = $this->running(Stage::Build);

        try {
            DB::transaction(fn (): array => $this->running(Stage::Plan));
            $this->fail('the premise: one running build is the limit');
        } catch (UniqueConstraintViolationException) {
            // §10.3.
        }

        $this->travel(5)->minutes();
        Artisan::call('docup:builds:settle-lost');
        $this->assertStringContainsString('1 build(s) had lost their worker', Artisan::output());

        $build->refresh();
        $this->assertSame('failed', $build->state);
        $this->assertSame('infra', $build->failure_class);
        $this->assertSame('infra.runner_lost', $build->failure_identifier);
        $this->assertNotNull($build->finished_at);

        $request->refresh();
        $this->assertSame(['failed', 'infra.runner_lost'], [$request->state, $request->outcome_identifier]);
        $this->assertSame($build->id, $request->build_id);

        $steps = BuildStep::query()->where('build_id', $build->id)->pluck('state', 'stage')->all();
        $this->assertSame('failed', $steps['build']);
        $this->assertSame('skipped', $steps['collect']);
        $this->assertSame('succeeded', $steps['fetch']);

        $this->assertDatabaseHas('audit_events', ['action' => 'build.failed', 'subject_id' => $build->id]);
        [$next] = $this->running(Stage::Plan);
        $this->assertSame('running', $next->state, '🛑 the version could not be built again');
    }

    /** The other component of the same site is another build (RM-455). */
    public function test_two_components_of_a_version_build_at_the_same_time(): void
    {
        $this->running(Stage::Build);
        $this->component = $this->newComponent();

        $this->assertSame('running', $this->running(Stage::Build)[0]->state);
    }

    public function test_a_build_somebody_is_working_on_is_left_alone(): void
    {
        [$build] = $this->running(Stage::Build);
        $this->travel(5)->minutes();

        // Renewed just now, by a worker that is alive.
        BuildStep::query()->where('build_id', $build->id)->where('state', 'running')->update(['lease_expires_at' => now()->addSeconds(40)]);
        $this->assertSame(0, app(LostBuilds::class)->settleAll());

        // Late to renew by less than a lease.
        BuildStep::query()->where('build_id', $build->id)->where('state', 'running')->update(['lease_expires_at' => now()->subSeconds(30)]);
        $this->assertSame(0, app(LostBuilds::class)->settleAll());

        // Between two steps, a moment ago.
        BuildStep::query()->where('build_id', $build->id)->where('state', 'running')->update(['state' => 'succeeded', 'lease_expires_at' => null]);
        $this->assertSame(0, app(LostBuilds::class)->settleAll());

        $this->travel(20)->minutes();
        $this->assertSame(1, app(LostBuilds::class)->settleAll(), 'and never between two steps for that long');
    }

    /** Storing a large site is one step of the worker's own, with nothing to renew its hold from inside. */
    public function test_a_step_the_worker_does_itself_is_held_for_as_long_as_it_may_take(): void
    {
        [$build] = $this->running(Stage::Store);
        $this->travel(20)->minutes();
        $this->assertSame(0, app(LostBuilds::class)->settleAll());

        $this->travel(20)->minutes();
        $this->assertSame(1, app(LostBuilds::class)->settleAll());
        $this->assertSame('failed', $build->refresh()->state);
    }

    /** An upload has no steps. Its process can be killed as well. */
    public function test_an_upload_that_was_cut_off_does_not_hold_its_version_for_ever(): void
    {
        $build = $this->build(null);
        $this->travel(50)->minutes();
        $this->assertSame(0, app(LostBuilds::class)->settleAll());

        $this->travel(20)->minutes();
        $this->assertSame(1, app(LostBuilds::class)->settleAll());
        $this->assertSame('failed', $build->refresh()->state);
    }

    /** What the queue calls when a job throws, outlives every limit or is handed out a second time. */
    public function test_a_job_that_failed_settles_what_it_had_begun(): void
    {
        [$build, $request] = $this->running(Stage::Build);
        (new RunBuild($request->id))->failed(new \RuntimeException('killed'));

        $this->assertSame('failed', $build->refresh()->state);
        $this->assertSame('infra.runner_lost', $request->refresh()->outcome_identifier);

        // Before there was a build: the request alone.
        $waiting = $this->request();
        (new RunBuild($waiting->id))->failed();
        $this->assertSame(['failed', null], [$waiting->refresh()->state, $waiting->build_id]);

        // And one that ended keeps its end.
        $done = $this->request();
        $done->settle('completed', 'completed.published');
        (new RunBuild($done->id))->failed();
        $this->assertSame('completed', $done->refresh()->state);
    }

    public function test_a_worker_learns_that_its_step_was_taken_from_it(): void
    {
        config(['builds.lease_renew_seconds' => 1]);
        [$build] = $this->running(Stage::Build);
        $step = BuildStep::query()->where('build_id', $build->id)->where('stage', 'build')->sole();
        $lease = new StepLease(new StepRecorder('worker'), $step);

        $this->assertTrue($lease->keep(), 'not time yet');
        usleep(1_100_000);
        $this->assertTrue($lease->keep());
        $this->assertSame(1, (int) $step->refresh()->getAttribute('lease_renewals'));

        $this->travel(5)->minutes();
        app(LostBuilds::class)->settleAll();
        usleep(1_100_000);
        $this->assertFalse($lease->keep());
    }

    /** 🛑 A build with no end has no failure class, which read as a success and cleared the count (§8.5.17). */
    public function test_the_governor_does_not_take_an_unfinished_build_for_a_success(): void
    {
        [$build] = $this->running(Stage::Build);
        app(BuildGovernor::class)->record($build);

        $this->assertSame(3, $this->version->project?->refresh()->consecutive_build_failures);
    }

    public function test_it_runs_every_minute_and_the_worker_is_given_time_to_finish(): void
    {
        $events = array_filter(app(Schedule::class)->events(), static fn ($event): bool => str_contains((string) $event->command, 'docup:builds:settle-lost'));
        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', array_values($events)[0]->expression);

        /** @var array{services: array<string, array<string, mixed>>} $compose */
        $compose = Yaml::parseFile(base_path('compose.yaml'), Yaml::PARSE_CUSTOM_TAGS);
        $this->assertSame('10m', $compose['services']['worker']['stop_grace_period'] ?? null, 'Compose kills it after ten seconds otherwise');
    }

    /**
     * 🛑 RM-572 (§8.5.4): a request held behind its version's build is queued
     * again once that build ends, and not before.
     *
     * It was settled `superseded`, so with two workers a push that arrived
     * during a build was never built.
     */
    public function test_a_held_request_is_queued_once_its_version_is_free(): void
    {
        Queue::fake();
        [$build] = $this->running(Stage::Build);
        $held = $this->request();
        WaitingRequests::hold($held);

        $this->assertSame(0, app(WaitingRequests::class)->release(), 'a held request was queued while its version was building');
        Queue::assertNothingPushed();

        $build->forceFill(['state' => 'published', 'finished_at' => now()])->save();

        $this->assertSame(1, app(WaitingRequests::class)->release());
        Queue::assertPushed(RunBuild::class, 1);
        $this->assertSame('queued', $held->refresh()->state);
        $this->assertNull($held->outcome_identifier);
    }

    /** RM-572: a held request a newer one has overtaken is the one superseded (§8.5.4). */
    public function test_a_held_request_overtaken_by_a_newer_one_is_superseded(): void
    {
        Queue::fake();
        $held = $this->request();
        WaitingRequests::hold($held);
        $newer = $this->request();

        app(WaitingRequests::class)->release();

        $this->assertSame('superseded', $held->refresh()->state);
        $this->assertSame('superseded.newer_request', $held->outcome_identifier);
        $this->assertSame('queued', $newer->refresh()->state);
    }

    /** @return array{0: Build, 1: BuildRequest} a build whose worker holds this stage */
    private function running(Stage $at): array
    {
        $request = $this->request();
        $build = $this->build($request);
        $recorder = new StepRecorder('worker');

        foreach ($recorder->createPipeline($build) as $step) {
            if ($step->stage->sequence() > $at->sequence()) {
                break;
            }

            $recorder->claim($step);

            if ($step->stage !== $at) {
                $recorder->succeed($step);
            }
        }

        return [$build, $request];
    }

    private function request(): BuildRequest
    {
        $request = new BuildRequest;
        $request->forceFill([
            'organisation_id' => $this->version->organisation_id,
            'project_version_id' => $this->version->id,
            'component_id' => $this->component->id,
            'trigger' => 'manual',
            'state' => 'queued',
        ])->save();

        return $request;
    }

    private function build(?BuildRequest $request): Build
    {
        $build = new Build;
        $build->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->version->organisation_id,
            'project_version_id' => $this->version->id,
            'component_id' => $this->component->id,
            'build_request_id' => $request?->id,
            'content_key' => hash('sha256', random_bytes(16)),
            'state' => 'running',
            'started_at' => now(),
        ])->save();

        return $build;
    }

    private function newComponent(): Component
    {
        return Component::query()->create(['key' => 'part-'.bin2hex(random_bytes(3)), 'name' => 'Part', 'min_access' => 'public']);
    }
}
