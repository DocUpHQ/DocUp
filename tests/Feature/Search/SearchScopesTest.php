<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Access\AccessReason;
use App\Access\ReaderPolicies;
use App\Models\ProjectVersion;
use App\Search\AuthorisedScope;
use App\Search\DocumentHit;
use App\Search\Indexer;
use App\Search\ScopeFact;
use App\Search\ScopeKind;
use App\Search\ScopeRequest;
use App\Search\SearchCandidate;
use App\Search\SearchGenerations;
use App\Search\SearchScopes;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * {@see SearchScopes} on its own: the scope it builds before an engine runs,
 * and the per-hit decision it makes afterwards.
 *
 * The other tests in this directory search through it. These pin what a
 * search cannot show from outside:
 *
 * - where the row budget stops;
 * - when a closed gate is reported, and what it records;
 * - which rows a version filter or a narrowed mount passes over;
 * - that each hit is decided with its own mount, version, language and
 *   generation, not a neighbour's.
 */
final class SearchScopesTest extends TestCase
{
    /** InnoDB FULLTEXT indexes are written at commit; the trait says why. */
    use CommitsSearchDocuments;

    private SearchFixture $guide;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->guide = $this->searchFixture('scopes');
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    /**
     * 🛑 One budget for the whole query, carried from mount to mount, and the
     * walk stops when it is spent.
     *
     * `SearchReach` never passes a mount twice. This test does, so that each
     * step of the arithmetic shows:
     *
     * 1. two rows;
     * 2. two more;
     * 3. all of the other project's rows but one;
     * 4. the one row the budget has left;
     * 5. nothing.
     */
    public function test_one_row_budget_spans_the_mounts_and_stops_the_walk_when_spent(): void
    {
        $api = $this->searchSibling($this->guide, 'api');
        $this->index($this->guide, $this->publish($this->guide, 'v1'));
        $this->index($api, $this->publish($api, 'v1'));

        $this->rowsTo($this->guide, 2);
        $this->rowsTo($api, SearchScopes::MAX_SCOPE_ROWS - 5);

        $guide = $this->guide->mount('/');
        $other = $api->mount('/'.$api->project->slug.'/');
        $names = [$guide->project->id => 'guide', $other->project->id => 'api'];

        $scope = app(SearchScopes::class)->forMounts([$guide, $guide, $other, $guide, $guide]);

        $this->assertCount(SearchScopes::MAX_SCOPE_ROWS, $scope->facts, 'the cap is reached and not passed');
        $this->assertSame(
            ['guide' => 5, 'api' => SearchScopes::MAX_SCOPE_ROWS - 5],
            array_count_values(array_map(static fn (ScopeFact $fact): string => $names[$fact->projectId], $scope->facts)),
        );
        $this->assertFalse($scope->gateClosed);
    }

    /**
     * A project with no index has nothing to search. It adds no facts and
     * reports no closed gate, however far its policy has moved. A closed
     * gate tells the reader search is off until a reindex, which is wrong
     * for a project that was never indexed.
     */
    public function test_a_project_never_indexed_is_not_reported_as_gated(): void
    {
        $this->publish($this->guide, 'v1');
        $this->bumpPolicy();
        DB::table('projects')->where('id', $this->guide->project->id)->update(['search_generation' => 0]);

        $generations = SearchGenerations::forProject($this->guide->project->id);
        $this->assertFalse($generations->isIndexed(), 'precondition: no live generation');
        $this->assertTrue($generations->lagsPolicy(), 'precondition: the policy has moved since');

        $scope = app(SearchScopes::class)->forMount($this->guide->mount('/'));

        $this->assertSame([], $scope->facts);
        $this->assertFalse($scope->gateClosed);
        $this->assertSame([], $this->staleRefusals());
    }

