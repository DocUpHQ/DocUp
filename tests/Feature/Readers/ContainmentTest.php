<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Readers\Containment;
use App\Support\Uuid;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\Support\SeedsKnowledge;
use Tests\TestCase;

/**
 * 🛑 §8.12.22's private-asset containment self-test, by its parts: the probe
 * it plans, the derived surfaces it adds, and the verdict it keeps.
 *
 * `ReaderEndpointTest` drives the self-test endpoint and the command. This file
 * pins what those leave loose. A wrong probe URL earns a 404, which the
 * self-test records as a pass. So each part is asserted exactly: the host
 * and path, every probe in order, and every field of the verdict.
 */
final class ContainmentTest extends TestCase
{
    use DatabaseTransactions;
    use SeedsKnowledge;

    private OrganisationContext $context;

    private string $host;

    private string $domainId;

    private ProjectVersion $version;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Storage::fake('local');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-containment-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'cont-'.bin2hex(random_bytes(3));
        $organisation = Organisation::query()->create(['name' => 'Containment Co', 'slug' => $slug]);
        $this->context->for($organisation->id);

        /*
         * The oldest project, because plan() takes the first private one by
         * creation and this one must be it whatever else the database holds.
         */
        $project = Project::query()->create(['slug' => $slug, 'name' => 'Containment', 'visibility' => 'public']);
        $project->forceFill(['created_at' => '2001-01-01 00:00:00'])->save();

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'fr',
            'visibility' => 'members',
        ])->save();
        $project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->host = $slug.'.'.(is_string(config('docup.origins.docs')) ? config('docup.origins.docs') : 'docup-docs.test');
        $this->domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $this->domainId,
            'organisation_id' => $organisation->id,
            'host' => $this->host,
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'domain_id' => $this->domainId,
            'project_id' => $project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(Publisher::class)->publishUpload($this->version, (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>private</body></html>\n")
            ->toTarGz($this->fixtures.'/tree.tar.gz'));

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();
        Carbon::setTestNow();

        foreach ((array) glob($this->fixtures.'/*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->fixtures);

        parent::tearDown();
    }

    /**
     * The probe is the private version's own URL, in its own language, with its derived surfaces.
     *
     * The project here is public and only its version is not, so its other
     * versions may be listed: `/_/composition` is not probed (RM-254).
     */
    public function test_the_plan_is_the_private_versions_own_url_and_its_derived_surfaces(): void
    {
        $containment = app(Containment::class);
        $probes = $containment->derivedProbes($this->manifestId());

        $this->assertNotSame([], $probes, 'a published build has derived surfaces to probe');
        $this->assertSame(['host' => $this->host, 'path' => '/fr/v1/', 'probes' => [...$probes, '/_/md/fr/v1/']], $containment->plan());
    }

    /**
     * 🛑 §8.24.16: the private page's Markdown is probed, and refused with no
     * credentials as the page itself is.
     *
     * A probe of an empty table would pass whatever the guard did, so the
     * page is given Markdown first, and the case ends by showing the decision
     * is all that stands between the probe and a 200: once the version is
     * public, the same request serves the text. With the guard removed, the
     * self-test's "fails on any 200" would therefore fail.
     */
    public function test_the_private_pages_markdown_is_probed_and_refused_as_the_page_is(): void
    {
        $this->seedKnowledge($this->version, 'index.html', "# Private\n\nMembers only.");

        $this->assertContains('/_/md/fr/v1/', app(Containment::class)->plan()['probes'] ?? []);

        $markdown = $this->getExactly('https://'.$this->host.'/_/md/fr/v1/');
        $page = $this->getExactly('https://'.$this->host.'/fr/v1/');

        $this->assertNotSame(200, $markdown->getStatusCode());
        $this->assertSame($page->getStatusCode(), $markdown->getStatusCode(), 'refused as the page is');
        $this->assertStringNotContainsString('Members only', (string) $markdown->getContent());

        $this->context->spanAllOrganisations();
        ProjectVersion::query()->whereKey($this->version->id)->update(['visibility' => 'public']);
        DB::table('projects')->where('id', $this->version->project_id)->increment('authz_epoch');
        $this->context->forget();
        Cache::flush();

        $served = $this->getExactly('https://'.$this->host.'/_/md/fr/v1/');

        $this->assertSame(200, $served->getStatusCode(), 'the guard was the only thing refusing it');
        $this->assertSame("# Private\n\nMembers only.", $served->getContent());
    }

    /**
     * A GET with its path exactly as written: the test client's own `get()`
     * drops a trailing slash, and `/fr/v1` is a slash redirect, not the page.
     *
     * @return TestResponse<Response>
     */
    private function getExactly(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
    }

    /**
     * 🛑 RM-407: the address the resolver serves, whatever the project's scheme.
     * Under the other two schemes nothing is ever served at `/fr/v1/`, so a
     * probe of it passed whatever the edge did.
     */
    #[DataProvider('schemes')]
    public function test_the_plan_names_an_address_that_is_served(string $scheme, ?string $override, string $expected): void
    {
        DB::table('projects')->where('id', $this->version->project_id)->update(['versioning_scheme' => $scheme]);
        DB::table('domain_mounts')->where('domain_id', $this->domainId)->update(['versioning_scheme_override' => $override]);

        $plan = app(Containment::class)->plan();

        $this->assertSame($expected, $plan['path'] ?? null);
        // §8.24.16: the page's Markdown at the same address, for the same reason.
        $this->assertContains('/_/md'.$expected, $plan['probes']);
        $this->seedKnowledge($this->version, 'index.html', '# Probed');

        // And served: opened to the public, the same address is a page.
        DB::table('project_versions')->where('id', $this->version->id)->update(['visibility' => 'public', 'published' => true]);
        DB::table('projects')->where('id', $this->version->project_id)->increment('routing_epoch');
        DB::table('projects')->where('id', $this->version->project_id)->increment('authz_epoch');

        // Through the kernel: the test client drops a path's last slash.
        $answer = $this->app->handle(Request::create('http://'.$this->host.$expected));
        $this->assertSame((int) AbuseCorpus::expect('cache_deception-006'), $answer->getStatusCode());
        $this->assertSame('# Probed', $this->getExactly('https://'.$this->host.'/_/md'.$expected)->getContent());
    }

    /** @return iterable<string, array{string, string|null, string}> */
    public static function schemes(): iterable
    {
        yield 'language, then version' => ['lang_and_version', null, '/fr/v1/'];
        yield 'version alone' => ['multi_version', null, '/v1/'];
        yield 'neither' => ['single_version', null, '/'];
        yield 'the mount has its own scheme' => ['single_version', 'multi_version', '/v1/'];
        yield 'and the project another' => ['lang_and_version', 'single_version', '/'];
    }

    /**
     * RM-407: with no version in its address, a project serves its default one
     * only. A private version beside a public default has no address to probe,
     * and `/` answering 200 would be the default's own page.
     */
    public function test_a_private_version_with_no_address_is_not_probed(): void
    {
        // The premise: before the change this version is the plan (RM-765, B62-4).
        $before = app(Containment::class)->plan();
        $this->assertNotNull($before, 'the premise: a private version is planned');
        $this->assertSame($this->host, $before['host']);

        DB::table('projects')->where('id', $this->version->project_id)
            ->update(['versioning_scheme' => 'single_version', 'default_version_id' => null]);

        $after = app(Containment::class)->plan();
        $this->assertNotSame($this->host, $after === null ? null : $after['host']);
    }

    /**
     * RM-335, seen on zeus: a public project whose private version is NOT
     * the default. `/_/x/` has no version in its URL and answers from the
     * default, so its 200 there is the public map and no leak; the plan
     * leaves the version-less surfaces out and keeps the build's own.
     */
    public function test_a_private_version_that_is_not_the_default_skips_the_versionless_map(): void
    {
        $containment = app(Containment::class);
        $all = $containment->derivedProbes($this->manifestId());
        $own = $containment->derivedProbes($this->manifestId(), versionless: false);

        $this->assertContains(true, array_map(static fn (string $p): bool => str_starts_with($p, '/_/x/'), $all), 'the fixture has a map to leave out');
        $this->assertSame([], array_values(array_filter($own, static fn (string $p): bool => str_starts_with($p, '/_/x/'))));
        $this->assertSame(array_values(array_filter($all, static fn (string $p): bool => ! str_starts_with($p, '/_/x/'))), $own);

        DB::table('projects')->where('id', $this->version->project_id)->update(['default_version_id' => null]);

        $this->assertSame([...$own, '/_/md/fr/v1/'], $containment->plan()['probes'] ?? null);
    }

    /**
     * 🛑 RM-254: a private project alone on its host has its composition
     * probed too, because an anonymous reader may read nothing there and a
     * 200 would be a leak, and so are its generated files (RM-390). Each
     * refuses, so the probe would pass.
     */
    public function test_a_private_project_alone_on_its_host_has_its_composition_probed(): void
    {
        $this->privateProject();

        $plan = app(Containment::class)->plan();

        $this->assertNotNull($plan);
        $this->assertSame([
            ...app(Containment::class)->derivedProbes($this->manifestId()),
            '/_/md/fr/v1/',
            '/_/composition',
            '/.well-known/tdmrep.json',
            '/robots.txt',
            '/sitemap.xml',
            '/llms.txt',
            '/llms-full.txt',
        ], $plan['probes']);

        foreach (array_slice($plan['probes'], -6) as $path) {
            $this->assertNotSame(200, $this->get('http://'.$this->host.$path)->getStatusCode(), $path);
        }
    }

    /**
     * RM-390: a public project's generated files are right to answer, so a
     * private version inside one does not put them in the plan, where a
     * correct 200 would fail the self-test.
     */
    public function test_a_private_version_in_a_public_project_does_not_probe_the_generated_files(): void
    {
        $this->assertSame([], array_filter(
            app(Containment::class)->plan()['probes'] ?? [],
            static fn (string $path): bool => str_ends_with($path, '.txt') || in_array($path, ['/sitemap.xml', '/.well-known/tdmrep.json'], true),
        ));
    }

    /**
     * A private project sharing its host is not probed at `/_/composition`:
     * the other mount's versions may be listed, and a 200 for them is right.
     */
    public function test_a_shared_host_does_not_probe_the_composition(): void
    {
        $this->privateProject();

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->version->getRawOriginal('organisation_id'),
            'domain_id' => $this->domainId,
            'project_id' => $this->version->getRawOriginal('project_id'),
            'path_prefix' => 'mirror',
            'mode' => 'serve',
            'mount_exposure' => 'inherit',
            'position' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $plan = app(Containment::class)->plan();

        $this->assertNotNull($plan);
        $this->assertNotContains('/_/composition', $plan['probes']);
    }

    /**
     * A host the edge would not serve is not probed: a 404 from it proves
     * nothing. With no other address, the private version is `unprobeable`,
     * never "nothing private" (RM-492).
     */
    public function test_a_host_the_edge_would_not_serve_is_not_probed(): void
    {
        $this->domain(kind: 'custom', state: 'active', verified: true);
        $plan = app(Containment::class)->plan();
        $this->assertNotNull($plan, 'a custom domain with its proof is served');
        $this->assertSame($this->host, $plan['host']);

        $this->domain(kind: 'custom', state: 'active', verified: false);
        $this->assertNull(app(Containment::class)->plan(), 'a custom domain without its proof');
        $this->assertSame('unprobeable', app(Containment::class)->state());

        $this->domain(kind: 'default_subdomain', state: 'suspended', verified: true);
        $this->assertNull(app(Containment::class)->plan(), 'a suspended domain');
    }

    /**
     * 🛑 RM-492: an unproven address does not hide one that is served. The
     * walk goes past it to the project's next mount.
     */
    public function test_an_unproven_address_does_not_hide_a_served_one(): void
    {
        $this->domain(kind: 'custom', state: 'pending', verified: false);

        $served = Uuid::v7();
        $organisationId = DB::table('domains')->where('id', $this->domainId)->value('organisation_id');
        $projectId = DB::table('project_versions')->where('id', $this->version->id)->value('project_id');
        DB::table('domains')->insert([
            'id' => $served, 'organisation_id' => $organisationId, 'host' => 'served.'.$this->host,
            'kind' => 'default_subdomain', 'state' => 'active', 'verified_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $organisationId, 'domain_id' => $served,
            'project_id' => $projectId, 'path_prefix' => '', 'mode' => 'serve',
            'mount_exposure' => 'inherit', 'position' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $plan = app(Containment::class)->plan();
        $this->assertNotNull($plan);
        $this->assertSame('served.'.$this->host, $plan['host']);
    }

    /**
     * 🛑 RM-492: a version nobody is served is never the probe: inactive,
     * on a redirect mount, or outside the mount's version scope.
     */
    public function test_a_version_nobody_is_served_is_never_chosen(): void
    {
        $this->assertNotNull(app(Containment::class)->plan(), 'the control');

        DB::table('project_versions')->where('id', $this->version->id)->update(['active' => false]);
        $this->assertNull(app(Containment::class)->plan(), 'an inactive version');
        DB::table('project_versions')->where('id', $this->version->id)->update(['active' => true]);

        DB::table('domain_mounts')->where('domain_id', $this->domainId)->update(['mode' => 'redirect']);
        $this->assertNull(app(Containment::class)->plan(), 'a redirect mount');
        DB::table('domain_mounts')->where('domain_id', $this->domainId)->update(['mode' => 'canonical']);

        DB::table('domain_mounts')->where('domain_id', $this->domainId)->update(['version_scope' => json_encode(['v2'])]);
        $this->assertNull(app(Containment::class)->plan(), 'a version outside the scope');
        $this->assertSame('unprobeable', app(Containment::class)->state());
    }

    /**
     * 🛑 One probe of the cross-reference map, one of an inventory, and one of
     * the primary build's provenance: the first of each, from the entries
     * the router would accept.
     *
     * The keys are written in the order MySQL's JSON type keeps an object's
     * keys (by length, then by bytes), so "first" means the same here as in
     * the stored manifest.
     */
    public function test_the_derived_probes_take_the_first_eligible_entry_of_each_kind(): void
    {
        $primary = Uuid::toText(Uuid::v7());
        $notPrimary = Uuid::toText(Uuid::v7());
        $laterPrimary = Uuid::toText(Uuid::v7());

        DB::table('project_version_manifests')->where('id', $this->manifestId())->update([
            'xref_json' => json_encode(['components' => [
                'X' => ['mount_path' => 'x', 'build_id' => null, 'objects_inv' => true],
                'api' => ['mount_path' => 'api', 'build_id' => null, 'objects_inv' => false],
                'doc' => ['mount_path' => 'doc', 'build_id' => null, 'objects_inv' => true],
                'guide' => ['mount_path' => 'guide', 'build_id' => null, 'objects_inv' => true],
            ]]),
            'mounts_json' => json_encode(['mounts' => [
                ['mount_path' => 'api', 'build_id' => $notPrimary, 'is_primary' => false, 'min_access' => 'public'],
                ['mount_path' => '', 'build_id' => strtoupper($primary), 'is_primary' => true, 'min_access' => 'public'],
                ['mount_path' => 'later', 'build_id' => $laterPrimary, 'is_primary' => true, 'min_access' => 'public'],
            ]]),
        ]);
        Cache::flush();

        $this->assertSame(
            ['/_/x/api/_xref.json', '/_/x/doc/objects.inv', '/_/provenance/'.$primary],
            app(Containment::class)->derivedProbes($this->manifestId()),
        );
    }

    /** A verdict reads back exactly as it was recorded. */
    public function test_a_recorded_verdict_reads_back_whole(): void
    {
        Carbon::setTestNow('2026-12-12 10:00:00');
        $containment = app(Containment::class);

        $this->assertNull($containment->verdict(), 'nothing recorded yet');

        $containment->record(false, 200, 'a known-private asset served 200', $this->host);

        $this->assertSame([
            'passed' => false,
            'status' => 200,
            'summary' => 'a known-private asset served 200',
            'host' => $this->host,
            'at' => '2026-12-12T10:00:00+00:00',
        ], $containment->verdict());
        $this->assertSame('failed', $containment->state());
    }

    /**
     * A verdict file is read defensively. It is a file on a disk an operator
     * can edit, and the health endpoint must not fail on one. A field of the
     * wrong type reads as its empty value, and a missing `passed` as no
     * verdict.
     */
    public function test_a_verdict_of_the_wrong_shape_reads_as_its_empty_values_or_as_none(): void
    {
        $this->verdictFile(['passed' => 1, 'status' => '404', 'summary' => 7, 'host' => 5, 'at' => 3]);
        $this->assertSame(
            ['passed' => true, 'status' => 404, 'summary' => '', 'host' => null, 'at' => ''],
            app(Containment::class)->verdict(),
        );

        $this->verdictFile(['passed' => true, 'status' => 'a teapot']);
        $this->assertSame(
            ['passed' => true, 'status' => 0, 'summary' => '', 'host' => null, 'at' => ''],
            app(Containment::class)->verdict(),
        );

        foreach (['true', '{"status": 200}', '{"passed": tru'] as $raw) {
            Storage::disk('local')->put('containment-self-test.json', $raw);
            $this->assertNull(app(Containment::class)->verdict(), $raw);
        }
    }

    /** The verdict is read to a fixed depth, so a hostile file cannot make the read expensive. */
    public function test_a_verdict_is_read_to_a_depth_of_eight_and_no_further(): void
    {
        $this->verdictFile(['passed' => true, 'n' => self::nested(6)]);
        $this->assertTrue(app(Containment::class)->verdict()['passed'] ?? false, 'seven levels are read');

        $this->verdictFile(['passed' => true, 'n' => self::nested(7)]);
        $this->assertNull(app(Containment::class)->verdict(), 'eight are not');
    }

    /**
     * A disk that refuses the write does not fail the probe that found the
     * answer: the failure is counted, and the verdict stays unrecorded.
     */
    public function test_a_verdict_the_disk_refuses_is_counted_and_not_thrown(): void
    {
        $disk = \Mockery::mock(Filesystem::class);
        $disk->shouldReceive('put')->once()->andThrow(new \RuntimeException('disk full'));
        Storage::set('local', $disk);

        $before = SwallowedErrors::count(SwallowSite::ContainmentVerdict);

        app(Containment::class)->record(true, 404, 'refused', $this->host);

        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::ContainmentVerdict));
    }

    private function manifestId(): string
    {
        /* Read past the tenancy scope, as plan() does: setUp released its context. */
        $id = DB::table('project_versions')->where('id', $this->version->getRawOriginal('id'))->value('published_manifest_id');
        $this->assertIsString($id);

        return $id;
    }

    /** The fixture's project made private as a whole, not only its version. */
    private function privateProject(): void
    {
        DB::table('projects')
            ->where('id', $this->version->getRawOriginal('project_id'))
            ->update(['visibility' => 'members']);
        Cache::flush();
    }

    private function domain(string $kind, string $state, bool $verified): void
    {
        DB::table('domains')->where('id', $this->domainId)->update([
            'kind' => $kind,
            'state' => $state,
            'verified_at' => $verified ? now() : null,
        ]);
    }

    /** @param  array<string, mixed>  $verdict */
    private function verdictFile(array $verdict): void
    {
        Storage::disk('local')->put('containment-self-test.json', (string) json_encode($verdict));
    }

    /** `$levels` objects, one inside the next, around a scalar. */
    private static function nested(int $levels): mixed
    {
        $value = true;

        for ($i = 0; $i < $levels; $i++) {
            $value = ['n' => $value];
        }

        return $value;
    }
}
