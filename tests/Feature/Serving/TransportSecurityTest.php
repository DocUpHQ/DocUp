<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Domains\HstsPolicy;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\ArtifactHandoff;
use App\Serving\PenaltyBox;
use App\Support\LimiterAddress;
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
 * 🛑 §8.10.19's per-domain HSTS reaches the reader (RM-205 P38-F2).
 *
 * A policy can be validated, stored and passed by `doctor` ("every serving
 * custom domain carries a policy") while no response from a documentation
 * host carries it. The acceptance is the ticket's: a secure
 * request to a custom domain with `hsts_max_age = 31536000` carries exactly
 * one `Strict-Transport-Security: max-age=31536000`; one without a policy
 * carries none. The nginx half — the header surviving the internal redirect —
 * is `HandoffHeaderParityTest`'s, through `ArtifactHandoff`'s lists.
 */
final class TransportSecurityTest extends TestCase
{
    use DatabaseTransactions;

    private const string HEADER = 'Strict-Transport-Security';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $host;

    private string $domainId;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-hsts-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Transport Co',
            'slug' => 'hsts-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'hsts-'.bin2hex(random_bytes(3)),
            'name' => 'Strict',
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

        $this->host = 'docs-'.bin2hex(random_bytes(3)).'.hsts-customer.test';
        $this->domainId = $this->customDomain($this->host);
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

    public function test_a_secure_request_carries_the_domains_policy_exactly_once(): void
    {
        $this->policy(31_536_000);

        $response = $this->getExactly("https://{$this->host}/en/latest/index.html");

        $response->assertOk();
        $this->assertSame(['max-age=31536000'], $response->headers->all(strtolower(self::HEADER)));
    }

    /** Every response from the host, not only a 200: a 404 and a redirect too. */
    public function test_a_miss_and_a_redirect_carry_it_too(): void
    {
        $this->policy(31_536_000);

        $miss = $this->getExactly("https://{$this->host}/en/latest/gone.html");
        $redirect = $this->getExactly("https://{$this->host}/");

        $miss->assertNotFound();
        $this->assertSame(['max-age=31536000'], $miss->headers->all(strtolower(self::HEADER)));
        $this->assertTrue($redirect->isRedirection(), 'the empty path redirects to the default version (§8.9.7)');
        $this->assertSame(['max-age=31536000'], $redirect->headers->all(strtolower(self::HEADER)));
    }

    /** The mount-root generated files come from another controller, and carry it too. */
    public function test_a_generated_file_at_the_mount_root_carries_it(): void
    {
        $this->policy(31_536_000);

        $robots = $this->getExactly("https://{$this->host}/robots.txt");

        $this->assertSame(['max-age=31536000'], $robots->headers->all(strtolower(self::HEADER)));
    }

    /**
     * 🛑 Every other answer from the host too: a download, a search, the
     * limiter's 429. Only the page and generated-file controllers set it,
     * so a reader whose first request was one of these did not learn the
     * policy (RM-807, B22-11). And none of them over plain HTTP.
     */
    public function test_a_download_a_search_and_a_429_carry_it_and_plain_http_does_not(): void
    {
        $this->policy(31_536_000);

        foreach (['/_/downloads/en/latest/pdf', '/_/search?q=guide', '/_/addons?path=%2Fen%2Flatest%2F'] as $path) {
            $this->assertSame(['max-age=31536000'], $this->getExactly("https://{$this->host}{$path}")->headers->all(strtolower(self::HEADER)), $path);
            $this->assertFalse($this->getExactly("http://{$this->host}{$path}")->headers->has(self::HEADER), $path.' over HTTP');
        }

        $source = '198.51.100.'.random_int(1, 254);

        for ($i = 0; $i <= PenaltyBox::FREE_PER_MINUTE; $i++) {
            app(PenaltyBox::class)->record(LimiterAddress::of($source));
        }

        $held = TestResponse::fromBaseResponse($this->app->handle(Request::create("https://{$this->host}/_/search?q=guide", 'GET', server: ['REMOTE_ADDR' => $source])));

        $held->assertStatus(429);
        $this->assertSame(['max-age=31536000'], $held->headers->all(strtolower(self::HEADER)), 'the 429');
    }

    /** RFC 6797 §7.2: never over plain HTTP, where anyone on the path could forge it. */
    public function test_a_plain_http_request_carries_none(): void
    {
        $this->policy(31_536_000);

        $response = $this->getExactly("http://{$this->host}/en/latest/index.html");

        $response->assertOk();
        $this->assertFalse($response->headers->has(self::HEADER));
    }

    /** 🛑 §8.10.19: off by default, and off is no header — not `max-age=0`. */
    public function test_a_domain_without_a_policy_carries_none(): void
    {
        $response = $this->getExactly("https://{$this->host}/en/latest/index.html");

        $response->assertOk();
        $this->assertFalse($response->headers->has(self::HEADER));
    }

    /** The flags render as `doctor` reports them: one renderer for both. */
    public function test_the_flags_render_once_and_in_order(): void
    {
        $this->policy(63_072_000, includeSubdomains: true, preload: true);

        $response = $this->getExactly("https://{$this->host}/en/latest/index.html");

        $this->assertSame(['max-age=63072000; includeSubDomains; preload'], $response->headers->all(strtolower(self::HEADER)));
        $this->assertSame('max-age=63072000; includeSubDomains; preload', HstsPolicy::headerFor(63_072_000, true, true));
        $this->assertNull(HstsPolicy::headerFor(null, true, true), 'no max-age, no policy, whatever the flags say');
    }

    /** nginx drops it on the internal redirect unless told to keep it. */
    public function test_the_handoff_preserves_it_and_nginx_re_emits_it(): void
    {
        $this->assertContains(self::HEADER, ArtifactHandoff::PRESERVED_HEADERS);
        $this->assertContains(self::HEADER, ArtifactHandoff::NGINX_REEMITTED_HEADERS);
    }

    // ------------------------------------------------------------------ helpers

    private function policy(int $maxAge, bool $includeSubdomains = false, bool $preload = false): void
    {
        DB::table('domains')->where('id', $this->domainId)->update([
            'hsts_max_age' => $maxAge,
            'hsts_include_subdomains' => $includeSubdomains,
            'hsts_preload' => $preload,
        ]);
    }

    private function customDomain(string $host): string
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

        return $domainId;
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

    /**
     * Through the kernel directly, as DocumentServingTest explains.
     *
     * @return TestResponse<Response>
     */
    private function getExactly(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));
    }
}
