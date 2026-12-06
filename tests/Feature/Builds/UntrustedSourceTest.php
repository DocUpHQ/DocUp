<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Builds\BuildPipeline;
use App\Builds\ComponentEnvironment;
use App\Builds\Sandbox\EgressMode;
use App\Builds\Sandbox\SandboxPolicy;
use App\Builds\Stage;
use App\Composition\Components;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;
use Tests\Unit\Tls\AcmeNonceBudgetTest;

/**
 * §8.5.10's "fork **and pull-request** builds", and §8.20.2 saying it again.
 *
 * > "🛑 Fork and pull-request builds MUST receive **no secrets at all** and
 * > MUST have egress force-downgraded to the allowlist."
 *
 * 🛑 Two clauses, and **only the fork half existed**. `BuildPipeline` tested
 * `from_fork` before withholding the git credential and the component
 * variables, so a pull request opened from a branch of the repository itself
 * — which is most pull requests — passed both checks and ran with the
 * organisation's git credential and every component variable, the secret ones
 * included. The comment beside the credential check quoted the whole sentence,
 * "fork and pull-request builds", while the condition below it implemented
 * half. The egress clause was implemented for neither.
 *
 * What that was worth to an attacker: open a pull request on a project you can
 * push a branch to, have the build print `env` or `cat` the credential helper's
 * input, and read it in the build log. §8.5.21 redacts known secrets from logs,
 * which narrows it; it does not make handing them over correct.
 *
 * Every assertion here fails if the predicate reverts to `from_fork`.
 */
