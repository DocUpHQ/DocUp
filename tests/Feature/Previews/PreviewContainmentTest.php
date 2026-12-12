<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Previews;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\Domains;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\CacheDirectives;
use App\Serving\CachePolicy;
use App\Serving\RoutingSnapshot;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Uuid;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.20.1's containment: a preview is served from its own registrable domain,
 * with `no-store` and `noindex`, and from nowhere else.
 *
 * 🛑 The failure this file exists to prevent needs no write path and no bug in
 * the preview machinery. A preview version belongs to an ordinary project, and
 * mounting that *project* on a custom domain is the normal thing an operator
 * does — so `docs.customer.com/en/pr-41/` resolves by default. A pull
 * request's documentation, possibly from a fork and certainly unreviewed, on
 * the customer's own branded domain.
 *
 * The containment is therefore structural: a preview version is never put into
 * a documentation host's routing snapshot at all, so every consumer of that
 * snapshot — the resolver, search scoping, the version switcher, `sitemap.xml`,
 * `hreflang`, the flyout — is contained at once rather than each of them being
 * contained by a check somebody has to remember.
 */
final class PreviewContainmentTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private string $docsHost;

    private string $previewHost;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Containment Co',
            'slug' => 'contain-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $slug = 'contained-'.bin2hex(random_bytes(3));

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Contained',
            'visibility' => 'public',
        ]);

        $this->project->forceFill(['versioning_scheme' => 'multi_version'])->save();

        $this->docsHost = $slug.'.'.config('docup.origins.docs');

        /*
         * `<project>--<version>` under the preview apex, which is the label
         * shape `HostMatcher` splits on its last `--`.
         */
        $this->previewHost = $slug.'--pr-41.'.config('docup.origins.preview');

        $this->version('latest', 'channel');
        $this->version('pr-41', 'preview');

        $this->mountOn($this->docsHost, 'default_subdomain', 'canonical');

        /*
         * 🛑 `serve`, not `canonical`, and the database insists:
         * `domain_mounts_canonical_unique` allows a project exactly one
         * canonical mount. So a preview mount is always a serving mount, and
         * `is_indexable` — derived from `mode = 'canonical'` — is already
         * false for it. The version-based `noindex` is therefore belt and
         * braces rather than the only guard, which is the right way round:
         * a project whose *first* mount was a preview would otherwise have
         * taken canonical and become indexable.
         */
        $this->mountOn($this->previewHost, 'preview', 'serve');
    }

    /**
     * 🛑 The headline containment. If this fails, a pull request's
     * documentation is on the production documentation host.
     */
    public function test_a_preview_version_is_absent_from_a_documentation_hosts_snapshot(): void
    {
        $snapshot = app(RoutingSnapshotLoader::class)->load($this->docsHost);

        self::assertTrue($snapshot->servable);

        $slugs = $this->versionSlugsIn($snapshot);

        self::assertContains('latest', $slugs, 'the ordinary version must still serve');
        self::assertNotContains('pr-41', $slugs, 'a preview must not exist on the documentation host');
    }

    /** And it is present where §8.20.1 puts it, or the feature does nothing. */
    public function test_a_preview_version_is_present_on_the_preview_host(): void
    {
        $snapshot = app(RoutingSnapshotLoader::class)->load($this->previewHost);

        self::assertTrue($snapshot->servable);
        self::assertContains('pr-41', $this->versionSlugsIn($snapshot));
    }

    /**
     * 🛑 §8.20.1's `no-store`, decided from the version rather than the host.
     *
     * A public preview of a public project passes all three of
     * {@see CachePolicy::decide()}'s ordinary inputs, so without the fourth it
     * would be cached at the edge for as long as ordinary documentation —
     * outliving the pull request that justified it.
     */
    public function test_a_public_preview_is_never_publicly_cacheable(): void
    {
        $ordinary = CachePolicy::decide(
            projectIsPublic: true,
            versionIsPublic: true,
            rulePubliclyCacheable: true,
        );

        self::assertStringContainsString('public', $ordinary->cacheControl);

        $preview = CachePolicy::decide(
            projectIsPublic: true,
            versionIsPublic: true,
            rulePubliclyCacheable: true,
            versionIsPreview: true,
        );

        self::assertSame(CacheDirectives::private()->cacheControl, $preview->cacheControl);
        self::assertStringContainsString('no-store', $preview->cacheControl);
        self::assertStringContainsString('no-store', $preview->cdnCacheControl);
        self::assertSame([], $preview->cacheTags, 'a response that is never cached needs no purge tag');
    }

    /**
     * The preview flag can only ever narrow, which is what makes the default
     * safe for call sites that have not been told about previews.
     */
    public function test_the_preview_flag_cannot_widen_a_private_response(): void
    {
        $private = CachePolicy::decide(
            projectIsPublic: false,
            versionIsPublic: true,
            rulePubliclyCacheable: true,
            versionIsPreview: true,
        );

        self::assertStringContainsString('no-store', $private->cacheControl);
    }

    /**
     * 🛑 §8.20.1's distinct registrable domain, at the one write path that
     * could breach it: nothing may hand-mount a project on the preview apex.
     */
    public function test_a_project_cannot_be_mounted_on_a_preview_host(): void
    {
        $domain = Domain::query()->where('host', $this->previewHost)->firstOrFail();

        try {
            app(Domains::class)->mount($domain, $this->project);
            self::fail('mounting a project on a preview host must be refused');
        } catch (DomainRefused $refused) {
            self::assertSame(DomainRejection::PreviewApexNotMountable, $refused->rejection);
        }
    }

    /**
     * @return list<string>
     */
    private function versionSlugsIn(RoutingSnapshot $snapshot): array
    {
        $slugs = [];

        foreach ($snapshot->mounts as $mount) {
            foreach ($mount->project->versions as $version) {
                $slugs[] = $version->slug;
            }
        }

        return array_values(array_unique($slugs));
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
            'published' => true,
            'visibility' => AccessLevel::Public->value,
        ])->save();

        return $version;
    }

    /**
     * 🛑 §8.10.3: one canonical mount per project, and the schema itself
     * refuses a second (Phase 45, RM-124).
     *
     * `setUp()`'s note relies on `domain_mounts_canonical_unique`, and until
     * Phase 45 no test inserted a second canonical mount to see it refused.
     * The key is on a virtual column, `IF(mode = 'canonical', project_id,
     * NULL)`. So only a second canonical collides. Serving mounts carry NULL,
     * and any number of them coexist beside the canonical one.
     */
    public function test_the_schema_refuses_a_second_canonical_mount(): void
    {
        // `setUp()` has already given the project its canonical mount, on the docs host.
        $this->mountOn('serve-a.'.$this->docsHost, 'custom', 'serve');
        $this->mountOn('serve-b.'.$this->docsHost, 'custom', 'serve');

        try {
            $this->mountOn('second.'.$this->docsHost, 'custom', 'canonical');

            $this->fail('🛑 §8.10.3: a second canonical mount for one project was accepted');
        } catch (UniqueConstraintViolationException $refused) {
            $this->assertStringContainsString('domain_mounts_canonical_unique', $refused->getMessage());
        }

        $this->assertSame(
            1,
            DB::table('domain_mounts')->where('project_id', $this->project->id)->where('mode', 'canonical')->count(),
        );
    }

    /**
     * A domain and a canonical mount by raw insert, the shape
     * `VersionRoutingTest` uses and for the same reason: §17 puts domain
     * management in Phase 18 and a factory here would invent a write side.
     */
    private function mountOn(string $host, string $kind, string $mode): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => $kind,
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
            'mode' => $mode,
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }
}