    /**
     * 🛑 §8.12.21: a project whose index lags its policy is refused as a
     * whole. The refusal comes from `EffectiveAccess`, recorded once,
     * against the first version this mount exposes. Here that is v2, though
     * v1 comes first.
     */
    public function test_a_lagging_project_is_refused_once_against_the_first_version_its_mount_exposes(): void
    {
        $this->publish($this->guide, 'v1');
        $second = $this->publish($this->guide, 'v2');
        $this->index($this->guide, $second);
        $this->bumpPolicy();

        $scope = app(SearchScopes::class)->forMount(self::exposing($this->guide->mount('/'), ['v2']));

        $this->assertSame([], $scope->facts);
        $this->assertTrue($scope->gateClosed);
        $this->assertSame([Uuid::toText($second->id)], $this->staleRefusals());
    }

    /**
     * Still refused when its mount exposes no version, with no refusal
     * recorded: there is no version to record it against.
     */
    public function test_a_lagging_project_whose_mount_exposes_no_version_is_refused_with_nothing_recorded(): void
    {
        $this->index($this->guide, $this->publish($this->guide, 'v1'));
        $this->bumpPolicy();

        $scope = app(SearchScopes::class)->forMount(self::exposing($this->guide->mount('/'), ['v9']));

        $this->assertSame([], $scope->facts);
        $this->assertTrue($scope->gateClosed);
        $this->assertSame([], $this->staleRefusals());
    }

    /**
     * The first project request naming a version filters by it, and a row
     * for another version is passed over, not the end of the walk. An empty
     * version is no filter.
     */
    public function test_a_version_filter_reads_past_the_rows_of_other_versions(): void
    {
        $this->index($this->guide, $this->publish($this->guide, 'v1'), $this->publish($this->guide, 'v2'));
        $mount = $this->guide->mount('/');
        $slug = $this->guide->project->slug;

        $filtered = app(SearchScopes::class)->forMount($mount, null, [
            new ScopeRequest(ScopeKind::Project, $slug),
            new ScopeRequest(ScopeKind::Project, $slug, 'v2'),
        ]);

        $this->assertSame(['v2'], self::versionsOf($filtered), "v1's row sorts first and is passed over");
        $this->assertFalse($filtered->gateClosed, 'an index in step with its policy is not gated');

        $unfiltered = app(SearchScopes::class)->forMount($mount, null, [new ScopeRequest(ScopeKind::Project, $slug, '')]);

        $this->assertSame(['v1', 'v2'], self::versionsOf($unfiltered));
    }

    /**
     * 🛑 §9.2: every version a search reaches is decided, and all of them are
     * recorded with one write. A write each made a search wait for the disk
     * once a version (RM-302).
     */
    public function test_every_version_a_search_decides_is_recorded_in_one_write(): void
    {
        $versions = [$this->publish($this->guide, 'v1'), $this->publish($this->guide, 'v2')];
        $this->index($this->guide, ...$versions);
        $mount = $this->guide->mount('/');
        $writes = 0;

        DB::listen(static function (QueryExecuted $query) use (&$writes): void {
            $writes += (int) str_contains(strtolower($query->sql), 'insert into `access_decisions`');
        });

        app(SearchScopes::class)->forMount($mount);

        $this->assertSame(1, $writes);
        $this->assertEqualsCanonicalizing(
            array_map(static fn (ProjectVersion $version): string => Uuid::toText($version->id), $versions),
            DB::table('access_decisions')
                ->where('project_id', Uuid::toBytes($mount->project->id))
                ->where('outcome', 'allow')
                ->pluck('version_id')
                ->map(static fn (string $id): string => Uuid::toText($id))
                ->all(),
        );
    }

    /** A row for a version the mount does not expose is passed over, and the rows after it are read. */
    public function test_a_row_for_a_version_the_mount_does_not_expose_is_passed_over(): void
    {
        $this->index($this->guide, $this->publish($this->guide, 'v1'), $this->publish($this->guide, 'v2'));

        $scope = app(SearchScopes::class)->forMount(self::exposing($this->guide->mount('/'), ['v2']));

        $this->assertSame(['v2'], self::versionsOf($scope));
    }

