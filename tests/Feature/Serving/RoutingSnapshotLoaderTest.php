<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Serving\HostKind;
use App\Serving\RoutingSnapshotLoader;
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
    }

    public function test_an_identifier_is_written_as_canonical_text(): void
    {
        $id = Uuid::v7();

        $this->assertSame(Uuid::toText($id), RoutingSnapshotLoader::identify($id));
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

    private function mount(string $host, ?string $versionScope = null): void
    {
        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => DB::table('domains')->where('host', $host)->value('id'),
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'version_scope' => $versionScope,
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
