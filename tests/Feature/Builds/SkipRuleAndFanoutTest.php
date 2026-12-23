<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Automation\AutomationEngine;
use App\Builds\Jobs\RunBuild;
use App\Builds\RepositoryFanout;
use App\Builds\SkipEffect;
use App\Builds\SkipRuleEvaluator;
use App\Builds\SkipRuleKind;
use App\Egress\DnsResolver;
use App\Egress\HardenedEgressClient;
use App\Egress\Transport;
use App\Models\BuildRequest;
use App\Models\BuildSkipRule;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Support\Uuid;
use App\Versions\RefKind;
use App\Versions\RefSync;
use App\Webhooks\PushEvent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * 🛑 Phase 11's monorepo exit criteria.
 *
 * > "A changed-paths rule fires project A and provably does **not** enqueue
 * > project B, asserted on the enqueued job list. An over-cap changed-files
 * > payload rebuilds everything."
 *
 * Both projects consume the **same repository**, which is the case §8.6.8
 * calls "the mechanism that makes a monorepo feeding N projects tractable;
 * without them every push rebuilds everything". One push, two projects, one
 * build.
 */
final class SkipRuleAndFanoutTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Repository $repository;

    private Project $projectA;

    private Project $projectB;

    private ProjectVersion $versionA;

    private ProjectVersion $versionB;

    private RepositoryFanout $fanout;

    private ?Component $shared = null;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        // 🛑 Any test that can reach the artifact store needs this, because the app container has /var/lib/docup/artifacts
        // and a bare CI runner does not.
        Storage::fake('artifacts');

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Monorepo Co',
            'slug' => 'mono-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $this->repository = new Repository;
        $this->repository->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'provider' => 'github',
            'provider_host' => 'github.com',
            'clone_url' => 'https://github.com/docup/mono.git',
            'normalised_url' => 'https://github.com/docup/mono',
            'default_branch' => 'main',
            'provider_repo_id' => '7777',
            'webhook_state' => 'provisioned',
        ])->save();

        [$this->projectA, $this->versionA] = $this->makeProject('alpha');
        [$this->projectB, $this->versionB] = $this->makeProject('beta');

        $this->fanout = new RepositoryFanout(
            app(RefSync::class),
            app(AutomationEngine::class),
        );
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /**
     * 🛑 RM-591 (§8.19.3): a push that names no commit, or something that is
     * not one, leaves the version's recorded commit as it was. A generic push
     * may leave its commit out, which blanked it, and one of 64 characters
     * answered 500 after its delivery was recorded.
     */
    public function test_a_push_without_a_usable_commit_keeps_the_recorded_one(): void
    {
        $this->fanout->dispatch($this->repository, $this->push(['docs/alpha/index.md']));
        $recorded = $this->versionA->refresh()->ref_commit_sha;
        $this->assertSame('abc123'.str_repeat('0', 34), $recorded);

        foreach (['', str_repeat('a', 64), 'not a commit'] as $commit) {
            $event = $this->push(['docs/alpha/index.md']);
            $this->fanout->dispatch($this->repository, new PushEvent(
                deliveryId: $event->deliveryId, event: 'push', repositoryIdentifier: '7777', refName: 'main', refKind: RefKind::Branch,
                commitSha: $commit, changedPaths: $event->changedPaths, commitMessages: [], payloadTruncated: false,
            ));

            $this->assertSame($recorded, $this->versionA->refresh()->ref_commit_sha, '🛑 a push with commit "'.$commit.'" changed the recorded commit');
        }
    }

    /**
     * 🛑 The criterion, in one test.
     *
     * Project A builds when `docs/alpha/**` changes; project B builds when
     * `docs/beta/**` does. One push touching only alpha's tree must enqueue
     * exactly one job, and the assertion is on the **enqueued job list**
     * rather than on a state column — because a rule evaluated inside the
     * build would satisfy "did not build" while failing "did not enqueue",
     * and on a monorepo feeding forty projects the difference is the whole
     * point of the feature.
     */
    public function test_a_changed_paths_rule_fires_project_a_and_does_not_enqueue_project_b(): void
    {
        $this->buildOnlyWhenPathsMatch($this->projectA, ['docs/alpha/**']);
        $this->buildOnlyWhenPathsMatch($this->projectB, ['docs/beta/**']);

        $outcome = $this->fanout->dispatch($this->repository, $this->push(['docs/alpha/index.md']));

        $this->assertCount(1, $outcome->enqueued, 'exactly one project built');
        $this->assertSame($this->versionA->id, $outcome->enqueued[0]->project_version_id);

        // 🛑 The enqueued job list, which is what the criterion names.
        Queue::assertPushed(RunBuild::class, 1);
        Queue::assertPushed(
            RunBuild::class,
            fn (RunBuild $job): bool => $job->requestId() === $outcome->enqueued[0]->id,
        );

        // 🛑 And project B left a row saying WHY, not silence. "Did the
        // webhook arrive?" is the first question anybody asks.
        $skippedB = BuildRequest::query()
            ->where('project_version_id', $this->versionB->id)
            ->sole();

        $this->assertSame('skipped', $skippedB->state);
        $this->assertStringStartsWith('skipped.rule_', (string) $skippedB->outcome_identifier);
        $this->assertNotSame('failed', $skippedB->state, '§8.5.4: skipped, and never failed');
    }

    /**
     * 🛑 RM-556 (§8.20.1): a pull request's preview is not the version of its
     * branch. A fork's pull request from a branch named `main` shares
     * `branch:main` with the real version; a push to `main` updated and
     * rebuilt the preview, closed or not, and left the real one stale.
     */
    public function test_a_push_to_a_branch_leaves_a_preview_of_that_name_alone(): void
    {
        $preview = $this->versionA->replicate();
        $preview->forceFill([
            'id' => Uuid::v7(),
            'slug' => 'pr-7',
            'kind' => 'preview',
            'active' => false,
            'ref_name' => 'main',
            'ref_kind' => 'branch',
        ])->save();

        $outcome = $this->fanout->dispatch($this->repository, $this->push(['docs/alpha/index.md']));

        $versions = array_map(static fn (BuildRequest $request): string => (string) $request->project_version_id, $outcome->enqueued);
        $this->assertContains((string) $this->versionA->id, $versions);
        $this->assertNotContains((string) $preview->id, $versions, '🛑 a push to main rebuilt a preview');
        $this->assertFalse(BuildRequest::query()->where('project_version_id', $preview->id)->exists());
    }

    /**
     * §8.5.4's first dedup layer: each version's request is keyed on the
     * delivery AND the version, so one delivery fanning out is one row per
     * version and a redelivery collides with its first attempt.
     */
    public function test_each_request_is_keyed_on_the_delivery_its_version_and_component(): void
    {
        $outcome = $this->fanout->dispatch($this->repository, $this->push(['docs/alpha/index.md'], deliveryId: 'delivery-keyed'));

        $this->assertCount(2, $outcome->enqueued);

        foreach ($outcome->enqueued as $request) {
            $this->assertSame('delivery-keyed:'.bin2hex($request->project_version_id).':'.bin2hex((string) $request->component_id), $request->delivery_id);
        }
    }

    /** A push with no delivery id (a poll, say) leaves its requests unkeyed. */
    public function test_a_push_without_a_delivery_id_is_not_keyed(): void
    {
        $outcome = $this->fanout->dispatch($this->repository, $this->push(['docs/alpha/index.md'], deliveryId: null));

        $this->assertCount(2, $outcome->enqueued);
        $this->assertNull($outcome->enqueued[0]->delivery_id);
    }

    /**
     * RM-176: the 33-character version suffix used to push a provider id
     * over 158 characters past the column's 191, failing the delivery with
     * a database error. The combined key is now bounded.
     */
    public function test_a_long_delivery_id_still_keys_each_request(): void
    {
        $id = str_repeat('d', 180);

        $outcome = $this->fanout->dispatch($this->repository, $this->push(['docs/alpha/index.md'], deliveryId: $id));

        $this->assertCount(2, $outcome->enqueued);
        $this->assertSame(
            'sha256:'.hash('sha256', $id.':'.bin2hex($outcome->enqueued[0]->project_version_id).':'.bin2hex((string) $outcome->enqueued[0]->component_id)),
            $outcome->enqueued[0]->delivery_id,
        );
    }

    /**
     * 🛑 "An over-cap changed-files payload rebuilds everything."
     *
     * §8.5.4: "Where a provider may truncate its changed-file arrays, the
     * system MUST treat the payload as 'everything changed' ... A
     * changed-path skip rule MUST NOT be applied to a payload detected as
     * truncated."
     *
     * Same two rules as above, same push shape — only the truncation flag
     * differs, and both projects build.
     */
    public function test_a_truncated_payload_rebuilds_everything(): void
    {
        $this->buildOnlyWhenPathsMatch($this->projectA, ['docs/alpha/**']);
        $this->buildOnlyWhenPathsMatch($this->projectB, ['docs/beta/**']);

        $outcome = $this->fanout->dispatch(
            $this->repository,
            $this->push(['docs/alpha/index.md'], truncated: true),
        );

        $this->assertCount(
            2,
            $outcome->enqueued,
            'a truncated payload means "everything changed", so no path rule applies and both projects build',
        );

        Queue::assertPushed(RunBuild::class, 2);
    }

    /**
     * The same, for §8.5.4's case (c): a payload with no file arrays at
     * all, which is every Bitbucket push.
     */
    public function test_a_payload_with_no_file_list_rebuilds_everything(): void
    {
        $this->buildOnlyWhenPathsMatch($this->projectA, ['docs/alpha/**']);
        $this->buildOnlyWhenPathsMatch($this->projectB, ['docs/beta/**']);

        $outcome = $this->fanout->dispatch($this->repository, $this->push([]));

        $this->assertCount(2, $outcome->enqueued, '§8.5.4 case (c): absent arrays are not an empty changeset');
    }

    /** 🛑 §8.5.4: ordered, and the first match decides. */
    public function test_rules_are_evaluated_in_position_order_and_the_first_match_wins(): void
    {
        // 1: skip anything on a `wip/` branch.
        // 2: build when docs changed.
        // A push to `wip/spike` touching docs must be skipped by rule 1.
        $this->rule($this->projectA, 1, SkipRuleKind::BranchTagRegex, SkipEffect::Skip, pattern: '^wip/');
        $this->rule($this->projectA, 2, SkipRuleKind::ChangedPaths, SkipEffect::Build, globs: ['docs/**']);

        $evaluator = new SkipRuleEvaluator;

        $decision = $evaluator->decide($this->projectA, $this->push(['docs/alpha/x.md'], ref: 'wip/spike'));

        $this->assertTrue($decision->skips());
        $this->assertSame(1, $decision->rule?->position);
        $this->assertSame('skipped.rule_1', $decision->identifier());

        // The same push on `main` falls through rule 1 and is built by 2.
        $this->assertFalse($evaluator->decide($this->projectA, $this->push(['docs/alpha/x.md']))->skips());
    }

    /** A project with no rules builds, exactly as it did before rules existed. */
    public function test_a_project_with_no_rules_builds(): void
    {
        $decision = (new SkipRuleEvaluator)->decide($this->projectA, $this->push(['anything.txt']));

        $this->assertFalse($decision->skips());
        $this->assertNull($decision->rule);
    }

    /**
     * 🛑 A rule whose regex does not compile is passed over, not raised.
     *
     * §8.5.4 says a rule resolves to `skipped` and never `failed`, so the
     * only safe response to an unevaluable rule is to try the next one —
     * and with no next one, to build. The cost is a build nobody needed;
     * the alternative is a project that stops building and reports an
     * error nobody wrote.
     */
    public function test_a_rule_with_an_uncompilable_pattern_is_passed_over(): void
    {
        $this->rule($this->projectA, 1, SkipRuleKind::BranchTagRegex, SkipEffect::Skip, pattern: '(unclosed');

        $decision = (new SkipRuleEvaluator)->decide($this->projectA, $this->push(['docs/alpha/x.md']));

        $this->assertFalse($decision->skips(), 'a broken rule must not stop a project building');
    }

    /** §8.20.3's cap bounds one project's versions, and says so on the row. */
    public function test_the_fanout_cap_settles_the_versions_it_refuses(): void
    {
        $this->projectA->forceFill([
            'preview_policy' => 'all_dependent_versions',
            'preview_fanout_cap' => 1,
        ])->save();

        // A second version of project A tracking the same branch, which is
        // what a translation is (§8.6.12: language is a version property).
        $second = new ProjectVersion;
        $second->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->projectA->id,
            'slug' => 'main',
            'kind' => 'channel',
            'language' => 'ja',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
            'ref_name' => 'main',
            'ref_kind' => 'branch',
            'ref_commit_sha' => str_repeat('0', 40),
        ])->save();

        $outcome = $this->fanout->dispatch($this->repository, $this->push(['docs/alpha/index.md']));

        $forA = array_filter(
            $outcome->enqueued,
            fn (BuildRequest $request): bool => $request->organisation_id === $this->organisation->id
                && in_array($request->project_version_id, [$this->versionA->id, $second->id], true),
        );

        $this->assertCount(1, $forA, 'the cap is 1, so one of project A\'s two versions built');

        $capped = BuildRequest::query()
            ->where('outcome_identifier', 'skipped.fanout_cap_reached')
            ->count();

        $this->assertSame(1, $capped, 'and the other says why, rather than vanishing');
    }

    /** A disappeared ref builds nothing: §8.6.15 deactivates, it does not rebuild. */
    public function test_a_deleted_ref_enqueues_nothing(): void
    {
        $event = new PushEvent(
            deliveryId: 'delivery-delete',
            event: 'push',
            repositoryIdentifier: '7777',
            refName: 'main',
            refKind: RefKind::Branch,
            commitSha: str_repeat('0', 40),
            refDeleted: true,
        );

        $this->projectA->forceFill(['preview_policy' => 'all_dependent_versions'])->save();
        $this->projectB->forceFill(['preview_policy' => 'none'])->save();

        $this->assertFalse(
            $event->changedPathsAreTrustworthy(),
            'a deletion carries no file list, so no path rule may be applied to it',
        );

        /*
         * The deletion asks the repository what it has now, so the
         * advertisement is faked: `main` is gone and one other branch is
         * left (RM-762, B55-3). Before, this test never called the fan-out,
         * and deleting its refDeleted guard left it green.
         */
        $line = static fn (string $payload): string => sprintf('%04x', strlen($payload) + 4).$payload;
        $left = str_repeat('4', 40);
        $this->app->instance(Transport::class, (new FakeTransport)->raw(
            'https://github.com/docup/mono.git/info/refs?service=git-upload-pack',
            $line("# service=git-upload-pack\n").'0000'
                .$line("{$left} HEAD\0symref=HEAD:refs/heads/other\n")
                .$line("{$left} refs/heads/other\n").'0000',
            200,
            ['content-type' => ['application/x-git-upload-pack-advertisement']],
        ));
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)->stable('github.com', ['140.82.112.3']));
        $this->app->forgetInstance(HardenedEgressClient::class);

        $fanout = new RepositoryFanout(app(RefSync::class), app(AutomationEngine::class));
        $outcome = $fanout->dispatch($this->repository, $event);

        $this->assertSame([], $outcome->enqueued, '§8.6.15: a deleted ref is deactivated, not rebuilt');
        $this->assertSame(0, BuildRequest::query()->where('organisation_id', $this->organisation->id)->where('outcome_identifier', null)->count());
        Queue::assertNotPushed(RunBuild::class);
    }

    // ------------------------------------------------------------- helpers

    /** @return array{0: Project, 1: ProjectVersion} */
    private function makeProject(string $name): array
    {
        $project = Project::query()->create([
            'slug' => $name.'-'.bin2hex(random_bytes(3)),
            'name' => ucfirst($name),
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'main',
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
            'ref_name' => 'main',
            'ref_kind' => 'branch',
            'ref_commit_sha' => str_repeat('0', 40),
        ])->save();

        $project->forceFill(['default_version_id' => $version->id])->save();

        /*
         * 🛑 ONE shared component for both projects, where there were once
         * two.
         *
         * Path-filter gating on `component_sources` (§17: "path-filter
         * rebuild gating") asks "did this push touch my subtree?" BEFORE
         * the skip rules ask "does this project want to build?". With a component each at `docs/alpha`
         * and `docs/beta`, a push to `docs/alpha/**` stopped reaching
         * project B at all — so this file stopped testing the skip rule
         * it exists for, and the assertion on B's `skipped` row failed
         * because there was no row.
         *
         * Rooting both at the repository root instead is refused by
         * §10.2's `UNIQUE (repository_id, source_path_hash, module)`: one
         * source per path per repository. Which leaves the setup that is
         * both legal and more realistic — **two projects mounting one
         * shared component**. Both see identical dirtiness, so their own
         * rules are what distinguish them, which is exactly the criterion
         * this file tests: "a changed-paths rule fires project A and provably
         * does not enqueue project B".
         *
         * The gate itself is `ComponentLifecycleTest`'s, where three
         * sources at three subtrees prove one push reaches exactly the
         * matching projects. The two mechanisms are different questions
         * and both now have a file.
         */
        $component = $this->sharedComponent();

        $mount = new ComponentMount;
        $mount->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $component->id,
            'mount_path' => '/',
            'selector_kind' => 'pinned_ref',
            'selector_value' => 'main',
            'is_required' => true,
            'is_primary' => true,
            'min_access_snapshot' => AccessLevel::Public->value,
        ])->save();

        return [$project->refresh(), $version];
    }

    /**
     * The one component both projects mount, created once.
     *
     * Memoised rather than created per project, because §10.2 gives a
     * repository one source per path and because the scenario under test
     * is two projects sharing one component — which is also §8.7.9's
     * "build once" case, and is why it had to be expressible.
     */
    private function sharedComponent(): Component
    {
        if ($this->shared instanceof Component) {
            return $this->shared;
        }

        $component = new Component;
        $component->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'key' => 'shared-'.bin2hex(random_bytes(3)),
            'name' => 'Shared',
            'min_access' => AccessLevel::Public->value,
        ])->save();

        $source = new ComponentSource;
        $source->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'component_id' => $component->id,
            'repository_id' => $this->repository->id,

            // The repository root, so every push makes it dirty and the
            // skip rules are what decide.
            'source_path' => '',
            'module' => 'ROOT',
            'priority' => 0,
            'state' => 'active',
        ])->save();

        return $this->shared = $component;
    }

    /**
     * The monorepo shape: build when this project's tree changed, skip
     * otherwise. Two rules, because §8.5.4 is ordered and the catch-all has
     * to be written down.
     *
     * @param  list<string>  $globs
     */
    private function buildOnlyWhenPathsMatch(Project $project, array $globs): void
    {
        $this->rule($project, 1, SkipRuleKind::ChangedPaths, SkipEffect::Build, globs: $globs);
        $this->rule($project, 2, SkipRuleKind::BranchTagRegex, SkipEffect::Skip, pattern: '.*');
    }

    /** @param list<string>|null $globs */
    private function rule(
        Project $project,
        int $position,
        SkipRuleKind $kind,
        SkipEffect $effect,
        ?string $pattern = null,
        ?array $globs = null,
    ): void {
        $rule = new BuildSkipRule;
        $rule->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'position' => $position,
            'label' => $kind->value.' '.$position,
            'kind' => $kind->value,
            'pattern' => $pattern,
            'path_globs' => $globs,
            'effect' => $effect->value,
            'enabled' => true,
        ])->save();
    }

    /** @param list<string> $paths */
    private function push(array $paths, string $ref = 'main', bool $truncated = false, ?string $deliveryId = 'random'): PushEvent
    {
        return new PushEvent(
            deliveryId: $deliveryId === 'random' ? 'delivery-'.bin2hex(random_bytes(4)) : $deliveryId,
            event: 'push',
            repositoryIdentifier: '7777',
            refName: $ref,
            refKind: RefKind::Branch,
            commitSha: 'abc123'.str_repeat('0', 34),
            changedPaths: $paths,
            commitMessages: ['docs: update'],
            payloadTruncated: $truncated,
        );
    }
}
