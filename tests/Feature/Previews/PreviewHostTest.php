<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Previews;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Previews\PreviewHosts;
use App\Previews\PreviewRequest;
use App\Previews\PreviewVersions;
use App\Serving\Resolver;
use App\Serving\RoutingSnapshot;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.20.1's host, provisioned rather than assumed.
 *
 * 🛑 **This file exists because the containment tests passed while the
 * feature did not work.** `PreviewContainmentTest` asserts that a preview
 * version is absent from a documentation host and present on the preview
 * host, and it is right about both — but it builds the `domains` row by hand
 * in `setUp()`. Nothing in `app/` did, so every preview opened by the real
 * delivery path was a version no hostname resolved to:
 * `RoutingSnapshotLoader::load()` returns §8.9.3's hard 404 when no row
 * answers for a name.
 *
 * That is §18.23's shape — a fixture that supplies the thing under test —
 * and the generalisable rule is that **a containment test cannot witness a
 * provisioning bug**, because containment is about what must be absent and
 * the fixture provides what must be present. So every assertion below starts
 * from `PreviewVersions::openOrUpdate()` and never writes a domain.
 */
final class PreviewHostTest extends TestCase
{
    use DatabaseTransactions;

    private const string HEAD_SHA = 'f00dcafef00dcafef00dcafef00dcafef00dcafe';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $base;

    private Repository $repository;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = $this->organisation('Preview Host Co');
        $this->context->for($this->organisation->id);