    /**
     * 🛑 A hit whose fact this class did not build has no decision behind it,
     * so it is withheld. Without the mount or the version there is nothing
     * to decide it with.
     */
    public function test_a_hit_whose_fact_lacks_its_mount_or_version_is_never_readable(): void
    {
        $this->index($this->guide, $this->publish($this->guide, 'v1'));
        $fact = $this->onlyFact();

        $candidates = [
            $kept = self::candidate($fact, 'index.html'),
            self::candidate(self::with($fact, ['mount' => null]), 'index.html'),
            self::candidate(self::with($fact, ['version' => null]), 'index.html'),
            self::candidate(self::with($fact, ['mount' => null, 'version' => null]), 'index.html'),
        ];

        $this->assertSame([$kept], app(SearchScopes::class)->readable($candidates));
    }

    /**
     * 🛑 Hits are decided in batches, and each batch is one mount, one version
     * and one generation, because each changes the decision. Here each
     * withheld hit differs from the readable one in a single input, so a
     * batch that ignored that input would show it.
     */
    public function test_each_hit_is_decided_with_its_own_mount_version_and_generation(): void
    {
        $this->publish($this->guide, 'v2', visibility: 'members');
        $this->index($this->guide, $this->publish($this->guide, 'v1'));
        $fact = $this->onlyFact();
        $mount = $this->guide->mount('/');
        $members = self::versionNamed($mount, 'v2');

        $candidates = [
            $public = self::candidate($fact, 'index.html'),
            self::candidate(
                self::with($fact, ['version' => $members, 'versionId' => $members->id, 'versionSlug' => $members->slug]),
                'members-version.html',
            ),
            self::candidate(self::with($fact, ['mount' => self::secondMount($mount, exposure: 'members')]), 'members-mount.html'),
            self::candidate(self::with($fact, ['searchPolicyGeneration' => $fact->searchPolicyGeneration - 1]), 'stale.html'),
        ];

        $this->assertSame([$public], app(SearchScopes::class)->readable($candidates));
    }

    /**
     * 🛑 The language is in the batch too: a rule can match one language and
     * not another, so a French hit is decided by the rule for French pages.
     */
    public function test_a_hit_in_another_language_is_decided_by_that_languages_rules(): void
    {
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->guide->project);
        $policies->addRule(
            $this->guide->project,
            label: 'French pages need a sign-in',
            allow: true,
            requirement: ['leaf' => 'binding', 'driver' => 'oidc'],
            languages: ['fr'],
        );
        $policies->addRule(
            $this->guide->project,
            label: 'everything else is public',
            allow: true,
            requirement: ['leaf' => 'public'],
            publicCacheMode: true,
        );
        $this->index($this->guide, $this->publish($this->guide, 'v1'));
        $fact = $this->onlyFact();

        $candidates = [
            $english = self::candidate($fact, 'index.html'),
            self::candidate(self::with($fact, ['language' => 'fr']), 'guide.html'),
        ];