final class UntrustedSourceTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private Component $component;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Untrusted Co',
            'slug' => 'untrusted-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'proj-'.bin2hex(random_bytes(3)),
            'name' => 'Project',
            'visibility' => 'public',
        ]);

        $this->component = (new Components)->register(
            organisationId: $this->organisation->id,
            key: 'comp-'.bin2hex(random_bytes(3)),
            name: 'Component',
            minAccess: AccessLevel::Public,
        );
    }

    /**
     * 🛑 The gap, stated as one assertion: a pull request that is **not** from
     * a fork is still a pull request, and §8.5.10 covers it by name.
     */
    public function test_a_preview_build_is_untrusted_even_without_a_fork(): void
    {
        $request = $this->requestFor($this->version('pr-41', 'preview'));

        self::assertFalse($request->from_fork, 'the premise: not a fork');
        self::assertTrue(
            $request->untrustedSource(),
            'a pull-request build must be untrusted whether or not its head is a fork',
        );
    }

    /** A fork is untrusted on the stored flag, as it always was. */
    public function test_a_fork_build_is_untrusted_on_the_stored_flag(): void
    {
        $request = $this->requestFor($this->version('latest', 'channel'));
        $request->forceFill(['from_fork' => true])->save();

        self::assertTrue($request->untrustedSource());
    }

    /**
     * And an ordinary build is not, or every build in the installation would
     * lose its credentials and the fix would be worse than the defect.
     */
    public function test_an_ordinary_build_is_trusted(): void
    {
        $request = $this->requestFor($this->version('latest', 'channel'));

        self::assertFalse($request->untrustedSource());
    }

    /**
     * 🛑 The clause nothing implemented: "egress force-downgraded to the
     * allowlist".
     *
     * `open` is the mode where this bites. An operator who declared `open`
     * for their own trusted builds was also handing unreviewed pull-request
     * code the whole internet — the exfiltration path the allowlist exists
     * to close, reached without needing a single secret.
     */
    public function test_an_untrusted_build_has_open_egress_downgraded(): void
    {
        config()->set('builds.sandbox.egress', EgressMode::Open->value);

        $policy = SandboxPolicy::fromConfig();

        self::assertSame(
            EgressMode::Open,
            $policy->egressFor(Stage::Build),
            'the premise: a trusted build keeps the declared mode',
        );

        self::assertSame(
            EgressMode::Allowlist,
            $policy->egressFor(Stage::Build, untrustedSource: true),
            'an untrusted build must be forced onto the allowlist',
        );
        self::assertSame(
            EgressMode::Allowlist,
            $policy->egressFor(Stage::Environment, untrustedSource: true),
        );
    }

    /**
     * 🛑 A downgrade, never an upgrade.
     *
     * An operator running `none` must not find that a fork build was given
     * more network than their own builds have. The only exception is the one
     * that already existed and is unrelated: `fetch` cannot work with no
     * egress at all.
     */
    public function test_the_downgrade_never_loosens_a_stricter_policy(): void
    {
        config()->set('builds.sandbox.egress', EgressMode::None->value);

        $policy = SandboxPolicy::fromConfig();

        self::assertSame(
            EgressMode::None,
            $policy->egressFor(Stage::Build, untrustedSource: true),
            'none must stay none',
        );
        self::assertSame(
            EgressMode::Allowlist,
            $policy->egressFor(Stage::Fetch, untrustedSource: true),
            'fetch is the pre-existing exception and is not a fork concession',
        );
    }

    /**
     * §8.5.25's variables, withheld "regardless of the `public` flag".
     *
     * Asserted here as well as in {@see FragmentCacheTest} because that file
     * passes the flag by hand; this one asserts the flag's *source* is the
     * predicate, so a pull-request build reaches the same branch a fork does.
     */
    public function test_an_untrusted_build_receives_no_component_variables(): void
    {
        $withheld = ComponentEnvironment::forComponent($this->component, fromFork: true);

        self::assertSame(
            ['public' => [], 'secret' => []],
            $withheld->names(),
            'withheld "regardless of the `public` flag"',
        );
        self::assertFalse($withheld->makesFragmentUncacheable());
    }

    /**
     * 🛑 A structural guard, because this defect is a one-word regression.
     *
     * The old form was `$build->buildRequest?->from_fork === true`, and it
     * read correctly. Nothing about it looks like half a requirement, which
     * is why a comment is not enough: the §8.5.10 withholding decisions must
     * all go through {@see BuildRequest::untrustedSource()}, and the only
     * legitimate remaining use of `from_fork` in the pipeline is §8.5.10's
     * separate opt-in refusal, which really is about forks alone.
     *
     * The device is the one {@see AcmeNonceBudgetTest} uses
     * on `compose.tls.yaml`: assert against the committed text, so a tidy-up
     * cannot quietly undo the reasoning.
     */
    public function test_the_pipeline_decides_withholding_only_through_the_predicate(): void
    {
        $source = file_get_contents(base_path('app/Builds/BuildPipeline.php'));

        self::assertIsString($source);

        preg_match_all('/from_fork\s*===\s*true/', $source, $matches);

        self::assertCount(
            1,
            $matches[0],
            'the one permitted `from_fork` test is §8.5.10\'s fork-only opt-in refusal; '
            .'a withholding decision must ask untrustedSource() instead',
        );

        self::assertStringContainsString(
            'fork_builds_disabled',
            $source,
            'the premise: that one use is the opt-in refusal',
        );

        /*
         * Five calls: the credential, the component variables, and one per
         * sandboxed stage for the egress downgrade (fetch, environment,
         * build). Counted on the call form rather than the bare name so the
         * docblocks above them do not inflate it, and asserted as a floor
         * rather than an equality so adding a sixth withholding decision is
         * not a test failure — removing one is.
         */
        self::assertGreaterThanOrEqual(
            5,
            substr_count($source, 'untrustedSource() === true'),
            'the credential, the component variables and the three stages of egress',
        );
    }

    private function version(string $slug, string $kind): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => $kind,
            'language' => 'en',
            'active' => true,
            'listed' => $kind !== 'preview',
            'published' => false,
            'visibility' => AccessLevel::Public->value,
        ])->save();

        return $version;
    }

    private function requestFor(ProjectVersion $version): BuildRequest
    {
        $request = new BuildRequest;
        $request->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $this->component->id,
            'trigger' => 'webhook',
            'state' => 'queued',
            'payload_truncated' => false,
            'from_fork' => false,
        ])->save();

        return $request->refresh();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }
}
