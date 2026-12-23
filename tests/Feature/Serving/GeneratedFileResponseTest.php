<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Http\Controllers\Serving\GeneratedFileController;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Seo\GeneratedStore;
use App\Seo\RobotsTxt;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * The response around §8.11.6's four generated files, over HTTP.
 *
 * `GeneratedArtifactsTest` proves the bytes, and `DerivedSurfaceContainmentTest`
 * proves which copy wins. This proves what a crawler receives with them: the
 * mount a file belongs to, its type, `nosniff`, `noindex` everywhere but the
 * canonical mount (§8.10.2), and a cache class that is public only where the
 * project is (§9.3.2).
 *
 * Every request goes through the whole kernel, because the defects these
 * guard against sat between the store and the response, where a test of
 * either alone cannot see them.
 */
final class GeneratedFileResponseTest extends TestCase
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
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-generated-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Generated Co',
            'slug' => 'generated-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'gen-'.bin2hex(random_bytes(3)),
            'name' => 'The Generated Manual',
            'visibility' => AccessLevel::Public->value,
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Public->value,
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();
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

    /**
     * 🛑 §8.11.6's files are "per domain mount", and a mount under a prefix has
     * them at its prefix.
     *
     * The controller used to compare the request's `/docs` with the stored
     * `docs`, which never matched, so all four went to the document path and
     * answered 404 for every mount that was not at a host's root.
     */
    public function test_a_prefixed_mount_serves_its_own_four_files(): void
    {
        [$host, $mountId] = $this->mount(prefix: 'docs');
        $this->publish();

        foreach (GeneratedStore::FILES as $file) {
            $response = $this->fetch('https://'.$host.'/docs/'.$file);

            $response->assertOk();
            $this->assertSame('generated.store', $this->rule($response), $file);
            $this->assertSame($this->stored($mountId, $file), $response->getContent(), $file.' is the mount\'s own copy');
        }

        // Nothing is mounted at this host's root, so its root has no files.
        $root = $this->fetch('https://'.$host.'/sitemap.xml');

        $root->assertNotFound();
        $this->assertStringStartsNotWith('generated.', $this->rule($root));
    }

    /**
     * DocUp's copy on the canonical mount: typed, `nosniff`, indexable, and in
     * the short public class §9.3.2 allows inside a public version of a public
     * project.
     */
    public function test_docups_copy_on_the_canonical_mount_is_typed_indexable_and_public(): void
    {
        [$host] = $this->mount();
        $this->publish();

        $sitemap = $this->fetch('https://'.$host.'/sitemap.xml');
        $llms = $this->fetch('https://'.$host.'/llms.txt');

        $this->assertSame('application/xml; charset=utf-8', $sitemap->headers->get('Content-Type'));
        $this->assertSame('text/plain; charset=utf-8', $llms->headers->get('Content-Type'));

        foreach ([$sitemap, $llms] as $response) {
            $response->assertOk();
            $this->assertSame('generated.store', $this->rule($response));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            $this->assertFalse($response->headers->has('X-Robots-Tag'), '§8.10.2: the canonical mount is the indexable one');
            $this->assertPubliclyCacheable($response);
        }
    }

    /**
     * 🛑 §8.11.6: `X-Robots-Tag: noindex` on every non-canonical mount, as well
     * as `Disallow: /`. The class comment of the controller gives the reason
     * for both: the file stops the fetch and the header stops the indexing.
     */
    public function test_a_serving_alias_answers_noindex_and_the_canonical_mount_does_not(): void
    {
        [$canonical] = $this->mount();
        [$alias] = $this->mount(mode: 'serve');
        $this->publish();

        $this->assertSame('noindex', $this->fetch('https://'.$alias.'/robots.txt')->headers->get('X-Robots-Tag'));
        $this->assertFalse($this->fetch('https://'.$canonical.'/robots.txt')->headers->has('X-Robots-Tag'));
    }

    /**
     * 🛑 §8.12.21, RM-390: a mount with nothing public on it has none of the
     * four files, whichever half of it is private, and `robots.txt` is one of
     * them. `ExistenceOracleTest` holds that the answer is an unknown host's.
     */
    #[DataProvider('mountsWithNothingPublic')]
    public function test_a_mount_with_nothing_public_has_no_files(AccessLevel $project, AccessLevel $version): void
    {
        $this->project->forceFill(['visibility' => $project->value])->save();
        $this->version->forceFill(['visibility' => $version->value])->save();

        [$host, $mountId] = $this->mount();
        $this->publish(['llms.txt']);

        $this->assertNotNull($this->stored($mountId, 'llms.txt'), 'the file is written, so its absence below is a decision');

        foreach (GeneratedStore::FILES as $file) {
            $response = $this->fetch('https://'.$host.'/'.$file);

            $response->assertNotFound();
            $this->assertStringStartsNotWith('generated.', $this->rule($response), $file);
            $this->assertStringNotContainsString((string) $this->project->name, (string) $response->getContent(), $file);
            $this->assertNeverPubliclyCacheable($response, $file);
        }
    }

    /** @return iterable<string, array{AccessLevel, AccessLevel}> the project's visibility, and its version's */
    public static function mountsWithNothingPublic(): iterable
    {
        yield 'both private' => [AccessLevel::Members, AccessLevel::Members];
        yield 'a private project with a public version' => [AccessLevel::Members, AccessLevel::Public];
        yield 'a public project with a private version' => [AccessLevel::Public, AccessLevel::Members];
        yield 'a new version nobody has opened yet' => [AccessLevel::Public, AccessLevel::Restricted];
    }

    /**
     * And one public version is enough, whatever the others are: the files are
     * filtered to it, so the private version's address is in none of them.
     */
    public function test_a_project_with_one_public_version_keeps_its_files(): void
    {
        [$host] = $this->mount();
        $this->publish();

        $private = $this->version->replicate(['id', 'published_manifest_id', 'published']);
        $private->forceFill(['slug' => 'secret', 'visibility' => AccessLevel::Members->value])->save();
        $published = $this->version;
        $this->version = $private;
        $this->publish();
        $this->version = $published;

        foreach (GeneratedStore::FILES as $file) {
            $response = $this->fetch('https://'.$host.'/'.$file);

            $response->assertOk();
            $this->assertStringNotContainsString('secret', (string) $response->getContent(), $file);
        }
    }

    /**
     * A domain added since the last publish, so nothing has been generated for
     * its mount yet: `robots.txt` is computed from the mount, because a 404
     * there means "crawl everything", and the other three are absent.
     */
    public function test_a_mount_with_nothing_written_answers_a_default_robots_and_three_absences(): void
    {
        $this->publish();
        [$host, $mountId] = $this->mount();

        // The epochs agree, as they do for a project whose access nothing has moved.
        DB::table('domain_mounts')->where('id', $mountId)->update([
            'generated_authz_epoch' => (int) DB::table('projects')->where('id', $this->project->id)->value('authz_epoch'),
        ]);

        $robots = $this->fetch('https://'.$host.'/robots.txt');

        $robots->assertOk();
        $this->assertSame('generated.default_robots', $this->rule($robots));
        $this->assertSame(RobotsTxt::render(true, null), $robots->getContent());
        $this->assertSame('text/plain; charset=utf-8', $robots->headers->get('Content-Type'));

        foreach (['sitemap.xml', 'llms.txt', 'llms-full.txt'] as $file) {
            $response = $this->fetch('https://'.$host.'/'.$file);

            $response->assertNotFound();
            $this->assertSame('generated.not_written', $this->rule($response), $file);
            $this->assertSame('', $response->getContent(), $file);
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'), $file);
            $this->assertNeverPubliclyCacheable($response, $file);
        }
    }

    /**
     * A mount in §8.10.2's redirect mode has no files of its own: a request for
     * one is answered as its pages are, moved to the canonical mount. And it
     * does not stand in front of the host's other mounts.
     */
    public function test_a_redirect_mount_moves_its_files_and_hides_no_other_mount(): void
    {
        [$host] = $this->mount(prefix: 'old', mode: 'redirect');
        $this->mount(host: $host, position: 1);
        $this->publish();

        $moved = $this->fetch('https://'.$host.'/old/robots.txt');

        $moved->assertStatus(301);
        $this->assertSame('mount.redirect_mode', $this->rule($moved));
        $this->assertSame('https://'.$host.'/robots.txt', $moved->headers->get('Location'));

        $root = $this->fetch('https://'.$host.'/robots.txt');

        $root->assertOk();
        $this->assertSame('generated.store', $this->rule($root));
    }

    /**
     * The build's own copy, handed off by the edge, carries the same headers as
     * DocUp's: `nosniff`, `noindex` off the canonical mount, and the public
     * class. Only a public project's build copy is ever handed off here
     * (L-10), so the public class is the only one this branch can answer with.
     */
    public function test_a_build_shipped_file_carries_the_same_headers_as_docups_copy(): void
    {
        [$canonical] = $this->mount();
        [$alias] = $this->mount(mode: 'serve');
        $this->publish(shipped: ['sitemap.xml']);

        $fromCanonical = $this->fetch('https://'.$canonical.'/sitemap.xml');
        $fromAlias = $this->fetch('https://'.$alias.'/sitemap.xml');

        foreach ([$fromCanonical, $fromAlias] as $response) {
            $this->assertSame('generated.build_shipped', $this->rule($response));
            $this->assertStringEndsWith('/html/sitemap.xml', (string) $response->headers->get('X-Accel-Redirect'));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            $this->assertPubliclyCacheable($response);
        }

        $this->assertFalse($fromCanonical->headers->has('X-Robots-Tag'));
        $this->assertSame('noindex', $fromAlias->headers->get('X-Robots-Tag'));
    }

    /**
     * 🛑 RM-624 (§8.9.11): the build's own copy is labelled with its type.
     * With none named, the framework labelled a sitemap text/html, and
     * nosniff told the crawler not to look further.
     */
    public function test_a_build_shipped_file_names_its_media_type(): void
    {
        [$host] = $this->mount();
        $this->publish(shipped: ['sitemap.xml', 'robots.txt', 'llms.txt']);

        $this->assertSame('application/xml; charset=utf-8', $this->fetch('https://'.$host.'/sitemap.xml')->headers->get('Content-Type'));
        $this->assertSame('text/plain; charset=utf-8', $this->fetch('https://'.$host.'/robots.txt')->headers->get('Content-Type'));
        $this->assertSame('text/plain; charset=utf-8', $this->fetch('https://'.$host.'/llms.txt')->headers->get('Content-Type'));
    }

    /**
     * 🛑 A documentation path that ends in one of the four names is the build's
     * file at its own URL, served by the document path. The route pattern
     * cannot tell the two apart, so the controller must hand it on.
     */
    public function test_a_build_file_under_a_version_is_served_by_the_document_path(): void
    {
        [$host] = $this->mount();
        $this->publish(shipped: ['sitemap.xml']);

        $response = $this->fetch('https://'.$host.'/en/v1/sitemap.xml');

        $response->assertOk();
        $this->assertStringStartsNotWith('generated.', $this->rule($response));
        $this->assertStringEndsWith('/html/sitemap.xml', (string) $response->headers->get('X-Accel-Redirect'));
    }

    /**
     * 🛑 A name the route hands over that is not one of the four is absent, and
     * nothing is looked up for it.
     *
     * The route pattern and {@see GeneratedStore::FILES} are two lists, and the
     * controller trusts neither the pattern nor where the parameter came from:
     * when the filename was read positionally it received the host label
     * instead, as `GeneratedArtifactsTest` records. Called directly, because
     * the real route cannot produce such a name, which is the point of the
     * check.
     */
    public function test_a_name_outside_the_four_is_absent_whatever_routed_it(): void
    {
        [$host] = $this->mount();

        $request = Request::create('https://'.$host.'/humans.txt', 'GET');
        $request->setRouteResolver(static fn (): Route => (new Route('GET', '{docupGeneratedFile}', []))->bind($request));

        $response = TestResponse::fromBaseResponse(app(GeneratedFileController::class)($request));

        $response->assertNotFound();
        $this->assertSame('generated.unknown_file', $this->rule($response));
        $this->assertSame('', $response->getContent());
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertNeverPubliclyCacheable($response, 'humans.txt');
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A mount of the fixture's project, on a new verified custom host unless one is given.
     *
     * Raw rows, as the other serving tests write them: `is_indexable` is
     * generated from the mode (§8.10.2), so choosing the mode is choosing it.
     *
     * @return array{0: string, 1: string} the host, and the mount's raw identifier
     */
    private function mount(string $prefix = '', string $mode = 'canonical', ?string $host = null, int $position = 0): array
    {
        if ($host === null) {
            $host = 'gen-'.bin2hex(random_bytes(3)).'.example.test';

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
        }

        $mountId = Uuid::v7();

        DB::table('domain_mounts')->insert([
            'id' => $mountId,
            'organisation_id' => $this->organisation->id,
            'domain_id' => DB::table('domains')->where('host', $host)->value('id'),
            'project_id' => $this->project->id,
            'path_prefix' => $prefix,
            'mode' => $mode,
            'mount_exposure' => 'inherit',
            'position' => $position,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [$host, $mountId];
    }

    /**
     * Publish the fixture's version, which regenerates the four files for
     * every mount of the project.
     *
     * @param  list<string>  $shipped  generated files the build ships in its HTML tree
     */
    private function publish(array $shipped = []): void
    {
        $writer = (new ArchiveWriter)->add('html/index.html', "<!doctype html><html><head></head><body>generated</body></html>\n");

        foreach ($shipped as $file) {
            $writer->add('html/'.$file, "shipped {$file}\n");
        }

        app(Publisher::class)->publishUpload(
            $this->version,
            $writer->toTarGz($this->fixtures.'/t-'.bin2hex(random_bytes(4)).'.tar.gz'),
        );

        Cache::flush();
    }

    /** The mount's current copy of a file, read from the store rather than over HTTP. */
    private function stored(string $mountId, string $file): ?string
    {
        return app(GeneratedStore::class)->get(
            $mountId,
            (int) DB::table('domain_mounts')->where('id', $mountId)->value('generated_revision'),
            $file,
        );
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function rule(TestResponse $response): string
    {
        return (string) $response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER);
    }

    /**
     * Symfony re-renders `Cache-Control` in its own order, so the directives are
     * asked for by name rather than compared as a string.
     *
     * @param  TestResponse<Response>  $response
     */
    private function assertPubliclyCacheable(TestResponse $response): void
    {
        $this->assertTrue($response->headers->hasCacheControlDirective('public'), 'Cache-Control: public');
        $this->assertFalse($response->headers->hasCacheControlDirective('no-store'));
        $this->assertStringStartsWith('public', (string) $response->headers->get('CDN-Cache-Control'));
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertNeverPubliclyCacheable(TestResponse $response, string $file): void
    {
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'), $file.': Cache-Control: no-store');
        $this->assertFalse($response->headers->hasCacheControlDirective('public'), $file);
        $this->assertStringNotContainsString('public', (string) $response->headers->get('CDN-Cache-Control'), $file);
    }

    /**
     * One real request through the whole kernel, with the path kept exactly.
     *
     * @return TestResponse<Response>
     */
    private function fetch(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse(
            $this->app->handle(Request::create($url, 'GET', [], [], [], ['REMOTE_ADDR' => '127.0.0.1'])),
        );
    }
}
