<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Artifacts\ArtifactIngestor;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Branding\CascadeLevel;
use App\Branding\ThemeRevisions;
use App\Models\Build;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Readers\Grants\Grant;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Serving\ArtifactHandoff;
use App\Serving\DocumentationPolicy;
use App\Serving\PenaltyBox;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.11.5's build-supplied link, end to end in the application (RM-49,
 * B-60; ADR 0014).
 *
 * > "The 404 chain MUST be: … the matched mount's `404.html` → the primary
 * > mount's → the default version's → the branded built-in."
 *
 * And the trap ADR 0003 measured: a root-absolute `404.html` is skipped at a
 * prefix. Both halves are specified, and without a caller for either, the
 * ingestor records nothing and every miss gets DocUp's page. The edge's
 * half — that the handed-off page keeps its 404 — is deploy/verify-edge.sh's,
 * on both drivers, because only a real edge can show it.
 */
final class BuildNotFoundPageTest extends TestCase
{
    use DatabaseTransactions;

    private const MARKER = 'PROJECT-OWN-404';

    /** Inline style only: nothing that depends on where the page is served. */
    private const RELATIVE_PAGE = '<!doctype html><html><head><style>p{color:red}</style></head><body><p>'.self::MARKER.'</p></body></html>';

    /** What MkDocs Material emits: a stylesheet by a root-absolute path. */
    private const ROOT_ABSOLUTE_PAGE = '<!doctype html><html><head><link rel="stylesheet" href="/assets/main.css"></head><body><p>'.self::MARKER.'</p></body></html>';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $host;

    private string $fixtures;

