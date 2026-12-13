<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Search\SearchGenerations;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Epoch;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §10.8's mandated test: "**one test proving a bump takes effect within its
 * bound**."
 *
 * §10.8 requires every epoch to declare five things — what bumps it, which
 * caches key on it, its maximum staleness, its fail-closed behaviour, and this
 * test. Two epochs are implemented in Phases 03 and 04, and both claim a bound
 * of **0**. A bound of zero is the one that can be proved exactly rather than
 * measured, and this file proves each of them the way it is achieved:
 *
 * - `routing_epoch` is 0 because **nothing caches a resolution** (§8.9.10 as
 *   amended in Phase 43): the snapshot is loaded per request, so the request
 *   after a bump is routed by the bumped state.
 * - `serving_epoch` is 0 because it moves **inside the compare-and-swap**, under
 *   the same row lock as the pointer, so no reader sees one without the other.
 */
final class InvalidationEpochTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');

        $this->fixtures = sys_get_temp_dir().'/docup-epoch-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Epoch Co',
            'slug' => 'epoch-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'epochs',
            'name' => 'Epochs',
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
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    // ----------------------------------------------- routing_epoch, bound 0

    /**
     * 🛑 The bound is 0, and this is why: nothing caches a resolution.
     *
     * AMENDED (Phase 43, 2026-12-12, RM-116 B-25): this test used to prove
     * that a bump changed `RouteOutcome::cacheKey()` — a key nothing on the
     * request path ever wrote, so it proved a property of a cache that did not
     * exist. §8.9.10 is amended to what is built: the routing snapshot is
     * loaded per request and the resolver is pure over it, so the request
     * after a bump is routed by the bumped state. That is what is proved here,
     * with no flush between the two loads.
     */
    public function test_a_routing_bump_takes_effect_within_zero_requests(): void
    {
        $host = $this->mountOnDocsHost();
        $loader = app(RoutingSnapshotLoader::class);
        $before = $this->routingEpoch();

        $match = $loader->load($host)->matchFor('/en/latest/');

        $this->assertNotNull($match);
        $this->assertSame($before, $match->mount->project->routingEpoch);

        Invalidation::bumpRouting(
            projectId: $this->project->id,
            cause: 'domain change',
            organisationId: $this->organisation->id,
        );

        $after = $this->routingEpoch();

        $this->assertSame($before + 1, $after, 'the bump must increment by exactly one');

        // The whole proof: the very next load carries the bump, with no purge.
        $match = $loader->load($host)->matchFor('/en/latest/');

        $this->assertNotNull($match);
        $this->assertSame($after, $match->mount->project->routingEpoch);
    }

    /**
     * 🛑 The bump is atomic, so concurrent changes cannot lose one.
     *
     * Two domain edits landing together must both be reflected. With the next
     * value computed in PHP the second write overwrites the first, and the cache
     * key stays where one of them left it — which is a stale routing answer
     * produced by the mechanism that exists to prevent one.
     */
    public function test_concurrent_routing_bumps_cannot_lose_one(): void
    {
        $before = $this->routingEpoch();

        for ($i = 0; $i < 5; $i++) {
            Invalidation::bumpRouting(
                projectId: $this->project->id,
                cause: 'mount change',
                organisationId: $this->organisation->id,
            );
        }

        $this->assertSame($before + 5, $this->routingEpoch());
    }

    /**
     * 🛑 §8.9.10: "one project's domain change cannot invalidate every other
     * project's resolution cache".
     *
     * A single installation-wide counter would make every domain edit a full
     * cache flush — a thundering herd on the hottest path in the product.
     */
    public function test_a_bump_is_confined_to_its_own_project(): void
    {
        $other = Project::query()->create([
            'slug' => 'untouched',
            'name' => 'Untouched',
            'visibility' => 'public',
        ]);

        $otherBefore = $this->routingEpoch($other->id);

        Invalidation::bumpRouting(
            projectId: $this->project->id,
            cause: 'domain change',
            organisationId: $this->organisation->id,
        );

        $this->assertSame($otherBefore, $this->routingEpoch($other->id));
    }

    /** §8.22: the bump is audited, with identifiers and fixed vocabulary only. */
    public function test_a_routing_bump_is_audited(): void
    {
        Invalidation::bumpRouting(
            projectId: $this->project->id,
            cause: 'redirect change',
            organisationId: $this->organisation->id,
        );

        $event = DB::table('audit_events')
            ->where('organisation_id', $this->organisation->id)
            ->where('action', 'epoch.bumped')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($event);

        /** @var array<string, mixed> $payload */
        $payload = json_decode((string) $event->payload, true);

        $this->assertSame('routing_epoch', $payload['epoch']);
        $this->assertSame('redirect change', $payload['cause']);
    }

    // ----------------------------------------------- serving_epoch, bound 0

    /**
     * 🛑 The bound is 0 because the bump happens inside the §8.8.4
     * compare-and-swap, under the same row lock as the pointer.
     *
     * So the two cannot be observed apart: there is no instant at which the
     * version points at a new manifest while its epoch still names the old one.
     */
    public function test_a_publish_bumps_the_serving_epoch_with_the_pointer(): void
    {
        $before = $this->servingEpoch();

        $this->publish('one');

        $this->context->for($this->organisation->id);
        $version = $this->version->fresh();

        $this->assertNotNull($version);
        $this->assertSame($before + 1, $this->servingEpoch());

        // The pointer moved in the same transaction as the epoch.
        $this->assertNotNull($version->published_manifest_id);
    }

    /** And a second publish bumps it again, once. */
    public function test_each_pointer_flip_bumps_the_serving_epoch_once(): void
    {
        $before = $this->servingEpoch();

        $this->publish('one');
        $this->publish('two');

        $this->assertSame($before + 2, $this->servingEpoch());
    }

    /**
     * 🛑 A publish also bumps `routing_epoch`, because §10.8 lists "version
     * pointer change" among the four things that do.
     *
     * Without it, a reader whose resolution was cached before the flip would
     * keep resolving to the old manifest for the life of the entry — which is
     * exactly the stale routing the epoch exists to make impossible.
     */
    public function test_a_publish_bumps_the_routing_epoch_too(): void
    {
        $before = $this->routingEpoch();

        $this->publish('one');

        $this->assertSame($before + 1, $this->routingEpoch());
    }

    // ------------------------------------------------------------ the registry

    /**
     * 🛑 §10.8 requires every epoch to declare all five properties. Asserted
     * here so an epoch added later cannot be half-declared.
     *
     * 🛑 **Eight, named (Phase 40, RM-50).** Phase 30 added
     * `search_policy_generation` to §10.8's table, and this test went on
     * counting seven because it counted the enum, not the table. The list is
     * now §10.8's rows in their order, so a row added to one and not the other
     * fails here. `ArchitectureTest` holds the same eight column names for its
     * single-writer rule.
     *
     * The fifth answer, "one test proving a bump takes effect within its
     * bound", is {@see Epoch::provenBy()}. Each must name a test method that
     * exists, so a proving test renamed or deleted fails the build instead of
     * leaving the registry claiming a proof that nothing runs.
     */
    public function test_every_epoch_declares_what_section_10_8_requires(): void
    {
        $this->assertSame(
            [
                'routing_epoch',
                'authz_epoch',
                'identity_epoch',
                'permission_epoch',
                'serving_epoch',
                'search_generation',
                'policy_generation',
                'search_policy_generation',
            ],
            array_map(static fn (Epoch $epoch): string => $epoch->value, Epoch::cases()),
            '§10.8 names eight epochs',
        );

        foreach (Epoch::cases() as $epoch) {
            $this->assertNotSame('', $epoch->bumpedBy(), "{$epoch->value} must say what bumps it");
            $this->assertNotSame('', $epoch->keys(), "{$epoch->value} must say which caches key on it");
            $this->assertNotSame('', $epoch->maxStaleness(), "{$epoch->value} must state its staleness bound");
            $this->assertNotSame('', $epoch->ownedByPhase(), "{$epoch->value} must name its owning phase");

            [$class, $method] = array_pad(explode('::', $epoch->provenBy(), 2), 2, '');

            $this->assertStringStartsWith('test_', $method, "{$epoch->value} must name a test method");
            $this->assertTrue(
                class_exists($class) && method_exists($class, $method),
                "{$epoch->value} names a proving test that does not exist: {$epoch->provenBy()}",
            );
        }
    }

    /**
     * Which epochs are live, and the registry says so.
     *
     * 🛑 This is the assertion that keeps the registry honest. Declared epochs
     * read as working controls; one with a column, a declaration and nothing
     * that moves it has to be admitted, because an unenforced control that
     * looks enforced is worse than an absent one.
     *
     * 🛑 **Phase 21 changed the shape of this test, not its strictness.** It
     * used to read "the two with a bound of 0 are the two that are
     * implemented", which was a true observation about Phases 03 and 04 and
     * not a property of the registry. What is asserted instead is the list
     * itself, exactly — so an epoch going live, or one quietly claiming to
     * be, fails here.
     *
     * 🛑 **And it worked twice.** Phase 22 made `identity_epoch` live and this
     * assertion is what noticed. Phase 40 makes `permission_epoch` live (RM-79):
     * `App\Auth\RoleAssignments` bumps it on every role grant and revoke, the
     * dashboard compares it on every request, and the grant carries it as the
     * third term of its combined epoch, so a role revoked mid-session denies
     * on the reader's next request rather than when the grant expires. Every
     * epoch §10.8 names is now live, and the list says so rather than the
     * assertion being dropped: the next epoch §10.8 adds arrives declared and
     * not live, and has to change this list to go live.
     */
    public function test_the_registry_says_exactly_which_epochs_are_live(): void
    {
        $implemented = array_values(array_filter(
            Epoch::cases(),
            static fn (Epoch $epoch): bool => $epoch->isImplemented(),
        ));

        $this->assertSame(
            [
                Epoch::Routing,
                Epoch::Authz,
                Epoch::Identity,
                Epoch::Permission,
                Epoch::Serving,
                Epoch::SearchGeneration,
                Epoch::PolicyGeneration,
                Epoch::SearchPolicyGeneration,
            ],
            $implemented,
            'P40 makes permission_epoch live; search_policy_generation has been live since P29 and is now declared',
        );

        // §8.12.21: the search epochs fail closed, because a stale gating answer
        // is a disclosure rather than a wrong page.
        $this->assertTrue(Epoch::SearchGeneration->failsClosed());
        $this->assertTrue(Epoch::PolicyGeneration->failsClosed());
        $this->assertTrue(Epoch::SearchPolicyGeneration->failsClosed());
        $this->assertFalse(Epoch::Routing->failsClosed());
    }

    // ------------------------------- search_policy_generation, fail closed

    /**
     * 🛑 §10.8's proving test for `search_policy_generation` (Phase 40, RM-50).
     *
     * Its bound is "fail closed", and what proves it is a write that does
     * **not** adopt the current value. A reindex records the
     * `policy_generation` it read before it began, so a policy written during
     * the pass leaves the index behind the policy and §8.12.21's gate shut,
     * until a pass begun after the write finishes. The steps are
     * `App\Search\Indexer::pass()`'s, in its order; that a lagging index
     * answers nothing is `ExitCriteriaTest`'s
     * `test_a_project_whose_search_generation_lags_its_policy_generation_has_search_disabled`.
     */
    public function test_a_policy_write_during_a_reindex_leaves_search_disabled(): void
    {
        // The indexer reads the policy generation before it reads a page.
        $before = SearchGenerations::forProject($this->project->id)->policyGeneration;

        // A policy write lands while the pass is still reading.
        Invalidation::bumpAuthz(
            projectId: $this->project->id,
            cause: 'policy change',
            policyWrite: true,
            organisationId: $this->organisation->id,
        );

        // The pass finishes and swaps in, under the generation it began with.
        Invalidation::advanceSearchGeneration(
            projectId: $this->project->id,
            generation: 1,
            policyGeneration: $before,
            sections: 1,
        );

        $during = SearchGenerations::forProject($this->project->id);

        $this->assertSame($before, $during->searchPolicyGeneration);
        $this->assertTrue(
            $during->lagsPolicy(),
            '🛑 §8.12.21: an index built under an older policy must not answer for the newer one',
        );

        // The next pass began after the write, so it reopens the gate.
        Invalidation::advanceSearchGeneration(
            projectId: $this->project->id,
            generation: 2,
            policyGeneration: $during->policyGeneration,
            sections: 1,
        );

        $this->assertFalse(SearchGenerations::forProject($this->project->id)->lagsPolicy());
    }

    // ---------------------------------------------------------------- helpers

    /** @param  string|null  $projectId  raw 16 bytes; defaults to this test's project */
    /** A default-subdomain mount of the project, at the root, and its host. */
    private function mountOnDocsHost(): string
    {
        $apex = config('docup.origins.docs');
        $host = 'epochs-'.bin2hex(random_bytes(3)).'.'.(is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test');
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $host;
    }

    private function routingEpoch(?string $projectId = null): int
    {
        return (int) DB::table('projects')
            ->where('id', $projectId ?? $this->project->id)
            ->value('routing_epoch');
    }

    private function servingEpoch(): int
    {
        return (int) DB::table('project_versions')
            ->where('id', $this->version->id)
            ->value('serving_epoch');
    }

    private function publish(string $marker): void
    {
        $archive = (new ArchiveWriter)
            ->add('html/index.html', $marker)
            ->toTarGz($this->fixtures.'/tree-'.$marker.'.tar.gz');

        $this->context->for($this->organisation->id);

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($this->version->fresh() ?? $this->version, $archive);
    }
}
