<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\OpenApi;

use App\Auth\OrganisationContext;
use App\Projects\ApiReferenceSettings;
use App\Projects\TryItOutOrigins;
use App\Serving\DocumentationPolicy;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.23.7: "Swagger UI's "Try it out" MUST be off by default … A project
 * administrator MAY enable it per reference, with an allowlist of at most ten
 * exact `https://` origins that become that page's `connect-src` additions.
 * 🛑 The allowlist is server-side state. It is never read from the
 * document's `servers` … and it MUST refuse the installation's own origins".
 */
final class TryItOutOriginsTest extends TestCase
{
    use CommitsSearchDocuments;

    private OrganisationContext $context;

    private SearchFixture $fixture;

    private string $component;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->fixture = $this->searchFixture('tryitout');

        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, [
            'openapi/api.yaml' => "openapi: 3.1.0\ninfo: {title: Try, version: '1'}\nservers:\n  - url: https://api.example.com/v1\n  - url: http://insecure.example.com\npaths:\n  /a:\n    get:\n      operationId: getA\n      responses: {}\n",
        ]);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);

        $this->component = Uuid::toText((string) DB::table('builds')
            ->where('project_version_id', $version->id)
            ->value('component_id'));
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function refused(): iterable
    {
        yield 'http' => ['http://api.example.com', 'only https'];
        yield 'a wildcard' => ['https://*.example.com', 'no wildcards'];
        yield 'a path' => ['https://api.example.com/v1', 'no path'];
        yield 'an IPv4 literal' => ['https://203.0.113.7', 'not an IP address'];
        yield 'an IPv6 literal' => ['https://[2001:db8::1]', 'not an IP address'];
        yield 'user info' => ['https://user:pass@api.example.com', 'user name or password'];
        yield 'a query' => ['https://api.example.com?x=1', 'no path'];
        yield 'not an address' => ['api.example.com', 'not an absolute address'];
    }

    #[DataProvider('refused')]
    public function test_the_grammar_refuses(string $origin, string $reason): void
    {
        try {
            TryItOutOrigins::from([$origin]);
        } catch (\InvalidArgumentException $refused) {
            $this->assertStringContainsString($reason, $refused->getMessage());

            return;
        }

        $this->fail("[{$origin}] was accepted.");
    }

    public function test_an_origin_is_written_back_in_one_canonical_form(): void
    {
        $this->assertSame(
            ['https://api.example.com', 'https://api.example.com:8443'],
            TryItOutOrigins::from(['HTTPS://API.Example.com/', 'https://api.example.com:443', 'https://api.example.com:8443'])->origins,
        );
    }

    public function test_more_than_ten_are_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        TryItOutOrigins::from(array_map(static fn (int $i): string => "https://api{$i}.example.com", range(1, 11)));
    }

    /** 🛑 The installation's own hosts: the dashboard, every documentation host, the asset host. */
    public function test_the_installations_own_origins_are_refused(): void
    {
        $origins = config('docup.origins');
        $this->assertIsArray($origins);

        /*
         * And the two that no apex suffix covers (RM-770, B59-3): a verified
         * custom domain outside both apexes, which only the domains lookup
         * refuses, and a host under the preview apex.
         */
        $custom = 'docs.customer-'.bin2hex(random_bytes(3)).'.example';
        DB::table('domains')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->fixture->organisation->id,
            'host' => $custom,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        config()->set('docup.origins.preview', 'preview.docup-tryitout.test');

        foreach ([
            'https://'.$origins['app'],
            'https://'.$origins['assets'],
            'https://'.$this->fixture->host,
            'https://another-project.'.$origins['docs'],
            'https://'.$custom,
            'https://pr-12.preview.docup-tryitout.test',
        ] as $own) {
            try {
                TryItOutOrigins::from([$own]);
                $this->fail("[{$own}] was accepted.");
            } catch (\InvalidArgumentException $refused) {
                $this->assertStringContainsString("installation's own address", $refused->getMessage());
            }
        }
    }

    /**
     * Off by default, and once allowed, the page's `connect-src` names
     * exactly the allowed origin; the document's `servers` are suggestions
     * and allow nothing by themselves.
     */
    public function test_the_page_policy_names_exactly_the_allowed_origins(): void
    {
        $policy = fn (): string => (string) $this->read('/en/v1/openapi/api/')->headers->get(DocumentationPolicy::HEADER);

        $this->assertStringContainsString("connect-src 'self';", $policy(), 'off by default, whatever the document names');

        $this->context->for($this->fixture->project->organisation_id);
        $settings = app(ApiReferenceSettings::class);
        $this->assertSame(['https://api.example.com'], $settings->references($this->fixture->project)[0]['servers'], 'only the https server is suggested');
        $settings->setTryItOut($this->fixture->project, Uuid::toBytes($this->component), 'api', ['https://api.example.com'], null);

        $this->assertStringContainsString("connect-src 'self' https://api.example.com;", $policy());
        $this->assertSame(['https://api.example.com'], $this->payload()['openapi']['references']['api']['try_it_out_origins']);

        $this->context->for($this->fixture->project->organisation_id);
        $settings->setTryItOut($this->fixture->project, Uuid::toBytes($this->component), 'api', [], null);

        $this->assertStringContainsString("connect-src 'self';", $policy(), 'an empty list turns it off');
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $payload = json_decode((string) $this->read('/_/addons', ['path' => '/en/v1/openapi/api/'])->getContent(), true);
        $this->assertIsArray($payload);

        /** @var array<string, mixed> */
        return $payload;
    }

    /**
     * @param  array<string, string>  $parameters
     * @return TestResponse<Response>
     */
    private function read(string $path, array $parameters = []): TestResponse
    {
        $this->context->forget();

        $request = Request::create('https://'.$this->fixture->host.$path, 'GET', $parameters, [], [], ['REMOTE_ADDR' => '127.0.0.1']);

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }
}
