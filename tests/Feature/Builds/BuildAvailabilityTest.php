<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Auth\OrganisationContext;
use App\Builds\BuildPipeline;
use App\Builds\BuildTrigger;
use App\Builds\FailureCatalogue;
use App\Builds\Runner\Spool;
use App\Egress\DnsResolver;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\FakeDnsResolver;
use Tests\TestCase;

/**
 * §8.1.7's hosting-only mode and §8.5.10's fork policy — the two ways a
 * build is refused before anything runs.
 *
 * > §8.1.7: "The system MUST support a `hosting-only` mode
 * > (`DOCUP_BUILDS_ENABLED=false`) in which no repository code is executed
 * > anywhere … This is the single most important enterprise concession: it
 * > lets a security team adopt DocUp with the RCE surface removed."
 *
 * > §8.5.10: "Fork and pull-request builds MUST receive **no secrets at
 * > all** … Fork-PR builds MUST be **off by default** with an explicit
 * > opt-in and a written threat statement."
 *
 * 🛑 **Refused, never queued.** §17 is explicit that a trigger in
 * hosting-only mode is "refused with a stable identifier rather than queued
 * forever", and the reason is what an author sees: a request sitting in
 * `queued` on an installation that has deliberately removed its runner
 * looks exactly like a busy queue. Nothing distinguishes "we will never
 * build this" from "we have not built it yet" except saying so.
 *
 * No container runs in this file. Every refusal here happens before the
 * plan is resolved, which is the point of testing it.
 */