    /** The served host's domain row, for a reader session bound to it. */
    private string $domainId = '';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-notfound-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'nf-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Not Found Co',
            'slug' => 'notfound-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Lost and Found',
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

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->mount($slug);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        foreach ((array) glob($this->fixtures.'/*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_a_missing_page_is_the_builds_own_404_with_status_404(): void
    {
        $this->publish(self::RELATIVE_PAGE);

        $response = $this->getExactly("http://{$this->host}/en/latest/no-such-page/");

        $response->assertStatus(404);
        $handoff = (string) $response->headers->get('X-Accel-Redirect');
        $this->assertStringStartsWith(ArtifactHandoff::INTERNAL_PREFIX.'/', $handoff, 'the bytes cross the edge, never PHP (§4.3/2)');
        $this->assertStringEndsWith('/'.ArtifactIngestor::NOTFOUND_PAGE, $handoff);
        $this->assertStringStartsWith('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertSame('', (string) $response->getContent(), 'PHP read none of it');

        // 🛑 The page is the project's own, so it is framed and scripted as its index.html is (RM-807, B22-7).
        $this->assertSame(
            $this->getExactly("http://{$this->host}/en/latest/")->headers->get(DocumentationPolicy::HEADER),
            $response->headers->get(DocumentationPolicy::HEADER),
        );
        $this->assertStringContainsString('frame-ancestors', (string) $response->headers->get(DocumentationPolicy::HEADER));
    }

    /**
     * 🛑 An older version with no `404.html` answers with the default
     * version's, the chain's next link, as §8.11.5 and the manual promise. It
     * went straight to the built-in page (RM-797, B09-10).
     */
    public function test_a_version_without_a_page_answers_with_the_default_versions(): void
    {
        $this->publish(self::RELATIVE_PAGE);
        $defaultBuild = $this->latestBuild();

        $old = new ProjectVersion;
        $old->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();
        $this->version = $old;
        $this->publish(null);
        $this->assertNotNull(DB::table('project_versions')->where('id', $old->id)->value('published_manifest_id'), 'the premise: the older version is published');

        $response = $this->getExactly("http://{$this->host}/en/v1/no-such-page/");

        $response->assertStatus(404);
        $this->assertStringEndsWith(
            Uuid::toText($defaultBuild->id).'/'.ArtifactIngestor::NOTFOUND_PAGE,
            (string) $response->headers->get('X-Accel-Redirect'),
            'the default version\'s 404.html was not tried',
        );
    }

    public function test_the_ingestor_records_what_the_page_references(): void
    {
        $this->publish(self::ROOT_ABSOLUTE_PAGE);
        $this->assertTrue($this->latestBuild()->notfound_root_absolute);

        $this->publish(self::RELATIVE_PAGE);
        $this->assertFalse($this->latestBuild()->notfound_root_absolute);

        $this->publish(null);
        $this->assertNull($this->latestBuild()->notfound_root_absolute, 'no page, no answer');
    }

    /**
     * 🛑 RM-534 (§8.11.5): at `/en/latest/` a root-absolute page is skipped.
     * `/assets/main.css` there is not the build's stylesheet, because the
     * build is under `/en/latest/` too, so the page came out unstyled. Only a
     * `single_version` site at its host's root serves it, where its
     * references resolve where they were written to.
     */
    public function test_a_root_absolute_page_is_served_only_where_the_version_is_at_the_root(): void
    {
        $this->publish(self::ROOT_ABSOLUTE_PAGE);

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertNull($response->headers->get('X-Accel-Redirect'), '🛑 served at /en/latest/, where its stylesheet is not');

        $this->project->forceFill(['versioning_scheme' => 'single_version'])->save();
        Cache::flush();

        $response = $this->getExactly("http://{$this->host}/gone.html");

        $response->assertStatus(404);
        $this->assertNotNull($response->headers->get('X-Accel-Redirect'), 'at the root its references resolve where they were written to');
    }

    /**
     * 🛑 ADR 0003's trap: at `/docs/`, `/assets/main.css` is somebody else's
     * file, and the reader would get a stylesheet-less page.
     */
    public function test_a_root_absolute_page_is_skipped_under_a_path_prefix(): void
    {
        $this->prefix('docs');
        $this->publish(self::ROOT_ABSOLUTE_PAGE);

        $response = $this->getExactly("http://{$this->host}/docs/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertNull($response->headers->get('X-Accel-Redirect'), '🛑 §8.11.5: skipped at a prefix');
        $this->assertStringContainsString('<html lang="en">', (string) $response->getContent(), 'DocUp\'s own page instead');
    }

    public function test_a_page_with_no_root_absolute_reference_is_served_under_a_prefix(): void
    {
        $this->prefix('docs');
        $this->publish(self::RELATIVE_PAGE);

        $response = $this->getExactly("http://{$this->host}/docs/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertStringEndsWith('/'.ArtifactIngestor::NOTFOUND_PAGE, (string) $response->headers->get('X-Accel-Redirect'));
    }

    public function test_without_a_page_the_built_in_answers(): void
    {
        $this->publish(null);

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertNull($response->headers->get('X-Accel-Redirect'));
        $this->assertStringContainsString('<html lang="en">', (string) $response->getContent());
    }

    /**
     * nginx serves an `X-Accel-Redirect` target with that location's status,
     * so its driver names the location that keeps the 404 (ADR 0014).
     */
    public function test_the_nginx_driver_hands_off_through_the_not_found_location(): void
    {
        config(['docup.edge.driver' => 'nginx-accel']);
        $this->app->forgetInstance(ArtifactHandoff::class);

        $this->publish(self::RELATIVE_PAGE);

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html");

        $response->assertStatus(404);
        $this->assertStringStartsWith(ArtifactHandoff::NOTFOUND_PREFIX.'/', (string) $response->headers->get('X-Accel-Redirect'));
    }

    /**
     * 🛑 §8.11.8 and §17: a burst of 404s from one address trips the penalty
     * box, and a 404 from another address stays edge-cacheable throughout,
     * with the same directives as before the burst. Through the kernel, so
     * the limiter and the controller are the ones that run (RM-768, B65-1):
     * the earlier version compared CachePolicy::forAbsence() with itself.
     */
    public function test_a_burst_from_one_address_leaves_another_addresss_404_edge_cacheable(): void
    {
        $this->publish(null);
        $miss = "http://{$this->host}/en/latest/gone.html";
        $scanner = '198.51.100.'.random_int(1, 254);
        $reader = '203.0.113.'.random_int(1, 254);

        $before = $this->getExactly($miss, server: ['REMOTE_ADDR' => $reader]);
        $before->assertStatus(404);
        $this->assertStringContainsString('public', (string) $before->headers->get('Cache-Control'), 'the premise: a public miss is edge-cacheable');

        $refused = null;

        for ($i = 0; $i < PenaltyBox::FREE_PER_MINUTE + 5 && $refused === null; $i++) {
            $response = $this->getExactly($miss.'?n='.$i, server: ['REMOTE_ADDR' => $scanner]);

            if ($response->getStatusCode() === 429) {
                $refused = $response;
            }
        }

        $this->assertNotNull($refused, 'the burst did not trip the penalty box');
        $this->assertStringContainsString('private', (string) $refused->headers->get('Cache-Control'), 'a penalised answer is per source, so private');

        $during = $this->getExactly($miss, server: ['REMOTE_ADDR' => $reader]);
        $during->assertStatus(404);

        foreach (['Cache-Control', 'CDN-Cache-Control'] as $header) {
            $this->assertSame($before->headers->get($header), $during->headers->get($header), '🛑 "edge-cacheable throughout": '.$header.' changed while another source was penalised');
        }
    }

    /**
     * 🛑 Inside a scope whose existence is private the miss is concealed
     * (S2-08), and a project's own page would name the project.
     */
    public function test_a_private_version_never_serves_its_own_page(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        $this->publish(self::RELATIVE_PAGE);

        /*
         * As a member, who is admitted to the version (the control), so the
         * miss reaches the 404 chain: an anonymous reader is refused before
         * it, so neither the page nor the text could ever be reached
         * (RM-767, B64-2).
         */
        $member = $this->asMember();
        $this->getExactly("http://{$this->host}/en/latest/index.html", $member)->assertOk();

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html", $member);

        $response->assertStatus(404);
        $this->assertNull($response->headers->get('X-Accel-Redirect'));
        $this->assertStringNotContainsString(self::MARKER, (string) $response->getContent());
    }

    /**
     * §8.1.6's single-host shape, as AMENDED in Phase 43 (RM-75 A-06): a
     * project mounted at `p/<slug>` on one hostname serves its pages there,
     * and a miss under the prefix is that project's 404 rather than the
     * host's. The shape is an ordinary path-prefixed mount, so this proves
     * the configuration an operator with one internal domain is told to use.
     */
    public function test_a_project_mounted_at_p_slug_is_served_on_a_single_host(): void
    {
        $slug = (string) $this->project->slug;

        $this->prefix('p/'.$slug);
        $this->publish(self::RELATIVE_PAGE);

        $page = $this->getExactly("http://{$this->host}/p/{$slug}/en/latest/index.html");

        $page->assertStatus(200);
        $this->assertStringEndsWith('/index.html', (string) $page->headers->get('X-Accel-Redirect'));

        $miss = $this->getExactly("http://{$this->host}/p/{$slug}/en/latest/gone.html");

        $miss->assertStatus(404);
        $this->assertStringEndsWith('/'.ArtifactIngestor::NOTFOUND_PAGE, (string) $miss->headers->get('X-Accel-Redirect'), 'the project\'s own 404, under its prefix');

        $this->assertSame(404, $this->getExactly("http://{$this->host}/en/latest/index.html")->getStatusCode(), 'nothing at the root: the prefix is the address');
    }

    /**
     * 🛑 §8.14.7's 404 content (RM-57 D1-05): a theme's own heading
     * and body are on DocUp's built-in page, as escaped text.
     */
    public function test_the_built_in_carries_the_themes_own_404_text(): void
    {
        // Angle brackets are refused when authored (§8.14.3); an ampersand is not, so it proves the escaping.
        $this->themeNotFound('Lost & found', 'Try the index & the search.');
        $this->publish(null);

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html");
        $body = (string) $response->getContent();

        $response->assertStatus(404);
        $this->assertStringContainsString('<h1>Lost &amp; found</h1>', $body);
        $this->assertStringContainsString('Try the index &amp; the search.', $body, 'text, never markup');
    }

    /**
     * 🛑 Concealment wins: a private version's miss shows no tenant text,
     * for the reason it shows no build page — the text names the tenant.
     */
    public function test_a_private_version_never_shows_the_themes_404_text(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        $this->themeNotFound('Lost & found', 'Try the index.');
        $this->publish(null);

        // As an admitted member, for the reason the test above gives (RM-767, B64-2).
        $member = $this->asMember();
        $this->getExactly("http://{$this->host}/en/latest/index.html", $member)->assertOk();

        $response = $this->getExactly("http://{$this->host}/en/latest/gone.html", $member);

        $response->assertStatus(404);
        $this->assertNull($response->headers->get('X-Accel-Redirect'));
        $this->assertStringNotContainsString('Lost &amp; found', (string) $response->getContent());
    }

    /** Publish a project theme whose chrome content sets the 404 page. */
    private function themeNotFound(string $heading, string $body): void
    {
        Storage::fake('theme-assets');

        $this->context->for($this->organisation->id);

        $revisions = ThemeRevisions::make($this->organisation->id, $this->project->id);
        $revisions->publish($revisions->draft(
            level: CascadeLevel::Project,
            scopeId: $this->project->id,
            organisationId: $this->organisation->id,
            tokens: [],
            chrome: ['not_found' => ['heading' => $heading, 'body' => $body]],
        ));

        $this->context->forget();
    }

    /**
     * Publish a tree, with `html/404.html` when one is given.
     */
    private function publish(?string $notFoundPage): void
    {
        $writer = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>home</body></html>\n");

        if ($notFoundPage !== null) {
            $writer->add(ArtifactIngestor::NOTFOUND_PAGE, $notFoundPage);
        }

        $archive = $writer->toTarGz($this->fixtures.'/tree-'.bin2hex(random_bytes(3)).'.tar.gz');

        $this->context->for($this->organisation->id);
        app(Publisher::class)->publishUpload($this->version, $archive);
        $this->context->forget();

        // Manifests and the routing snapshot are cached forever (§10.4).
        Cache::flush();
    }

    private function latestBuild(): Build
    {
        return $this->context->acrossAllOrganisations(
            fn (): Build => Build::withoutGlobalScopes()
                ->where('project_version_id', $this->version->id)
                ->orderByDesc('id')
                ->firstOrFail(),
        );
    }

    private function prefix(string $prefix): void
    {
        DB::table('domain_mounts')->where('project_id', $this->project->id)->update(['path_prefix' => $prefix]);
        Cache::flush();
    }

    private function mount(string $slug): void
    {
        $domainId = Uuid::v7();
        $this->domainId = $domainId;

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $slug.'.'.$this->docsApex(),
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

        $this->context->forget();
    }

    /**
     * Through the kernel directly, as DocumentServingTest explains: the test
     * client's helpers rewrite raw paths, and the serving path is about them.
     *
     * @param  array<string, string>  $cookies
     * @param  array<string, string>  $server
     * @return TestResponse<Response>
     */
    private function getExactly(string $url, array $cookies = [], array $server = []): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET', cookies: $cookies, server: $server)));
    }

    /**
     * A member of the organisation with a reader session on the host, as
     * cookies: the reader a private version's miss has to be tested with,
     * because an anonymous one is refused before the 404 chain runs.
     *
     * @return array<string, string>
     */
    private function asMember(): array
    {
        $member = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $member->id,
            'role' => Role::OrgMember->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $project = Project::query()->withoutGlobalScopes()->findOrFail($this->project->id);

        $session = app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $this->domainId,
            subject: $member,
            combinedEpoch: Grant::combinedEpoch((int) $project->authz_epoch, (int) $project->identity_epoch, (int) $project->permission_epoch),
        );

        Cache::flush();

        return [ReaderCookies::SESSION => (string) $session['handle']];
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
