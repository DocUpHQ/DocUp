<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Auth\OrganisationContext;
use App\Branding\ResolvedFrameAncestors;
use App\Domains\Domains;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\HostKind;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The routing snapshot loader's answers for the hosts and rows that serve
 * nothing, or less than they appear to (§8.9.1).
 *
 * The serving path's one database read decides what a host can serve before
 * anything is authorised, so each of these is a statement about what a
 * reader gets: a hard 404 for a host that cannot be a host, no mounts for a
 * host nobody has mounted, nothing for a deleted project, and every version
 * for a scope a bad write left unreadable — the last one deliberate, and
 * explained where it is decided.
 */
final class RoutingSnapshotLoaderTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Loader Co',
            'slug' => 'loader-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'loaded',
            'name' => 'Loaded',
            'visibility' => 'public',
        ]);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** A host that is not a hostname cannot match a row, so nothing is asked of the database. */
    public function test_a_host_that_is_not_a_hostname_serves_nothing(): void
    {
        $snapshot = $this->loader()->load('not a host!');

        $this->assertSame(HostKind::Custom, $snapshot->kind);
        $this->assertFalse($snapshot->servable);
        $this->assertSame([], $snapshot->mounts);
    }

    /** A verified host nobody has mounted anything on is servable and empty, which is a 404 for every path. */
    public function test_a_verified_host_with_no_mounts_has_none(): void
    {
        $host = $this->host();

        $snapshot = $this->loader()->load($host);

        $this->assertTrue($snapshot->servable);
        $this->assertSame([], $snapshot->mounts);
    }

    /** A deleted project's mount stays in the table through §8.22.6's recovery window and serves nothing. */
    public function test_a_deleted_projects_mount_serves_nothing(): void
    {
        $host = $this->host();
        $this->mount($host);
        $this->assertCount(1, $this->loader()->load($host)->mounts);

        DB::table('projects')->where('id', $this->project->id)->update(['deleted_at' => now()]);

        $this->assertSame([], $this->loader()->load($host)->mounts);
    }

    /**
     * A known host that may not serve is still reported as the kind it is:
     * "known and answers nothing" is a different fact from "unknown" (§8.10.6),
     * and the kind is part of it.
     */
    public function test_a_suspended_host_is_still_reported_as_its_kind(): void
    {
        config(['docup.origins.docs' => 'docs.example.test']);
        $host = 'suspended-'.bin2hex(random_bytes(3)).'.docs.example.test';

        DB::table('domains')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => HostKind::DefaultSubdomain->value,
            'state' => 'suspended',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $snapshot = $this->loader()->load($host);

        $this->assertFalse($snapshot->servable);
        $this->assertSame(HostKind::DefaultSubdomain, $snapshot->kind);
        $this->assertSame([], $snapshot->mounts);
    }

    /**
     * A deleted project's mount drops out on its own: the host's other mounts,
     * after it in order, still serve.
     */
    public function test_a_deleted_projects_mount_does_not_take_the_mounts_after_it(): void
    {
        $this->context->for($this->organisation->id);
        $other = Project::query()->create(['slug' => 'other', 'name' => 'Other', 'visibility' => 'public']);
        $this->context->forget();

        $host = $this->host();
        $this->mount($host);
        $this->mount($host, projectId: $other->id, prefix: 'other', position: 1);

        DB::table('projects')->where('id', $this->project->id)->update(['deleted_at' => now()]);

        $mounts = $this->loader()->load($host)->mounts;

        $this->assertCount(1, $mounts);
        $this->assertSame('other', $mounts[0]->project->slug);
    }

    /** §7.3's optional project URL prefix reaches the resolver, and its absence stays an absence. */
    public function test_a_projects_url_prefix_reaches_the_snapshot(): void
    {
        $host = $this->host();
        $this->mount($host);

        $this->assertNull($this->loader()->load($host)->mounts[0]->project->urlPrefix);

        DB::table('projects')->where('id', $this->project->id)->update(['url_prefix' => 'manual']);

        $this->assertSame('manual', $this->loader()->load($host)->mounts[0]->project->urlPrefix);
    }

    /**
     * §8.14.16: a project's resolved `frame-ancestors` reaches the snapshot,
     * and a project nothing has reconciled reads as the default.
     */
    public function test_a_projects_frame_ancestors_reach_the_snapshot(): void
    {
        $host = $this->host();
        $this->mount($host);

        $this->assertSame(
            ResolvedFrameAncestors::DEFAULT,
            $this->loader()->load($host)->mounts[0]->project->frameAncestors,
        );

        DB::table('projects')
            ->where('id', $this->project->id)
            ->update(['resolved_frame_ancestors' => "'self' https://partner.example.com"]);

        $this->assertSame(
            "'self' https://partner.example.com",
            $this->loader()->load($host)->mounts[0]->project->frameAncestors,
        );
    }

    /**
     * §8.20.1: a host that is not a preview host loads no preview version, and
     * leaving one out loses nothing listed after it.
     */
    public function test_a_preview_is_left_out_and_takes_no_other_version_with_it(): void
    {
        $host = $this->host();
        $this->mount($host);

        $this->context->for($this->organisation->id);

        foreach (['pr-7' => 'preview', 'v1' => 'channel'] as $slug => $kind) {
            (new ProjectVersion)->forceFill([
                'organisation_id' => $this->organisation->id,
                'project_id' => $this->project->id,
                'slug' => $slug,
                'kind' => $kind,
                'language' => 'en',
                'visibility' => 'public',
                'publish_mode' => ProjectVersion::defaultPublishModeFor($kind),
            ])->save();
        }

        $this->context->forget();

        $slugs = array_map(
            static fn (SnapshotVersion $version): string => $version->slug,
            $this->loader()->load($host)->mounts[0]->project->versions,
        );

        $this->assertSame(['v1'], $slugs);
    }

    /**
     * A stored scope keeps its slugs, in order, as a list, and drops anything
     * that is not one. Only `Domains::mount()` validates a scope, so a row
     * written any other way reaches this decoder as it is.
     */
    public function test_a_version_scope_keeps_its_slugs_and_drops_anything_else(): void
    {
        $host = $this->host();
        $this->mount($host, versionScope: '[1, "v1", null, "v2"]');

        $this->assertSame(['v1', 'v2'], $this->loader()->load($host)->mounts[0]->versionScope);
    }

    /**
     * A version scope that is JSON but not a list resolves to every version,
     * as decodeScope() decides and explains; a scope that must restrict is
     * validated where it is written.
     */
    public function test_a_version_scope_that_is_not_a_list_scopes_nothing(): void
    {
        $host = $this->host();
        $this->mount($host, versionScope: '"v1"');

        $mounts = $this->loader()->load($host)->mounts;

        $this->assertCount(1, $mounts);
        $this->assertNull($mounts[0]->versionScope);
    }

    /** An installation with no preview origin has no preview hosts, and its other hosts still load. */
    public function test_without_a_preview_origin_a_custom_host_still_loads(): void
    {
        config(['docup.origins.preview' => '']);
        $host = $this->host();
        $this->mount($host);

        $snapshot = $this->loader()->load($host);

        $this->assertSame(HostKind::Custom, $snapshot->kind);
        $this->assertCount(1, $snapshot->mounts);
    }

    /**
     * The key a snapshot cache would have to use: the host's and nothing
     * else's, because a key derived from the snapshot's own epoch could never
     * be invalidated (§8.9.10 as amended).
     */
    public function test_the_cache_key_is_the_hosts_alone(): void
    {
        $this->assertSame(RoutingSnapshotLoader::cacheKey('docs.example.org'), RoutingSnapshotLoader::cacheKey('docs.example.org'));
        $this->assertNotSame(RoutingSnapshotLoader::cacheKey('docs.example.org'), RoutingSnapshotLoader::cacheKey('api.example.org'));
        $this->assertStringNotContainsString('docs.example.org', RoutingSnapshotLoader::cacheKey('docs.example.org'));

        // In a namespace of its own, so it cannot collide with another cache's key in the shared store.
        $this->assertStringStartsWith('routing:host:', RoutingSnapshotLoader::cacheKey('docs.example.org'));
    }

    public function test_an_identifier_is_written_as_canonical_text(): void
    {
        $id = Uuid::v7();

        $this->assertSame(Uuid::toText($id), RoutingSnapshotLoader::identify($id));
    }

    /**
     * 🛑 §8.10.8 (RM-462): `example.com` is a custom domain like any other. It
     * was proven, certified and shown as live, and answered every page with a
     * 404, because it is stored as an `apex` and no host resolves as one.
     */
    public function test_a_proven_two_label_domain_serves_its_mount(): void
    {
        $host = 'apex-'.bin2hex(random_bytes(3)).'.test';
        app(OrganisationContext::class)->for($this->organisation->id);
        $domain = app(Domains::class)->add($this->organisation->id, $host);
        app(OrganisationContext::class)->forget();
        $this->assertSame('apex', $domain->kind);
        $this->mount($host);

        $this->assertFalse($this->loader()->load($host)->servable, 'not before it is proven');

        DB::table('domains')->where('id', $domain->id)->update(['state' => 'active', 'verified_at' => now()]);
        $snapshot = $this->loader()->load($host);

        $this->assertTrue($snapshot->servable);
        $this->assertSame(HostKind::Custom, $snapshot->kind);
        $this->assertCount(1, $snapshot->mounts);
    }

    private function loader(): RoutingSnapshotLoader
    {
        return app(RoutingSnapshotLoader::class);
    }

    /** A verified custom host of this test's organisation, with nothing mounted on it. */
    private function host(): string
    {
        $host = 'loader-'.bin2hex(random_bytes(3)).'.example.org';

        DB::table('domains')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $host;
    }

    /** A mount on the host, of the fixture's project unless another is named. */
    private function mount(string $host, ?string $versionScope = null, ?string $projectId = null, string $prefix = '', int $position = 0): void
    {
        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => DB::table('domains')->where('host', $host)->value('id'),
            'project_id' => $projectId ?? $this->project->id,
            'path_prefix' => $prefix,
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'version_scope' => $versionScope,
            'position' => $position,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