        $this->repository = $this->repository($this->organisation, 'platform');
        $this->project = $this->project($this->organisation, 'docs-'.bin2hex(random_bytes(3)));
        $this->base = $this->baseVersion($this->organisation, $this->project, $this->repository);
    }

    /**
     * 🛑 The headline. Without the provisioning this returns an empty
     * snapshot and the URL §8.20.5 posts is a 404.
     */
    public function test_an_opened_preview_is_servable_on_its_own_host(): void
    {
        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);

        $host = PreviewHosts::hostFor($this->project->slug, $outcome->version->slug);

        self::assertIsString($host);
        self::assertSame('pr-41', $outcome->version->slug);
        self::assertStringEndsWith('.'.PreviewHosts::apex(), $host);

        $snapshot = app(RoutingSnapshotLoader::class)->load($host);

        self::assertTrue($snapshot->servable, 'the preview host must resolve');
        self::assertContains('pr-41', $this->versionSlugsIn($snapshot));
    }

    /**
     * 🛑 And only the preview. `RoutingSnapshotLoader` filters previews out
     * of documentation hosts; nothing filters documentation out of a preview
     * host, so without `version_scope` the pull request's domain would also
     * serve the project's production version.
     */
    public function test_the_preview_host_serves_only_the_preview_version(): void
    {
        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);

        $host = (string) PreviewHosts::hostFor($this->project->slug, $outcome->version->slug);
        $snapshot = app(RoutingSnapshotLoader::class)->load($host);

        self::assertCount(1, $snapshot->mounts);

        $mount = $snapshot->mounts[0];

        self::assertSame(['pr-41'], $mount->versionScope);
        self::assertTrue($mount->exposes('pr-41'));
        self::assertFalse($mount->exposes('latest'), 'the production version must not serve here');
    }

    /**
     * 🛑 RM-530 (§8.20.1): a `single_version` project's preview host serves
     * the preview. `single_version` took the project's default, which the
     * scope excludes, so the reviewer read production under a "preview ready"
     * check and the pull request's own version had no address at all.
     */
    public function test_a_single_version_preview_host_serves_the_preview(): void
    {
        $this->project->forceFill(['versioning_scheme' => 'single_version', 'default_version_id' => $this->base->id])->save();
        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);
        self::assertInstanceOf(ProjectVersion::class, $outcome->version);
        $manifest = Uuid::v7();
        DB::table('project_version_manifests')->insert([
            'id' => $manifest,
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $outcome->version->id,
            'revision' => 1,
            'mounts_json' => json_encode([]),
            'created_at' => now(),
        ]);
        $outcome->version->forceFill(['published' => true, 'published_manifest_id' => $manifest])->save();

        $host = (string) PreviewHosts::hostFor($this->project->slug, $outcome->version->slug);
        $snapshot = app(RoutingSnapshotLoader::class)->load($host);
        $route = app(Resolver::class)->resolveRoute($snapshot, '/');

        $served = $route->version;
        self::assertNotNull($served, 'the preview host resolved no version');
        self::assertSame($outcome->version->id, $served->id, '🛑 the preview host served another version');
        self::assertNotSame($this->base->id, $served->id);
    }

    /**
     * 🛑 `serve`, so `is_indexable` is false by derivation rather than by a
     * separate check somebody has to remember, and so the project's real
     * canonical mount is not displaced.
     */
    public function test_the_preview_mount_is_never_canonical_and_never_indexable(): void
    {
        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);

        $host = (string) PreviewHosts::hostFor($this->project->slug, $outcome->version->slug);

        /** @var Domain $domain */
        $domain = Domain::query()->where('host', $host)->firstOrFail();

        self::assertSame('preview', $domain->kind);

        /*
         * 🛑 Proven, not pending. §8.10.5's unique index is carried by
         * `claimed_host`, which is NULL while a row is unproven — so a
         * pending preview row would be servable and invisible to the index
         * at the same time, and two organisations sharing a project slug
         * would both hold one hostname.
         */
        self::assertNotNull($domain->verified_at);
        self::assertSame('parent_claim', $domain->verification_method);

        /** @var DomainMount $mount */
        $mount = DomainMount::query()->where('domain_id', $domain->id)->firstOrFail();

        self::assertSame('serve', $mount->mode);
        self::assertSame('inherit', $mount->mount_exposure);
        self::assertFalse((bool) $mount->is_indexable);
    }

    /**
     * 🛑 §8.20.4's expiry is about reachability, and the hostname is how a
     * preview is reached. Released with the closure, not seven days later.
     */
    public function test_closing_a_preview_releases_its_host(): void
    {
        $previews = new PreviewVersions;
        $outcome = $previews->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);

        $host = (string) PreviewHosts::hostFor($this->project->slug, $outcome->version->slug);

        self::assertTrue(app(RoutingSnapshotLoader::class)->load($host)->servable);

        $previews->close($outcome->preview);

        $snapshot = app(RoutingSnapshotLoader::class)->load($host);

        self::assertFalse($snapshot->servable, 'a closed preview must not resolve anywhere');
        self::assertSame([], $snapshot->mounts);
        self::assertSame(0, Domain::query()->where('host', $host)->count());
    }

    /**
     * A reopen claims the hostname again rather than assuming it survived.
     */
    public function test_a_reopened_pull_request_reclaims_its_host(): void
    {
        $previews = new PreviewVersions;
        $opened = $previews->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $opened->version);

        $host = (string) PreviewHosts::hostFor($this->project->slug, $opened->version->slug);

        $previews->close($opened->preview);

        self::assertFalse(app(RoutingSnapshotLoader::class)->load($host)->servable);

        $previews->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertTrue(
            app(RoutingSnapshotLoader::class)->load($host)->servable,
            'reopening a pull request must restore its preview host',
        );
    }

    /**
     * 🛑 The cross-tenant case, and the reason the slug decision asks about
     * hostnames at all.
     *
     * `UNIQUE (organisation_id, slug)` lets two organisations each own a
     * project called `docs`. Under one preview apex their pull request 41s
     * both want `docs--pr-41`, and only one may have it. The second takes
     * the qualified slug — the same fallback `freeSlug()` already used for a
     * slug collision inside one project — so both previews resolve, on
     * distinct hostnames, and neither serves the other's bytes.
     */
    public function test_a_second_organisation_gets_a_distinct_preview_host(): void
    {
        $slug = 'shared-'.bin2hex(random_bytes(3));

        $this->context->for($this->organisation->id);
        $first = $this->project($this->organisation, $slug);
        $firstBase = $this->baseVersion($this->organisation, $first, $this->repository);

        $firstOutcome = (new PreviewVersions)->openOrUpdate($first, $this->request(), $firstBase);

        $other = $this->organisation('Rival Co');
        $this->context->for($other->id);

        $otherRepository = $this->repository($other, 'platform');
        $second = $this->project($other, $slug);
        $secondBase = $this->baseVersion($other, $second, $otherRepository);

        $secondOutcome = (new PreviewVersions)->openOrUpdate(
            $second,
            $this->request($otherRepository),
            $secondBase,
        );

        self::assertInstanceOf(ProjectVersion::class, $firstOutcome->version);
        self::assertInstanceOf(ProjectVersion::class, $secondOutcome->version);

        self::assertSame('pr-41', $firstOutcome->version->slug, 'first come, first served');
        self::assertNotSame(
            'pr-41',
            $secondOutcome->version->slug,
            'the second organisation must not be given a hostname the first owns',
        );

        $firstHost = (string) PreviewHosts::hostFor($slug, $firstOutcome->version->slug);
        $secondHost = (string) PreviewHosts::hostFor($slug, $secondOutcome->version->slug);

        self::assertNotSame($firstHost, $secondHost);

        $this->context->spanAllOrganisations();

        self::assertSame(1, Domain::query()->where('host', $firstHost)->count());
        self::assertSame(1, Domain::query()->where('host', $secondHost)->count());
    }

    /**
     * The URL §8.20.5 posts: the host, then §10.5's version path.
     *
     * 🛑 Both schemes asserted, because the language segment is the part a
     * reviewer notices only when it is wrong. `multi_version` is the column
     * default and serves at `/pr-41/`; under `lang_and_version` the same
     * version serves at `/en/pr-41/`, and a link built for the wrong one is
     * a 404 in a pull-request comment.
     */
    public function test_the_preview_url_carries_the_version_path(): void
    {
        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);

        $url = PreviewHosts::urlFor($this->project, $outcome->version);

        self::assertIsString($url);
        self::assertStringStartsWith('https://'.$this->project->slug.'--pr-41.', $url);
        self::assertStringEndsWith('/pr-41/', $url);
        self::assertStringNotContainsString('/en/', $url, 'multi_version has no language segment');

        $this->project->forceFill(['versioning_scheme' => 'lang_and_version'])->save();

        self::assertStringEndsWith(
            '/en/pr-41/',
            (string) PreviewHosts::urlFor($this->project, $outcome->version),
        );

        $this->project->forceFill(['versioning_scheme' => 'single_version'])->save();

        self::assertStringEndsWith(
            '.'.PreviewHosts::apex().'/',
            (string) PreviewHosts::urlFor($this->project, $outcome->version),
            'a single-version project serves its preview at the host root',
        );
    }

    /**
     * No preview apex configured is a state, not a failure: the installation
     * simply has no preview hosting, and §8.20.5 posts a status check with
     * no link rather than a link to nowhere.
     */
    public function test_an_unconfigured_apex_yields_no_host_and_no_claim(): void
    {
        config(['docup.origins.preview' => null]);

        self::assertNull(PreviewHosts::apex());
        self::assertNull(PreviewHosts::hostFor('docs', 'pr-41'));

        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);
        self::assertNull(PreviewHosts::urlFor($this->project, $outcome->version));
        self::assertSame(0, Domain::query()->where('kind', 'preview')->count());
    }

    /** @return list<string> */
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

    private function request(?Repository $repository = null): PreviewRequest
    {
        return new PreviewRequest(
            repositoryId: ($repository ?? $this->repository)->id,
            provider: 'github',
            repositoryFullName: 'docup/platform',
            number: 41,
            headRef: 'feature/login',
            headSha: self::HEAD_SHA,
            fromFork: false,
            baseRef: 'main',
        );
    }

    private function organisation(string $name): Organisation
    {
        return Organisation::query()->create([
            'name' => $name,
            'slug' => 'org-'.bin2hex(random_bytes(4)),
        ]);
    }

    private function project(Organisation $organisation, string $slug): Project
    {
        $project = new Project;
        $project->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'slug' => $slug,
            'name' => 'Docs',
            'visibility' => 'public',
        ])->save();

        return $project;
    }

    private function repository(Organisation $organisation, string $name): Repository
    {
        $repository = new Repository;
        $repository->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'provider' => 'github',
            'provider_host' => 'github.com',
            'clone_url' => "https://github.com/docup/{$name}.git",
            'normalised_url' => 'https://github.com/docup/'.$name.'-'.bin2hex(random_bytes(3)),
            'default_branch' => 'main',
            'provider_repo_id' => (string) random_int(1000, PHP_INT_MAX),
        ])->save();

        return $repository;
    }

    /**
     * A base version with one mount, fed by the repository the pull request
     * is against — so the preview has an affected mount to re-pin.
     */
    private function baseVersion(Organisation $organisation, Project $project, Repository $repository): ProjectVersion
    {
        $components = new Components;

        $component = $components->register(
            organisationId: $organisation->id,
            key: 'api-'.bin2hex(random_bytes(4)),
            name: 'API',
            minAccess: AccessLevel::Public,
        );

        /*
         * A distinct path per component: `component_sources_unique` covers
         * (component, repository, path), and two base versions in one
         * organisation fed by one repository would otherwise collide.
         */
        $components->attachSource($component, $repository, 'docs/'.bin2hex(random_bytes(4)));

        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'language' => 'en',
            'kind' => 'channel',
            'active' => true,
            'listed' => true,
            'published' => true,
            'visibility' => AccessLevel::Public->value,
        ])->save();

        $project->forceFill(['default_version_id' => $version->id])->save();

        (new Mounts)->attach($version, $component, mountPath: 'api', isPrimary: true);

        return $version;
    }
}