        $this->assertSame([$english], app(SearchScopes::class)->readable($candidates));
    }

    private function publish(SearchFixture $fixture, string $slug, string $visibility = 'public'): ProjectVersion
    {
        $version = $fixture->version($slug, $visibility);
        $fixture->publish($version, [
            'html/index.html' => '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'.$slug.'</title></head>'
                .'<body><main><h1 id="top">'.$slug.'</h1><p>The '.$slug.' page.</p></main></body></html>',
        ]);

        return $version;
    }

    /** Index a project. Its channels are what the indexer reads, so a second version is indexed as `latest`. */
    private function index(SearchFixture $fixture, ProjectVersion $default, ?ProjectVersion $latest = null): void
    {
        $fixture->channels(default: $default, latest: $latest);
        app(Indexer::class)->indexProject($fixture->project);
    }

    /** A policy write, which moves `policy_generation` past the index. */
    private function bumpPolicy(): void
    {
        Invalidation::bumpAuthz(
            projectId: $this->guide->project->id,
            cause: 'policy',
            policyWrite: true,
            organisationId: $this->guide->organisation->id,
        );
    }

    /**
     * Bring a project's scope rows to `$total` by copying its one row under
     * new build ids. Each copy is authorised as the original is, and the
     * budget counts nothing else.
     */
    private function rowsTo(SearchFixture $fixture, int $total): void
    {
        $rows = DB::table('search_mount_scopes')->where('project_id', $fixture->project->id)->get();
        $this->assertCount(1, $rows, 'one version on one mount, indexed once');
        $row = $rows[0];

        DB::table('search_mount_scopes')->insert(array_map(static fn (): array => [
            'id' => Uuid::v7(),
            'organisation_id' => $row->organisation_id,
            'project_id' => $row->project_id,
            'project_version_id' => $row->project_version_id,
            'component_mount_id' => $row->component_mount_id,
            'build_id' => Uuid::v7(),
            'build_generation' => $row->build_generation,
            'generation' => $row->generation,
            'scope' => $row->scope,
            'min_access' => $row->min_access,
            'language' => $row->language,
            'channel' => $row->channel,
            'created_at' => now(),
        ], range(2, $total)));
    }

    /** @return list<string> the versions §8.12.21's refusal was recorded against */
    private function staleRefusals(): array
    {
        return array_values(DB::table('access_decisions')
            ->where('project_id', $this->guide->project->id)
            ->where('reason_code', AccessReason::SearchGenerationStale->value)
            ->where('surface', 'search')
            ->pluck('version_id')
            ->map(static fn (mixed $id): string => Uuid::toText(is_string($id) ? $id : ''))
            ->all());
    }

    private function onlyFact(): ScopeFact
    {
        $facts = app(SearchScopes::class)->forMount($this->guide->mount('/'))->facts;
        $this->assertCount(1, $facts, 'one public version, one mount, one row');

        return $facts[0];
    }

    /** @return list<string> */
    private static function versionsOf(AuthorisedScope $scope): array
    {
        $slugs = array_values(array_unique(array_map(static fn (ScopeFact $fact): string => $fact->versionSlug, $scope->facts)));
        sort($slugs);

        return $slugs;
    }

    private static function versionNamed(SnapshotMount $mount, string $slug): SnapshotVersion
    {
        foreach ($mount->project->versions as $version) {
            if ($version->slug === $slug) {
                return $version;
            }
        }

        self::fail("the snapshot has no version {$slug}");
    }

    /**
     * The same mount narrowed to some versions, as a version-scoped mount is.
     *
     * @param  list<string>  $versions
     */
    private static function exposing(SnapshotMount $mount, array $versions): SnapshotMount
    {
        return new SnapshotMount(
            id: $mount->id,
            pathPrefix: $mount->pathPrefix,
            mode: $mount->mode,
            mountExposure: $mount->mountExposure,
            isIndexable: $mount->isIndexable,
            project: $mount->project,
            versionScope: $versions,
        );
    }

    /** A second mount of the same project, with its own exposure. */
    private static function secondMount(SnapshotMount $mount, string $exposure): SnapshotMount
    {
        return new SnapshotMount(
            id: Uuid::v7(),
            pathPrefix: 'second',
            mode: $mount->mode,
            mountExposure: $exposure,
            isIndexable: $mount->isIndexable,
            project: $mount->project,
        );
    }

    /**
     * The fact with some fields changed, as a hit from elsewhere would carry.
     *
     * @param  array<string, mixed>  $changes  constructor arguments, by name
     */
    private static function with(ScopeFact $fact, array $changes): ScopeFact
    {
        return new ScopeFact(...[...get_object_vars($fact), ...$changes]);
    }

    private static function candidate(ScopeFact $fact, string $remainder): SearchCandidate
    {
        return new SearchCandidate(
            hit: new DocumentHit(
                buildId: $fact->buildId,
                buildGeneration: $fact->buildGeneration,
                path: $remainder,
                anchor: null,
                title: 'Title',
                headingPath: 'Title',
                pageTitle: 'Title',
                content: 'Body',
                rank: 1,
                score: 1.0,
            ),
            fact: $fact,
            remainder: $remainder,
        );
    }
}
