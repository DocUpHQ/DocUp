<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Artifacts\Publisher;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\Domains;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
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
 * 🛑 §10.5's `mode='redirect'` (Phase 43, RM-120 B-81): §8.11.1's host
 * canonicalisation, where a hostname answers every request with a 301 to the
 * project's canonical mount.
 *
 * Until Phase 43 the value existed only in the schema: nothing wrote it and
 * the resolver rejected it, so a row inserted by the API or an import would
 * have silently 404'd a whole hostname.
 */
final class RedirectModeMountTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private string $canonicalHost;

    private string $aliasHost;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-redirect-mode-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'canon-'.bin2hex(random_bytes(3));
        $this->canonicalHost = $slug.'.'.$this->docsApex();
        $this->aliasHost = 'docs.alias-'.bin2hex(random_bytes(3)).'.example';

        $this->organisation = Organisation::query()->create([
            'name' => 'Canon Co',
            'slug' => 'canon-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Canon Demo',
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'v1',
            'kind' => 'release',
            'language' => 'en',
            'visibility' => 'public',
            'ref_name' => 'v1',
            'ref_kind' => 'tag',
        ])->save();

        $this->project->forceFill(['default_version_id' => $version->id])->save();

        // The first mount is the canonical one (§8.10.3).
        $this->mountOn($this->domain($this->canonicalHost, 'default_subdomain'));
        $this->publish($version, ['html/index.html' => '<!doctype html><title>Home</title><p>Home</p>']);

        $this->context->forget();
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
     * 🛑 Every path gets the same 301 to the same host — a page that exists
     * and one that does not alike — so the answer, given before
     * authorisation as §8.11.1's order puts it, says nothing about what is
     * behind it. Path and query are kept.
     */
    public function test_a_redirect_mount_sends_every_path_to_the_canonical_host(): void
    {
        $this->context->for($this->organisation->id);
        $mount = $this->mountOn($this->domain($this->aliasHost, 'custom'), redirect: true);
        $this->context->forget();

        $this->assertSame('redirect', $mount->mode);

        $existing = $this->request('http://'.$this->aliasHost.'/en/v1/');
        $missing = $this->request('http://'.$this->aliasHost.'/en/v1/no-such-page.html?q=1');

        $existing->assertStatus(301);
        $missing->assertStatus(301);

        $this->assertSame('/en/v1/', $this->pathOf($existing, $this->canonicalHost));
        $this->assertSame('/en/v1/no-such-page.html?q=1', $this->pathOf($missing, $this->canonicalHost));

        // Not cacheable: §8.10.3's canonical mount can move, and a cached 301 outlives that.
        $this->assertStringContainsString('no-store', (string) $existing->headers->get('Cache-Control'));

        // The canonical host itself still serves the page.
        $this->request('http://'.$this->canonicalHost.'/en/v1/')->assertOk();
    }

    /** A redirect needs a canonical mount to point at, so asking first is refused. */
    public function test_a_redirect_mount_without_a_canonical_one_is_refused(): void
    {
        $this->context->for($this->organisation->id);

        $orphan = Project::query()->create([
            'slug' => 'orphan-'.bin2hex(random_bytes(3)),
            'name' => 'Orphan',
            'visibility' => 'public',
        ]);

        try {
            app(Domains::class)->mount($this->domain($this->aliasHost, 'custom'), $orphan, redirect: true);
            $this->fail('a redirect mount was created for a project with no canonical mount');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::RedirectWithoutCanonical->value, $refused->identifier());
        }

        $this->assertSame(0, DB::table('domain_mounts')->where('project_id', $orphan->id)->count());
    }

    /**
     * 🛑 When the canonical mount is gone the hostname answers the concealed
     * 404 it answered before, never a redirect to nowhere.
     */
    public function test_a_redirect_mount_whose_canonical_mount_is_gone_is_a_404(): void
    {
        $this->context->for($this->organisation->id);
        $this->mountOn($this->domain($this->aliasHost, 'custom'), redirect: true);
        $this->context->forget();

        DB::table('domain_mounts')
            ->where('project_id', $this->project->id)
            ->where('mode', 'canonical')
            ->delete();
        DB::table('projects')->where('id', $this->project->id)->increment('routing_epoch');
        Cache::flush();

        $this->request('http://'.$this->aliasHost.'/en/v1/')->assertNotFound();
    }

    /** The API writes the mode: `redirect: true` on the mount endpoint. */
    public function test_the_api_mounts_a_redirect(): void
    {
        $this->context->for($this->organisation->id);
        $alias = $this->domain($this->aliasHost, 'custom');
        $this->context->forget();

        $this->withToken($this->token())
            ->postJson($this->appOrigin().'/api/v3/domains/'.Uuid::toText($alias->id).'/mounts', [
                'project' => Uuid::toText($this->project->id),
                'redirect' => true,
            ])
            ->assertCreated()
            ->assertJsonPath('data.mode', 'redirect');
    }

    // ------------------------------------------------------------------ helpers

    /** @return TestResponse<Response> */
    private function request(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
    }

    /**
     * The redirect's path and query, after asserting it names the host.
     *
     * @param  TestResponse<Response>  $response
     */
    private function pathOf(TestResponse $response, string $host): string
    {
        $location = (string) $response->headers->get('Location');

        $this->assertSame($host, parse_url($location, PHP_URL_HOST), 'the redirect names another host: '.$location);

        $query = parse_url($location, PHP_URL_QUERY);

        return (string) parse_url($location, PHP_URL_PATH).(is_string($query) ? '?'.$query : '');
    }

    private function domain(string $host, string $kind): Domain
    {
        $id = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $id,
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => $kind,
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $domain = Domain::query()->find($id);
        $this->assertInstanceOf(Domain::class, $domain);

        return $domain;
    }

    private function mountOn(Domain $domain, bool $redirect = false): DomainMount
    {
        return app(Domains::class)->mount($domain, $this->project, redirect: $redirect);
    }

    private function token(): string
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->organisation,
            name: 'redirect-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::OrganisationView, Capability::ProjectView, Capability::OrganisationDomainManage],
        );

        $this->context->forget();

        return (string) $plaintext;
    }

    /** @param array<string, string> $files */
    private function publish(ProjectVersion $version, array $files): void
    {
        $writer = new ArchiveWriter;

        foreach ($files as $path => $contents) {
            $writer->add($path, $contents);
        }

        $archive = $writer->toTarGz($this->fixtures.'/'.bin2hex(random_bytes(4)).'.tar.gz');

        $version->refresh();

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($version, $archive);
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    /** Absolute, because {@see self::request()} moves `url()`'s root to the docs host. */
    private function appOrigin(): string
    {
        $url = config('app.url');

        return rtrim(is_string($url) && $url !== '' ? $url : 'http://localhost', '/');
    }
}
