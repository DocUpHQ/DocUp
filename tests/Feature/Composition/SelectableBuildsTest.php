<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Artifacts\ArtifactReaper;
use App\Composition\SelectorResolver;
use App\Models\Build;
use App\Models\ComponentMount;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AbuseCorpus;
use Tests\Support\MakesCollectableBuilds;
use Tests\TestCase;

/**
 * Which of a component's builds a version may be composed from (§8.7.5).
 */
final class SelectableBuildsTest extends TestCase
{
    use DatabaseTransactions;
    use MakesCollectableBuilds;

    private Build $reviewed;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootCollectableBuilds('selectable');
        $this->reviewed = $this->aBuild('published', $this->now->copy()->subDays(2));
        $this->madeFrom($this->reviewed, 'v1.0.0');
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** @return iterable<string, array{0: string, 1: string|null}> */
    public static function selectors(): iterable
    {
        yield 'the newest' => ['latest_success', null];
        yield 'a branch' => ['track_branch', 'v1.0.0'];
        yield 'a tag pattern' => ['track_tag_pattern', 'v1.*'];
        yield 'a version range' => ['track_semver_range', '>=1.0'];
        yield 'the latest release' => ['latest_release', null];
    }

    /**
     * 🛑 §8.20.1 (RM-443), abuse corpus `preview-025`: the pull request's build
     * is newer, succeeded and is of the same component. No mount but its own
     * preview's may take it, whatever the mount follows.
     */
    #[DataProvider('selectors')]
    public function test_a_pull_requests_build_is_composed_into_its_own_preview_only(string $selector, ?string $value): void
    {
        $preview = $this->aVersion('pr-7', 'preview');
        $unreviewed = $this->newerBuildOf($preview);
        // As the pipeline records a fork's, wherever it was built.
        $fork = $this->newerBuildOf($this->version, 'preview');

        $chosen = array_map(fn (Build $build): bool => $build->is($this->chosen($selector, $value)), [$unreviewed, $fork]);

        $this->assertSame((int) AbuseCorpus::expect('preview-025'), count(array_filter($chosen)), '🛑 unreviewed pages were composed into a live version');
        $this->assertSame($unreviewed->id, $this->chosen($selector, $value, $preview)?->id);
    }

    /** One pull request can be previewed by two projects, and one of them builds it. */
    public function test_a_preview_pinned_to_the_pull_requests_commit_takes_another_previews_build(): void
    {
        $this->reviewed->forceFill(['commit_sha' => str_repeat('b', 40)])->save();
        $build = $this->newerBuildOf($this->aVersion('pr-7', 'preview'));
        $build->forceFill(['commit_sha' => str_repeat('a', 40)])->save();

        $this->assertSame($build->id, $this->chosen('pinned_commit', str_repeat('a', 40), $this->aVersion('pr-8', 'preview'))?->id);
        $this->assertNull($this->chosen('pinned_commit', str_repeat('a', 40)));
    }

    /** 🛑 §8.6.7, §8.8.9 (RM-442): a build whose files are gone is passed over for the newest that has them. */
    #[DataProvider('selectors')]
    public function test_a_build_whose_files_are_gone_is_not_composed(string $selector, ?string $value): void
    {
        $wiped = $this->newerBuildOf($this->version);
        $this->assertTrue($wiped->is($this->chosen($selector, $value)));

        app(ArtifactReaper::class)->discard($wiped);

        $this->assertTrue($this->reviewed->is($this->chosen($selector, $value)));
    }

    /** A mount pinned to such a build resolves to nothing, so a required one refuses the publish. */
    public function test_a_pin_on_a_build_that_cannot_be_served_resolves_to_nothing(): void
    {
        $this->assertSame($this->reviewed->id, $this->chosen('pinned_build', $this->text($this->reviewed))?->id);

        $unreviewed = $this->newerBuildOf($this->aVersion('pr-7', 'preview'));
        $this->assertNull($this->chosen('pinned_build', $this->text($unreviewed)));

        app(ArtifactReaper::class)->discard($this->reviewed);
        $this->assertNull($this->chosen('pinned_build', $this->text($this->reviewed)));
    }

    /**
     * 🛑 A selector that names a ref matches it in the query, before the
     * candidate limit. The limit took the newest thousand builds on every
     * branch first, so a mount pinned to an old release stopped resolving on
     * a busy component (RM-794, B12-22).
     */
    public function test_a_pinned_ref_is_matched_before_the_candidate_limit(): void
    {
        $newer = $this->aBuild('published', $this->now->copy()->subHour());
        $this->madeFrom($newer, 'main');

        $queries = [];
        DB::listen(static function ($query) use (&$queries): void {
            $queries[] = strtolower($query->sql);
        });

        foreach (['pinned_ref', 'track_branch'] as $selector) {
            $this->assertSame($this->reviewed->id, $this->chosen($selector, 'v1.0.0')?->id, $selector);
        }

        $candidates = array_values(array_filter($queries, static fn (string $sql): bool => str_contains($sql, 'from `builds`') && str_contains($sql, 'limit')));
        $this->assertNotSame([], $candidates);

        foreach ($candidates as $sql) {
            $this->assertStringContainsString('`build_sources`.`ref`', $sql, 'the ref was matched after the limit');
        }
    }

    private function chosen(string $selector, ?string $value, ?ProjectVersion $for = null): ?Build
    {
        $mount = new ComponentMount;
        $mount->forceFill(['component_id' => $this->component->id, 'selector_kind' => $selector, 'selector_value' => $value, 'mount_path' => '']);

        return (new SelectorResolver)->resolve($mount, $for ?? $this->version)->build;
    }

    private function newerBuildOf(ProjectVersion $version, ?string $kind = null): Build
    {
        $build = $this->aBuild('published', $this->now->copy()->subDay());
        $build->forceFill(['project_version_id' => $version->id, 'kind' => $kind ?? ($version->kind === 'preview' ? 'preview' : 'full')])->save();
        $this->madeFrom($build, 'v1.0.0');

        return $build;
    }

    private function aVersion(string $slug, string $kind): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id, 'project_id' => $this->version->project_id,
            'slug' => $slug, 'kind' => $kind, 'language' => 'en', 'publish_mode' => 'auto',
        ])->save();

        return $version;
    }

    /** The ref a build was made from, which every selector but the newest reads. */
    private function madeFrom(Build $build, string $ref): void
    {
        $repository = DB::table('repositories')->where('organisation_id', $this->organisation->id)->value('id');

        if (! is_string($repository)) {
            $repository = Uuid::v7();
            DB::table('repositories')->insert([
                'id' => $repository, 'organisation_id' => $this->organisation->id, 'provider' => 'github', 'provider_host' => 'github.com',
                'clone_url' => 'https://github.com/example/guide.git', 'normalised_url' => 'https://github.com/example/guide', 'default_branch' => 'main',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('build_sources')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $this->organisation->id, 'build_id' => $build->id,
            'repository_id' => $repository, 'ref' => $ref, 'commit_sha' => str_repeat('a', 40),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
