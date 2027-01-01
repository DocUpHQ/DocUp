<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\HeaderPolicies;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\ArtifactHandoff;
use App\Serving\CaddyInterceptHandoff;
use App\Serving\NginxAccelHandoff;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.10.22's per-domain response headers reach the reader (RM-816).
 *
 * They could be stored through the API while no response carried them. The
 * acceptance is the ticket's: an enabled header set on a domain is on the
 * documentation responses from that host, and on no other host's. The nginx
 * half, the header surviving the internal redirect, is `HeaderAllowlistTest`'s,
 * which holds nginx's re-emission block equal to the allowlist.
 *
 * And the rule that makes an operator's header safe to send: it narrows. A
 * Content-Security-Policy is added to DocUp's own as a second policy, which a
 * browser also enforces, so DocUp's `frame-ancestors` cannot be loosened.
 */
final class DomainHeadersTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $host;

    private Domain $domain;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-domain-headers-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Header Co',
            'slug' => 'headers-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'headers-'.bin2hex(random_bytes(3)),
            'name' => 'Headed',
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

        $this->host = 'docs-'.bin2hex(random_bytes(3)).'.headers-customer.test';
        $this->domain = $this->customDomain($this->host);
        $this->publish();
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

    /** @return array<string, array{class-string<ArtifactHandoff>}> */
    public static function drivers(): array
    {
        return [
            'caddy-intercept' => [CaddyInterceptHandoff::class],
            'nginx-accel' => [NginxAccelHandoff::class],
        ];
    }

    /** @param  class-string<ArtifactHandoff>  $driver */
    #[DataProvider('drivers')]
    public function test_an_enabled_header_is_on_every_documentation_response_from_its_host(string $driver): void
    {
        $this->app->instance(ArtifactHandoff::class, new $driver);
        $this->set('Referrer-Policy', 'no-referrer');
        $this->set('x-frame-options', 'DENY');

        $page = $this->getExactly("https://{$this->host}/en/latest/index.html");
        $miss = $this->getExactly("https://{$this->host}/en/latest/gone.html");

        $page->assertOk();
        $miss->assertNotFound();

        foreach ([$page, $miss] as $response) {
            $this->assertSame(['no-referrer'], $response->headers->all('referrer-policy'));
            $this->assertSame(['DENY'], $response->headers->all('x-frame-options'));
        }
    }

    /**
     * 🛑 Added to DocUp's policy, never put in its place: the response still
     * carries DocUp's `frame-ancestors`, and the operator's policy beside it.
     */
    public function test_an_operators_policy_is_added_to_docups_own(): void
    {
        $before = (string) $this->getExactly("https://{$this->host}/en/latest/index.html")->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('frame-ancestors', $before, 'the premise: DocUp sets a policy of its own');

        $this->set('content-security-policy', "img-src 'self'");

        $after = $this->getExactly("https://{$this->host}/en/latest/index.html");

        $this->assertSame([$before.", img-src 'self'"], $after->headers->all('content-security-policy'));
    }

    public function test_a_disabled_header_and_another_domains_header_are_not_sent(): void
    {
        $this->set('referrer-policy', 'no-referrer', enabled: false);

        $this->context->for($this->organisation->id);
        $other = $this->customDomain('docs-'.bin2hex(random_bytes(3)).'.elsewhere-customer.test', mount: false);
        app(HeaderPolicies::class)->set($other, 'x-frame-options', 'DENY');
        $this->context->forget();

        $page = $this->getExactly("https://{$this->host}/en/latest/index.html");

        $page->assertOk();
        $this->assertFalse($page->headers->has('referrer-policy'), 'a disabled policy was sent');
        $this->assertFalse($page->headers->has('x-frame-options'), "another domain's policy was sent");
    }

    /**
     * 🛑 §8.14.15: `sandbox` would sign every private reader out, and an added
     * policy applies as fully as DocUp's own, so it is refused at write. A
     * report-only policy enforces nothing, so it may carry it.
     */
    public function test_a_sandboxing_policy_is_refused_when_it_is_set(): void
    {
        foreach (['sandbox', "default-src 'self'; sandbox", "default-src 'self'; SANDBOX allow-scripts"] as $value) {
            try {
                $this->set('content-security-policy', $value);
                $this->fail("{$value} was accepted");
            } catch (DomainRefused $refused) {
                $this->assertSame(DomainRejection::HeaderValueUnsafe, $refused->rejection);
            }
        }

        $this->set('content-security-policy-report-only', 'sandbox');
        $this->set('content-security-policy', "default-src 'self'; script-src 'self' https://sandbox.example.test");

        $this->assertSame(2, DB::table('http_header_policies')->where('domain_id', $this->domain->id)->count());
    }

    private function set(string $name, string $value, bool $enabled = true): void
    {
        $this->context->for($this->organisation->id);

        try {
            app(HeaderPolicies::class)->set($this->domain, $name, $value, $enabled);
        } finally {
            $this->context->forget();
        }
    }

    private function customDomain(string $host, bool $mount = true): Domain
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($mount) {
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
        }

        return Domain::query()->whereKey($domainId)->firstOrFail();
    }

    private function publish(): void
    {
        $archive = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>home</body></html>\n")
            ->toTarGz($this->fixtures.'/tree-'.bin2hex(random_bytes(3)).'.tar.gz');

        app(Publisher::class)->publishUpload($this->version, $archive);
        $this->context->forget();

        // Manifests are cached forever (§10.4).
        Cache::flush();
    }

    /** @return TestResponse<Response> */
    private function getExactly(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
    }
}
