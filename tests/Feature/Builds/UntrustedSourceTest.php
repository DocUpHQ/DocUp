<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Builds\BuildPipeline;
use App\Builds\ComponentEnvironment;
use App\Builds\ContentKey;
use App\Builds\Sandbox\EgressMode;
use App\Builds\Sandbox\SandboxPolicy;
use App\Builds\Stage;
use App\Composition\Components;
use App\Models\Build;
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

    /**
     * 🛑 A preview deleted while its build runs is still a preview: through
     * the relation, a soft-deleted version answered "trusted" and the build
     * was given the credential (RM-781, B34-2). And a request whose version
     * is gone altogether is untrusted too.
     */
    public function test_a_preview_deleted_mid_build_is_still_untrusted(): void
    {
        $version = $this->version('pr-42', 'preview');
        $request = $this->requestFor($version);

        $version->delete();
        self::assertTrue($version->trashed(), 'the premise: a soft delete');

        $fresh = BuildRequest::query()->whereKey($request->id)->sole();
        self::assertNull($fresh->version, 'the premise: the relation no longer finds it');
        self::assertTrue($fresh->untrustedSource());

        $orphan = (new BuildRequest)->forceFill(['from_fork' => false, 'project_version_id' => Uuid::v7()]);
        self::assertTrue($orphan->untrustedSource(), 'a version that does not exist is not trusted');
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

    /**
     * 🛑 §8.7.9's reuse never crosses the trust boundary, in either
     * direction.
     *
     * The defect this asserts against was real and it shipped. §8.7.9's key
     * covered the component, the commit, the configuration digest, the
     * environment digest, the pipeline version and the mount path — and not
     * the trust level. An untrusted build receives **no component
     * variables** (asserted above), so it emits different bytes from a
     * trusted build of the same commit; the key claimed they were the same
     * bytes, and `reusableBuildFor()` acted on the claim. A preview of a
     * branch reached `published`, the branch was fast-forward merged, and
     * the ordinary build of that commit published the preview's
     * variable-free artifacts to the live documentation.
     *
     * The other direction is worse and is asserted too: a trusted build
     * bakes a variable's value into its HTML, and reusing it for a preview
     * of a fork would serve that value to whoever opened the pull request.
     * §8.5.19 already holds that "the cache cannot act as a cross-tenant
     * file-existence oracle"; a build is not a cache entry — it is bytes
     * somebody will be served.
     *
     * Asserted on the query `BuildIdentity::reusable()` runs rather than through
     * the pipeline, because reaching that method needs a resolved plan and
     * therefore a clone. What is under test is whether one key can select
     * the other's row, and that is exactly what this query answers.
     */
    public function test_a_reuse_lookup_never_crosses_the_trust_boundary(): void
    {
        $commit = str_repeat('a', 40);

        $keyFor = fn (bool $untrusted): string => ContentKey::compute(
            organisationId: $this->organisation->id,
            componentId: $this->component->id,
            commitSha: $commit,
            ref: 'main',
            configDigest: 'cfg',
            envDigest: 'env',
            pipelineVersion: 1,
            untrustedSource: $untrusted,
        );

        $trustedKey = $keyFor(false);
        $untrustedKey = $keyFor(true);

        self::assertNotSame(
            $trustedKey,
            $untrustedKey,
            '🛑 the premise: §8.5.10\'s trust level is an input to §8.7.9\'s key',
        );

        // The preview build: succeeded, variable-free, available for reuse.
        $preview = new Build;
        $preview->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'component_id' => $this->component->id,
            'content_key' => $untrustedKey,
            'state' => 'published',
            'kind' => 'full',
            'log_capped' => false,
            'commit_sha' => $commit,
            'finished_at' => now(),
        ])->save();

        self::assertNull(
            $this->reusableFor($trustedKey),
            '🛑 an ordinary build must not publish a preview build\'s artifacts',
        );

        self::assertNotNull(
            $this->reusableFor($untrustedKey),
            'the premise again: the row is reusable, by a build of its own trust level',
        );

        // And the inverse, with the trusted build in place instead.
        $preview->forceFill(['content_key' => $trustedKey])->save();

        self::assertNull(
            $this->reusableFor($untrustedKey),
            '🛑 a preview must not be served a trusted build\'s variable substitutions',
        );
    }

    /**
     * 🛑 And the pipeline derives that flag from the predicate, not locally.
     *
     * The companion to
     * {@see self::test_the_pipeline_decides_withholding_only_through_the_predicate()}:
     * the key is now a fourth §8.5.10 decision, and
     * {@see BuildRequest::untrustedSource()} exists so the control points
     * "cannot drift apart". A `contentKeyFor()` that computed its own answer
     * — or passed a literal `false` to keep the signature quiet — would
     * restore the defect while every assertion above still passed, because
     * those assert on `ContentKey` and this asserts on its caller.
     */
    public function test_the_content_key_takes_its_trust_level_from_the_predicate(): void
    {
        $source = file_get_contents(base_path('app/Builds/BuildIdentity.php'));

        self::assertIsString($source);

        self::assertStringContainsString(
            '$untrusted = $this->request->untrustedSource();',
            $source,
            'the content key must read §8.5.10\'s one predicate',
        );

        self::assertStringContainsString(
            'untrustedSource: $untrusted,',
            $source,
            'and pass it to ContentKey::compute()',
        );

        self::assertStringContainsString(
            'ComposedContentKey::compute($this->version->organisation_id, $this->plan, $untrusted, $this->publicVariables($untrusted))',
            $source,
            '...and to the single-pass key, which has the same exposure',
        );

        self::assertStringNotContainsString(
            'untrustedSource: false',
            $source,
            'a literal would silence the parameter and restore the defect',
        );
    }

    /** §8.7.9's reuse query, as `BuildPipeline::reusableBuildFor()` runs it. */
    private function reusableFor(string $contentKey): ?Build
    {
        return Build::query()
            ->where('organisation_id', $this->organisation->id)
            ->where('content_key', $contentKey)
            ->whereIn('state', ['published', 'success_unpublished'])
            ->orderBy('finished_at')
            ->first();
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