final class BuildAvailabilityTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private Component $component;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * 🛑 This file's subject is the two POLICY refusals, so it supplies
         * its own §8.5.12 verdict rather than depending on a runner having
         * written one. Without this the pipeline refuses every build with
         * `infra.sandbox_self_test_failed` before reaching the gate under
         * test — correct behaviour, and a precondition rather than a
         * result. The test that IS about the missing verdict overrides the
         * spool again, below.
         */
        config()->set('builds.spool', sys_get_temp_dir().'/docup-avail-'.bin2hex(random_bytes(6)));
        $spool = Spool::fromConfig();
        $spool->ensure();
        $spool->writeSelfTest(true, 'supplied by '.self::class);
        $this->app->instance(Spool::class, $spool);

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Availability Co',
            'slug' => 'avail-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $slug = 'avail-'.bin2hex(random_bytes(3));

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Availability',
            'visibility' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $this->component = Component::query()->create([
            'key' => $slug,
            'name' => 'Availability',
            'min_access' => 'public',
        ]);

        $mount = new ComponentMount;
        $mount->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $this->version->id,
            'component_id' => $this->component->id,
            'mount_path' => '',
            'is_primary' => true,
            'min_access_snapshot' => 'public',
        ])->save();
    }

    /** 🛑 §8.1.7: builds off means refused, with an identifier an API can read. */
    public function test_a_trigger_is_refused_in_hosting_only_mode(): void
    {
        config()->set('builds.enabled', false);

        $request = $this->trigger();

        $this->assertNull(app(BuildPipeline::class)->run($request));

        $request->refresh();

        $this->assertSame('rejected', $request->state);
        $this->assertSame('rejected.builds_disabled', $request->outcome_identifier);
        $this->assertStringContainsString(
            'hosting-only',
            FailureCatalogue::message('rejected.builds_disabled'),
        );
    }

    /**
     * 🛑 ...and the direction that matters as much: with builds enabled the
     * refusal does not fire.
     *
     * A test that only proved the refusal would pass against an
     * installation that refused every build, which is the same defect
     * wearing a different hat. This one gets past the §8.1.7 gate and
     * stops at the next honest obstacle — no repository is attached — which
     * is a different identifier entirely.
     */
    public function test_the_same_trigger_passes_the_gate_with_builds_enabled(): void
    {
        config()->set('builds.enabled', true);

        $request = $this->trigger();
        app(BuildPipeline::class)->run($request);

        $request->refresh();

        $this->assertNotSame('rejected.builds_disabled', $request->outcome_identifier);
        $this->assertSame('rejected.no_repository_attached', $request->outcome_identifier);
    }

    /** 🛑 §8.5.10: a fork build is refused unless the project opted in. */
    public function test_a_fork_build_is_refused_by_default(): void
    {
        config()->set('builds.enabled', true);

        $request = $this->trigger();
        $request->forceFill(['from_fork' => true])->save();

        $this->assertFalse($this->project->fork_builds_enabled, '§8.5.10: off by default');

        app(BuildPipeline::class)->run($request);
        $request->refresh();

        $this->assertSame('rejected.fork_builds_disabled', $request->outcome_identifier);
    }

    /** ...and is allowed through the gate once the project has opted in. */
    public function test_a_fork_build_passes_the_gate_once_the_project_opts_in(): void
    {
        config()->set('builds.enabled', true);

        $this->project->forceFill(['fork_builds_enabled' => true])->save();

        $request = $this->trigger();
        $request->forceFill(['from_fork' => true])->save();

        app(BuildPipeline::class)->run($request);
        $request->refresh();

        $this->assertNotSame('rejected.fork_builds_disabled', $request->outcome_identifier);
    }

    /**
     * 🛑 §8.5.12's verdict gates the worker too.
     *
     * The runner refuses to *start* on a failed self-test; this is the
     * other half, in the process that has the database. Without it a build
     * triggered while the sandbox was broken would wait out its whole
     * timeout and report `infra.runner_did_not_answer` — true, and useless.
     */
    public function test_a_trigger_is_refused_when_the_sandbox_self_test_has_not_passed(): void
    {
        config()->set('builds.enabled', true);
        config()->set('builds.spool', sys_get_temp_dir().'/docup-no-selftest-'.bin2hex(random_bytes(6)));
        $this->app->instance(Spool::class, Spool::fromConfig());

        $request = $this->trigger();
        app(BuildPipeline::class)->run($request);

        $request->refresh();

        $this->assertSame('infra.sandbox_self_test_failed', $request->outcome_identifier);
    }

    /**
     * 🛑 A version deleted after its build was triggered is refused by name.
     * Versions are soft-deleted, so the request outlives its version and the
     * worker still picks it up. It must be settled, not built and not left
     * queued.
     */
    public function test_a_build_whose_version_was_deleted_is_refused(): void
    {
        config()->set('builds.enabled', true);

        $request = $this->trigger();
        $this->version->delete();

        // Read afresh, as the worker would, so no version is carried in memory.
        $request = BuildRequest::query()->findOrFail($request->id);

        $this->assertNull(app(BuildPipeline::class)->run($request));

        $request->refresh();

        $this->assertSame('rejected', $request->state);
        $this->assertSame('rejected.version_missing', $request->outcome_identifier);
    }

    /**
     * 🛑 §8.5.10: a fork build whose project was deleted after the trigger is
     * refused as a fork build, and does not fail on the missing project. The
     * project had opted in, so it is the deletion that refuses it: an opt-in
     * that cannot be read is not given.
     */
    public function test_a_fork_build_whose_project_was_deleted_is_refused(): void
    {
        config()->set('builds.enabled', true);

        $this->project->forceFill(['fork_builds_enabled' => true])->save();

        $request = $this->trigger();
        $request->forceFill(['from_fork' => true])->save();
        $this->project->delete();

        app(BuildPipeline::class)->run(BuildRequest::query()->findOrFail($request->id));

        $request->refresh();

        $this->assertSame('rejected', $request->state);
        $this->assertSame('rejected.fork_builds_disabled', $request->outcome_identifier);
    }

    /**
     * 🛑 A build that names no component, for a version that mounts none, has
     * nothing to build and is refused by name.
     */
    public function test_a_build_with_no_component_is_refused(): void
    {
        config()->set('builds.enabled', true);

        ComponentMount::query()->where('project_version_id', $this->version->id)->delete();

        $request = app(BuildTrigger::class)->record(version: $this->version, trigger: 'manual');
        app(BuildPipeline::class)->run($request);

        $request->refresh();

        $this->assertSame('rejected', $request->state);
        $this->assertSame('rejected.no_component', $request->outcome_identifier);
    }

    /**
     * 🛑 The other direction of the repository check: with a repository
     * attached, the build passes it and goes on to resolve its ref. The
     * repository's host does not resolve here, so the plan fails as
     * unreachable. That is the next honest obstacle, a different identifier.
     */
    public function test_an_attached_repository_passes_the_repository_check(): void
    {
        config()->set('builds.enabled', true);
        $this->attachUnreachableRepository();

        $request = $this->trigger();
        app(BuildPipeline::class)->run($request);

        $request->refresh();

        $this->assertSame('failed', $request->state);
        $this->assertSame('source.remote_unreachable', $request->outcome_identifier);
    }

    /**
     * 🛑 §8.7.12: a single-pass project takes its sources from the version's
     * mounts. With one attached, its build is not refused for having none,
     * and goes on to resolve the ref as above.
     */
    public function test_a_single_pass_build_with_a_source_goes_on_to_resolve_it(): void
    {
        config()->set('builds.enabled', true);
        $this->attachUnreachableRepository();
        $this->project->forceFill(['merge_policy' => 'single_pass'])->save();

        $request = $this->trigger();
        app(BuildPipeline::class)->run($request);

        $request->refresh();

        $this->assertSame('failed', $request->state);
        $this->assertSame('source.remote_unreachable', $request->outcome_identifier);
    }

    /**
     * An active source for the fixture's component, on a repository whose
     * host this test's resolver does not know. Its branch is named, so
     * nothing asks the remote for one; the first request is for its refs.
     */
    private function attachUnreachableRepository(): void
    {
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)->unresolvable('git.internal'));

        $repository = new Repository;
        $repository->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'provider' => 'gitea',
            'provider_host' => 'git.internal',
            'clone_url' => 'https://git.internal/docup/docs.git',
            'normalised_url' => 'https://git.internal/docup/docs',
            'default_branch' => 'main',
            'webhook_state' => 'manual_required',
            'state' => 'active',
        ])->save();

        $source = new ComponentSource;
        $source->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'component_id' => $this->component->id,
            'repository_id' => $repository->id,
            'source_path' => '',
            'module' => 'ROOT',
            'priority' => 0,
            'state' => 'active',
        ])->save();
    }

    private function trigger(): BuildRequest
    {
        return app(BuildTrigger::class)->record(
            version: $this->version,
            trigger: 'manual',
            componentId: $this->component->id,
        );
    }
}
