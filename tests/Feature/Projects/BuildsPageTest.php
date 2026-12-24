<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Builds\FailureCatalogue;
use App\Builds\Log\BuildLog;
use App\Http\Controllers\Projects\BuildsController;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * RM-319 (§17 P48, D2): a project's builds in the dashboard, and one build's
 * reason for failing and its log.
 *
 * Reading only, on `project.view`, as the API's build and log routes ask.
 * These hold that a build is found only inside the project in the address
 * (§8.2.2), that the failure is the catalogue's sentence (§8.5.24) and that
 * the log is read a page at a time from where the page asks (§8.5.21).
 */
final class BuildsPageTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private Component $component;

    /** @var list<string> the builds whose log files this test wrote */
    private array $logs = [];

    protected function setUp(): void
    {
        parent::setUp();

        // A finished build's log is read from the artifact store once it has
        // left the spool. Faked, as every build test does: CI has no
        // /var/lib/docup to write the real one to, and a test must not
        // depend on the machine having one.
        Storage::fake('artifacts');

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Builds Co',
            'slug' => 'builds-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'guide', 'name' => 'Guide', 'visibility' => 'members']);
        $this->version = $this->version($this->project, 'latest');

        $this->component = new Component;
        $this->component->forceFill([
            'organisation_id' => $this->organisation->id,
            'key' => 'guide',
            'name' => 'Guide',
        ])->save();

        $context->forget();
    }

    protected function tearDown(): void
    {
        // The log spool is a directory, not the database: nothing rolls it back.
        foreach ($this->logs as $hex) {
            BuildLog::open($hex)->delete();
        }

        parent::tearDown();
    }

    /** The list is the project's builds, newest first, each with the way to open it. */
    public function test_the_list_is_the_projects_builds_newest_first(): void
    {
        $older = $this->build('published', minutesAgo: 30);
        $newer = $this->build('failed', minutesAgo: 5);

        $this->actingAs($this->personWith(Role::ProjectReader, $this->project));

        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->component('Projects/Builds')
                ->where('project.slug', 'guide')
                ->has('builds', 2)
                ->where('builds.0.id', bin2hex($newer->id))
                ->where('builds.0.state', 'failed')
                ->where('builds.0.version', 'latest')
                ->where('builds.0.href', $this->url('/'.bin2hex($newer->id)))
                ->where('builds.1.id', bin2hex($older->id))
                ->where('builds.1.state', 'published')
                ->where('pages', ['current' => 1, 'previous' => null, 'next' => null])
                ->where('t.title', __('dashboard.builds.title'))
                ->where('t.states.failed', __('dashboard.overview.states.failed')),
        );
    }

    /** More builds than a page holds are reached a page at a time. */
    public function test_the_list_is_read_a_page_at_a_time(): void
    {
        for ($i = 0; $i <= BuildsController::PER_PAGE; $i++) {
            $this->build('published', minutesAgo: $i + 1);
        }

        $this->actingAs($this->personWith(Role::ProjectReader, $this->project));

        $next = null;

        $this->get($this->url())->assertOk()->assertInertia(
            function (AssertableInertia $inertia) use (&$next): void {
                $inertia->has('builds', BuildsController::PER_PAGE)->where('pages.previous', null);
                $next = $inertia->toArray()['props']['pages']['next'];
            },
        );

        $this->assertIsString($next);
        $this->assertStringContainsString('page=2', $next);

        $this->get($next)->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->has('builds', 1)
                ->where('pages.current', 2)
                ->where('pages.next', null)
                ->where('pages.previous', static fn (mixed $previous): bool => is_string($previous)),
        );
    }

    /**
     * 🛑 The running count is read once for the page, not once per row: a
     * page of 25 counted the running builds 25 times (RM-806, B21-14).
     */
    public function test_a_full_page_counts_the_running_builds_once(): void
    {
        for ($i = 0; $i < BuildsController::PER_PAGE; $i++) {
            $this->build($i === 0 ? 'queued' : 'published', minutesAgo: $i + 1);
        }

        $this->actingAs($this->personWith(Role::ProjectReader, $this->project));

        $counts = 0;
        DB::listen(static function ($query) use (&$counts): void {
            if (str_contains((string) $query->sql, 'where `state` = ?') && str_contains((string) $query->sql, 'count(*)') && in_array('running', $query->bindings, true)) {
                $counts++;
            }
        });

        $this->get($this->url())->assertOk()->assertInertia(
            static fn (AssertableInertia $inertia): AssertableInertia => $inertia->has('builds', BuildsController::PER_PAGE),
        );

        $this->assertSame(1, $counts);
    }

    /**
     * 🛑 A request refused while it was planned, such as a deleted branch,
     * made no build, so its reason was on no page. The first page now lists
     * recent ones with the catalogue's sentence (RM-791, B13-20). A request
     * that made a build, and an old one, are not listed.
     */
    public function test_a_request_refused_before_a_build_says_why(): void
    {
        $refused = $this->inContext(fn (): BuildRequest => $this->request('failed', 'source.ref_not_found', minutesAgo: 5));
        $this->inContext(fn (): BuildRequest => $this->request('failed', 'source.ref_not_found', minutesAgo: 60 * 24 * (BuildsController::REFUSED_DAYS + 1)));
        $built = $this->build('failed', minutesAgo: 10);
        $this->inContext(fn (): BuildRequest => $this->request('failed', 'infra.runner_lost', minutesAgo: 10, buildId: $built->id));

        $this->actingAs($this->personWith(Role::ProjectReader, $this->project));

        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->has('refused', 1)
                ->where('refused.0.id', bin2hex($refused->id))
                ->where('refused.0.version', 'latest')
                ->where('refused.0.identifier', 'source.ref_not_found')
                ->where('refused.0.message', FailureCatalogue::message('source.ref_not_found'))
                ->where('t.refused', __('dashboard.builds.refused')),
        );

        $this->assertTrue(FailureCatalogue::has('source.ref_not_found'), 'the sentence shown is the fallback');
    }

    /** A failed build says why, in the catalogue's sentence, with its identifier (§8.5.24). */
    public function test_a_failed_build_says_why(): void
    {
        $identifier = (string) array_key_first(FailureCatalogue::all());
        $build = $this->build('failed', minutesAgo: 5, extra: ['failure_identifier' => $identifier, 'exit_code' => 2]);

        $this->actingAs($this->personWith(Role::ProjectReader, $this->project));

        $this->get($this->url('/'.bin2hex($build->id)))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->component('Projects/Build')
                ->where('build.id', bin2hex($build->id))
                ->where('build.state', 'failed')
                ->where('build.kind', 'full')
                ->where('build.version', 'latest')
                ->where('build.exit_code', 2)
                ->where('build.failure.identifier', $identifier)
                ->where('build.failure.message', FailureCatalogue::message($identifier))
                ->where('builds_href', $this->url())
                ->where('log.lines', [])
                ->where('log.complete', true),
        );
    }

    /**
     * The log is read a page at a time, from the line the address names
     * (§8.5.21), and a build still running is not presented as finished.
     */
    public function test_the_log_is_read_a_page_at_a_time_from_where_the_page_asks(): void
    {
        config()->set('builds.log_page_lines', 2);

        $build = $this->build('running', minutesAgo: 1, extra: ['finished_at' => null]);
        $hex = bin2hex($build->id);

        $this->logs[] = $hex;
        $log = BuildLog::open($hex);
        $log->append('first');
        $log->append('second');
        $log->append('third', 'err');
        $log->close();

        $this->actingAs($this->personWith(Role::ProjectReader, $this->project));

        $this->get($this->url('/'.$hex))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('log.from', 1)
                ->has('log.lines', 2)
                ->where('log.lines.0.text', 'first')
                ->where('log.lines.0.seq', 1)
                ->where('log.lines.1.text', 'second')
                ->where('log.next', 3)
                ->where('log.complete', false),
        );

        $this->get($this->url('/'.$hex.'?from=3'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('log.from', 3)
                ->has('log.lines', 1)
                ->where('log.lines.0.text', 'third')
                ->where('log.lines.0.stream', 'err')
                ->where('log.next', null),
        );

        // A `from` that is not a line number reads from the first line.
        $this->get($this->url('/'.$hex.'?from=-4'))->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia->where('log.from', 1),
        );
    }

    /**
     * 🛑 §8.2.2: a build is found only inside the project in the address.
     * Another project's build, and anything that is not a build's identifier,
     * do not exist.
     */
    public function test_a_build_is_found_only_inside_its_own_project(): void
    {
        $other = $this->inContext(fn (): Project => Project::query()->create([
            'slug' => 'other', 'name' => 'Other', 'visibility' => 'members',
        ]));
        $theirs = $this->build('published', minutesAgo: 5, version: $this->inContext(fn (): ProjectVersion => $this->version($other, 'latest')));

        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->get($this->url('/'.bin2hex($theirs->id)))->assertNotFound();
        $this->get($this->url('/not-a-build'))->assertNotFound();
        $this->get($this->url('/'.str_repeat('0', 32)))->assertNotFound();

        // And the list holds only this project's.
        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia->has('builds', 0),
        );
    }

    /** 🛑 §8.2.2: neither page exists for somebody who may not view the project. */
    public function test_somebody_who_may_not_view_the_project_gets_404(): void
    {
        $build = $this->build('published', minutesAgo: 5);

        $other = $this->inContext(fn (): Project => Project::query()->create([
            'slug' => 'sealed', 'name' => 'Sealed', 'visibility' => 'restricted',
        ]));

        $this->actingAs($this->personWith(Role::ProjectReader, $other));

        $this->get($this->url())->assertNotFound();
        $this->get($this->url('/'.bin2hex($build->id)))->assertNotFound();
    }

    private function url(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/projects/guide/builds'.$path;
    }

    /** @param  array<string, mixed>  $extra */
    private function build(string $state, int $minutesAgo, array $extra = [], ?ProjectVersion $version = null): Build
    {
        $finished = Carbon::now()->subMinutes($minutesAgo);

        $build = new Build;
        $build->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => ($version ?? $this->version)->id,
            'component_id' => $this->component->id,
            'content_key' => hash('sha256', bin2hex(random_bytes(16))),
            'state' => $state,
            'kind' => 'full',
            'file_count' => 2,
            'total_bytes' => 64,
            'queued_at' => $finished->copy()->subMinutes(2),
            'started_at' => $finished->copy()->subMinute(),
            'finished_at' => $finished,
            'created_at' => $finished,
            ...$extra,
        ])->save();

        return $build;
    }

    private function request(string $state, string $outcome, int $minutesAgo, ?string $buildId = null): BuildRequest
    {
        $request = new BuildRequest;
        $request->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $this->version->id,
            'component_id' => $this->component->id,
            'trigger' => 'manual',
            'state' => $state,
            'outcome_identifier' => $outcome,
            'build_id' => $buildId,
            'created_at' => Carbon::now()->subMinutes($minutesAgo),
        ])->save();

        return $request;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inContext(callable $work): mixed
    {
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);

        try {
            return $work();
        } finally {
            $context->forget();
        }
    }

    private function version(Project $project, string $slug): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'members',
        ])->save();

        return $version;
    }

    /** A role on the organisation when no project is given, on that project otherwise. */
    private function personWith(Role $role, ?Project $project): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => $project === null ? 'organisation' : 'project',
            'scope_id' => $project === null ? $this->organisation->id : $project->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
