<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Access\ReaderGate;
use App\Artifacts\ArtifactStore;
use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Models\Build;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Readers\Containment;
use App\Readers\Grants\Grant;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Serving\DocumentationPolicy;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 The reader surfaces that answered a private project with no decision
 * (S1-11, S1-12, L-10).
 *
 * §8.12.14 allows no path that bypasses an authorisation decision, and
 * §8.12.21 asks every derived surface to be generated from the authorised view.
 * The independent review of 10 December 2026 found three that were not:
 *
 * - `/_/x/{component}/objects.inv` and `_xref.json` (S1-11) served a private
 *   project's Sphinx inventory and its whole cross-reference map, build
 *   identifiers included, to anyone who knew a component key;
 * - `/_/provenance/{build}` (S1-12) checked only that the host mounted the
 *   project, so a build identifier from that map opened the source
 *   repository, commit and builder of a private project;
 * - the mount-root `sitemap.xml`, `llms.txt` and `llms-full.txt` (L-10) handed
 *   off the build's own copy with no decision, ahead of the document path.
 *
 * Every refusal here is compared with **the page's own refusal**, not with a
 * status written into the test. The requirement is that these paths answer as
 * the version's pages do, and a fixed number would go on passing if the
 * document path's answer changed under it.
 *
 * Each class of leak has a member control beside it, for the reason §8.12.22's
 * negative control gives: a refusal that a member also receives proves the
 * endpoint is broken, not contained.
 */
final class DerivedSurfaceContainmentTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $host;

    /** @var string raw 16 bytes */
    private string $domainId;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-derived-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'guarded-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Guarded Co',
            'slug' => 'guarded-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Guarded',
            'visibility' => AccessLevel::Members->value,
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Members->value,
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->giveTheProjectADefaultSubdomain();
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

    // ------------------------------------------------ S1-11: /_/x/{component}/

    /**
     * 🛑 S1-11: a private project's inventory is refused to an anonymous
     * reader, exactly as its pages are.
     */
    public function test_a_private_projects_inventory_is_refused_as_its_pages_are(): void
    {
        $this->publish();

        $page = $this->read('/en/v1/');
        $this->assertNotSame(200, $page->getStatusCode(), 'the fixture must be private for this to prove anything');

        $inventory = $this->read('/_/x/'.$this->project->slug.'/objects.inv');

        $this->assertNotSame(
            200,
            $inventory->getStatusCode(),
            '🛑 S1-11: a private project\'s objects.inv was served with no credentials',
        );
        $this->assertSame((string) $inventory->getStatusCode(), AbuseCorpus::expect('reader-009'));
        $this->assertSame($page->getStatusCode(), $inventory->getStatusCode());
        $this->assertSame(
            $page->headers->get(ReaderGate::DECISION_HEADER),
            $inventory->headers->get(ReaderGate::DECISION_HEADER),
            'the inventory must be refused by the same decision as the page',
        );
        $this->assertNull($inventory->headers->get('X-Accel-Redirect'), 'no handoff of the inventory');
        $this->assertSame('', $inventory->getContent());
    }

    /**
     * 🛑 S1-11: the map named every component and its build identifier, and
     * the build identifier is what opened `/_/provenance/` (S1-12).
     */
    public function test_a_private_projects_cross_reference_map_is_refused_as_its_pages_are(): void
    {
        $build = $this->publish();

        $page = $this->read('/en/v1/');
        $map = $this->read('/_/x/'.$this->project->slug.'/_xref.json');

        $this->assertSame($page->getStatusCode(), $map->getStatusCode());
        $this->assertNotSame(200, $map->getStatusCode(), '🛑 S1-11: the map was served with no credentials');
        $this->assertStringNotContainsString(
            (string) $build->uuid,
            (string) $map->getContent(),
            '🛑 S1-11: the refusal must not carry the build identifier',
        );
    }

    /**
     * 🛑 And the 302 that says where a component lives, which is itself a fact
     * about a private project.
     */
    public function test_a_private_projects_component_is_not_located_for_an_anonymous_reader(): void
    {
        $this->publish();

        $page = $this->read('/en/v1/');
        $redirect = $this->read('/_/x/'.$this->project->slug.'/index.html');

        $this->assertSame($page->getStatusCode(), $redirect->getStatusCode());
        $this->assertNull($redirect->headers->get('Location'));
    }

    /**
     * 🛑 An unknown component answers as a known one does. Otherwise a 404
     * beside a refusal enumerates a private project's component keys one guess
     * at a time.
     */
    public function test_an_unknown_component_is_refused_as_a_known_one_is(): void
    {
        $this->publish();

        $known = $this->read('/_/x/'.$this->project->slug.'/objects.inv');
        $unknown = $this->read('/_/x/no-such-component/objects.inv');

        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame(
            $known->headers->get(ReaderGate::DECISION_HEADER),
            $unknown->headers->get(ReaderGate::DECISION_HEADER),
        );
    }

    /**
     * 🛑 The member control. Without it every assertion above passes on an
     * endpoint that refuses everybody.
     */
    public function test_a_member_reads_the_inventory_the_map_and_the_redirect(): void
    {
        $build = $this->publish();
        $member = $this->asMember();

        $this->read('/_/x/'.$this->project->slug.'/objects.inv', $member)->assertOk();

        $map = $this->read('/_/x/'.$this->project->slug.'/_xref.json', $member);
        $map->assertOk();

        /** @var array{components: array<string, array{build_id: string|null}>} $payload */
        $payload = $map->json();
        $this->assertSame((string) $build->uuid, $payload['components'][$this->project->slug]['build_id']);

        $redirect = $this->read('/_/x/'.$this->project->slug.'/index.html', $member);
        $redirect->assertStatus(302);
        $this->assertSame('/en/v1/index.html', $redirect->headers->get('Location'));
    }

    // -------------------------------------------- S1-12: /_/provenance/{build}

    /**
     * 🛑 S1-12: a private project's provenance is refused to an anonymous
     * reader, exactly as its pages are.
     */
    public function test_a_private_projects_provenance_is_refused_as_its_pages_are(): void
    {
        $build = $this->publish();

        $page = $this->read('/en/v1/');
        $provenance = $this->read('/_/provenance/'.$build->uuid);

        $this->assertNotSame(
            200,
            $provenance->getStatusCode(),
            '🛑 S1-12: a private project\'s provenance was served with no credentials',
        );
        $this->assertSame((string) $provenance->getStatusCode(), AbuseCorpus::expect('reader-010'));
        $this->assertSame($page->getStatusCode(), $provenance->getStatusCode());
        $this->assertSame(
            $page->headers->get(ReaderGate::DECISION_HEADER),
            $provenance->headers->get(ReaderGate::DECISION_HEADER),
        );
        /*
         * Strings the fixture's document really holds, so a refusal that
         * echoed it would fail; it never contained `sha256` (RM-767, B64-5).
         */
        $this->assertStringNotContainsString('private-docs', (string) $provenance->getContent());
        $this->assertStringNotContainsString(str_repeat('c', 40), (string) $provenance->getContent());
    }

    /** 🛑 The member control for provenance. */
    public function test_a_member_reads_a_private_projects_provenance(): void
    {
        $build = $this->publish();

        $provenance = $this->read('/_/provenance/'.$build->uuid, $this->asMember());

        $provenance->assertOk();

        // §9.3.2: a member's 200 is still private; Symfony orders the directives.
        $this->assertTrue($provenance->headers->hasCacheControlDirective('private'));
        $this->assertTrue($provenance->headers->hasCacheControlDirective('no-store'));

        /** @var array{build: string} $document */
        $document = $provenance->json();
        $this->assertSame(bin2hex((string) $build->getRawOriginal('id')), $document['build']);
    }

    /**
     * 🛑 An unknown build answers as a known one does, for the reason the
     * unknown component does.
     */
    public function test_an_unknown_build_is_refused_as_a_known_one_is(): void
    {
        $build = $this->publish();

        $known = $this->read('/_/provenance/'.$build->uuid);
        $unknown = $this->read('/_/provenance/'.Uuid::toText(Uuid::v7()));

        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame(
            $known->headers->get(ReaderGate::DECISION_HEADER),
            $unknown->headers->get(ReaderGate::DECISION_HEADER),
        );
    }

    /**
     * 🛑 A build whose version no longer publishes it has no component mount to
     * read a ceiling from, and is decided under the strictest one. Provenance
     * is a document of its version: once nothing of the version is served, a
     * member is refused it too.
     */
    public function test_a_build_the_version_no_longer_publishes_is_decided_under_the_strictest_ceiling(): void
    {
        $build = $this->publish();
        $member = $this->asMember();

        $this->read('/_/provenance/'.$build->uuid, $member)->assertOk();

        $this->version->forceFill(['published' => false, 'published_manifest_id' => null])->save();
        Cache::flush();

        $refused = $this->read('/_/provenance/'.$build->uuid, $member);

        $this->assertNotSame(200, $refused->getStatusCode());

        // The refusal of a private version names nothing (RM-390), so its reason is read where it is public.
        $this->project->forceFill(['visibility' => AccessLevel::Public->value])->save();
        $this->version->forceFill(['visibility' => AccessLevel::Public->value])->save();
        Cache::flush();

        $this->assertSame(
            'deny:component_min_access',
            $this->read('/_/provenance/'.$build->uuid, $this->asMember())->headers->get(ReaderGate::DECISION_HEADER),
        );
    }

    // --------------------------------- L-10: the build's own generated files

    /**
     * 🛑 L-10: a private project's own `sitemap.xml` and `llms-full.txt` are
     * not handed off at the mount root.
     *
     * Shipped in a real build, under `html/` where a generator writes them.
     * The branch reads `html/{file}` (RM-204 P38-F1), so the gate in front
     * of it is tested on files a build actually ships, not on top-level
     * entries no real build can contain.
     */
    public function test_a_private_projects_shipped_files_are_not_served_at_the_mount_root(): void
    {
        $this->publish(['sitemap.xml', 'llms-full.txt']);

        foreach (['sitemap.xml', 'llms-full.txt'] as $file) {
            $response = $this->read('/'.$file);

            $this->assertNotSame(
                'generated.build_shipped',
                $response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER),
                "🛑 L-10: a private project's own {$file} was handed off with no decision",
            );
            $this->assertNull($response->headers->get('X-Accel-Redirect'));
        }

        $this->assertSame(
            AbuseCorpus::expect('reader-011'),
            (string) $this->read('/sitemap.xml')->getStatusCode(),
            'nothing on the mount is public, so the file does not exist (RM-390)',
        );
    }

    /**
     * 🛑 The control: a public project's shipped file still wins (§8.11.6),
     * so the gate is not "never serve the build's copy".
     */
    public function test_a_public_projects_shipped_file_still_wins(): void
    {
        $this->project->forceFill(['visibility' => AccessLevel::Public->value])->save();
        $this->version->forceFill(['visibility' => AccessLevel::Public->value])->save();

        $build = $this->publish(['sitemap.xml']);

        $response = $this->read('/sitemap.xml');

        $this->assertSame('generated.build_shipped', $response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER));
        // 🛑 §8.14.15's CSP, as on every file of the build (RM-807, B22-7).
        $this->assertStringContainsString('frame-ancestors', (string) $response->headers->get(DocumentationPolicy::HEADER));
        $this->assertStringEndsWith(
            '/'.Uuid::toText((string) $build->getRawOriginal('id')).'/html/sitemap.xml',
            (string) $response->headers->get('X-Accel-Redirect'),
            '§8.11.6: the build\'s own file, handed off from its HTML tree',
        );
    }

    /**
     * §8.11.6: "A build-shipped file MUST always win", for each of the four
     * files, from a real build (RM-204 P38-F1).
     *
     * The shipped bytes are the generator's: a MkDocs sitemap's `<loc>`
     * entries come from the project's own `site_url`, which DocUp does not
     * rewrite (§4.3/6). A project that ships one and wants it to list its
     * served URLs sets `site_url` to them; one that ships none gets DocUp's.
     *
     * @return iterable<string, array{string}>
     */
    public static function shippedFiles(): iterable
    {
        foreach (['robots.txt', 'sitemap.xml', 'llms.txt', 'llms-full.txt'] as $file) {
            yield $file => [$file];
        }
    }

    #[DataProvider('shippedFiles')]
    public function test_each_shipped_file_wins_for_a_public_project(string $file): void
    {
        $this->project->forceFill(['visibility' => AccessLevel::Public->value])->save();
        $this->version->forceFill(['visibility' => AccessLevel::Public->value])->save();

        $this->publish([$file]);

        $response = $this->read('/'.$file);

        $this->assertSame('generated.build_shipped', $response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER));
        $this->assertStringEndsWith('/html/'.$file, (string) $response->headers->get('X-Accel-Redirect'));
    }

    /** Without a shipped copy, DocUp's own answers, as before. */
    public function test_without_a_shipped_file_docups_own_answers(): void
    {
        $this->project->forceFill(['visibility' => AccessLevel::Public->value])->save();
        $this->version->forceFill(['visibility' => AccessLevel::Public->value])->save();

        $this->publish();

        $this->assertNotSame('generated.build_shipped', $this->read('/sitemap.xml')->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER));
    }

    // ------------------------------------------------- §8.12.22's self-test

    /**
     * 🛑 The containment self-test probes these surfaces too. A probe of the
     * page alone passed through every leak above, because the page was the one
     * path that was refused.
     */
    public function test_the_containment_plan_names_the_derived_surfaces(): void
    {
        $build = $this->publish();

        $manifestId = $this->version->refresh()->getRawOriginal('published_manifest_id');
        $this->assertIsString($manifestId);

        $this->assertSame(
            [
                '/_/x/'.$this->project->slug.'/_xref.json',
                '/_/x/'.$this->project->slug.'/objects.inv',
                '/_/provenance/'.$build->uuid,
            ],
            app(Containment::class)->derivedProbes($manifestId),
        );
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Publish one upload to the guarded version: a page and an inventory, with
     * a provenance document beside it.
     *
     * `publishUpload()` writes no `provenance.json`; `publishFrom()` does, for
     * a runner or an upload source. Written here to the key `publishFrom()`
     * uses, so S1-12's leak has a document to leak: without one the old
     * endpoint answered 404 too, and the refusal test would pass against it.
     */
    /**
     * @param  list<string>  $shipped  §8.11.6's generated files the build ships in its HTML tree
     */
    private function publish(array $shipped = []): Build
    {
        $writer = new ArchiveWriter;
        $writer->add('html/index.html', "<!doctype html><html><head></head><body>guarded</body></html>\n");
        $writer->add('html/objects.inv', "# Sphinx inventory version 2\n# Project: Guarded\n");

        foreach ($shipped as $file) {
            $writer->add('html/'.$file, "shipped {$file} for {$this->project->slug}\n");
        }

        $outcome = app(Publisher::class)->publishUpload(
            $this->version,
            $writer->toTarGz($this->fixtures.'/t-'.bin2hex(random_bytes(4)).'.tar.gz'),
        );

        $build = $outcome->build;
        $this->assertInstanceOf(Build::class, $build);

        /** @var ArtifactStore $store */
        $store = app(ArtifactStore::class);
        $store->put(
            $store->prefixFor((string) $build->getRawOriginal('id')).'/provenance.json',
            (string) json_encode([
                'build' => bin2hex((string) $build->getRawOriginal('id')),
                'origin' => 'upload',
                'sources' => [['repository' => 'git@example.com:guarded/private-docs.git', 'commit_sha' => str_repeat('c', 40)]],
            ]),
        );

        Cache::flush();

        return $build;
    }

    /**
     * A member's reader session, for the negative controls.
     *
     * @return array<string, string> cookies
     */
    private function asMember(): array
    {
        $project = Project::query()->findOrFail($this->project->id);
        $user = User::query()->create([
            'name' => 'Member',
            'email' => 'm-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgMember->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $established = app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $this->domainId,
            subject: $user,
            combinedEpoch: Grant::combinedEpoch(
                (int) $project->authz_epoch,
                (int) $project->identity_epoch,
                (int) $project->permission_epoch,
            ),
        );

        return [ReaderCookies::SESSION => (string) $established['handle']];
    }

    /**
     * One real request through the whole kernel.
     *
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function read(string $path, array $cookies = []): TestResponse
    {
        $request = Request::create(
            'https://'.$this->host.$path,
            'GET',
            [],
            $cookies,
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        );

        /** @var TestResponse<Response> */
        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function giveTheProjectADefaultSubdomain(): void
    {
        $this->domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $this->domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $this->host,
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $this->domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
