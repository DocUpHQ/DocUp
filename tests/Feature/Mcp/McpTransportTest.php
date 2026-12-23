<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Mcp\Protocol;
use App\Models\Organisation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.24.2 and §8.24.3: the MCP endpoint's transport, refusal by refusal.
 *
 * Each case sends raw bytes and headers, as a client would, rather than going
 * through a helper that would fill in what a hostile client leaves out.
 */
final class McpTransportTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['docup.mcp.enabled' => true, 'docup.mcp.anonymous' => true, 'docup.mcp.origins' => ['https://agent.example.test']]);

        $this->organisation = Organisation::query()->create(['name' => 'Agents Co', 'slug' => 'agents-'.bin2hex(random_bytes(3))]);
        $this->organisation->forceFill(['agent_access' => 'opt_out'])->save();
    }

    public function test_a_2026_client_discovers_the_server_with_no_session(): void
    {
        $response = $this->modern('server/discover');

        $response->assertOk();
        $this->assertSame(Protocol::REVISIONS, $response->json('result.supportedVersions'));
        $this->assertSame(['tools' => ['listChanged' => false], 'resources' => ['subscribe' => false, 'listChanged' => false]], $response->json('result.capabilities'));
        $this->assertSame('complete', $response->json('result.resultType'));
        $this->assertSame('public', $response->json('result.cacheScope'));
        $this->assertStringContainsString('data', (string) $response->json('result.instructions'));
        $this->assertFalse($response->headers->has('Mcp-Session-Id'), 'stateless: no session is ever issued');
        $this->assertSame('DocUp', $response->json('result._meta.'.str_replace('.', '\\.', Protocol::META_SERVER_INFO).'.name') ?? $response->json('result.serverInfo.name'));
    }

    public function test_a_2025_client_initialises_without_a_session_and_lists_tools(): void
    {
        $initialise = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => Protocol::COMPATIBLE, 'capabilities' => [], 'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]]);

        $initialise->assertOk();
        $this->assertSame(Protocol::COMPATIBLE, $initialise->json('result.protocolVersion'));
        $this->assertFalse($initialise->headers->has('Mcp-Session-Id'));

        $this->assertSame(202, $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], [Protocol::HEADER_VERSION => Protocol::COMPATIBLE])->getStatusCode());

        $list = $this->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], [Protocol::HEADER_VERSION => Protocol::COMPATIBLE]);
        $list->assertOk();
        $this->assertIsArray($list->json('result.tools'));
        $this->assertNull($list->json('result.resultType'), '2025-11-25 results are not stamped');
    }

    public function test_any_other_revision_is_unsupported(): void
    {
        $legacy = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
        $this->assertSame(Protocol::UNSUPPORTED_PROTOCOL_VERSION, $legacy->json('error.code'));

        $future = $this->modern('tools/list', version: '2027-01-01');
        $this->assertSame(400, $future->getStatusCode());
        $this->assertSame(Protocol::UNSUPPORTED_PROTOCOL_VERSION, $future->json('error.code'));
        $this->assertSame(Protocol::REVISIONS, $future->json('error.data.supported'));

        $bare = $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $this->assertSame(Protocol::UNSUPPORTED_PROTOCOL_VERSION, $bare->json('error.code'), 'no revision named at all');
    }

    public function test_headers_that_disagree_with_the_body_are_a_header_mismatch(): void
    {
        $method = $this->modern('tools/list', headers: [Protocol::HEADER_METHOD => 'resources/list']);
        $this->assertSame(Protocol::HEADER_MISMATCH, $method->json('error.code'));

        $version = $this->modern('tools/list', headers: [Protocol::HEADER_VERSION => Protocol::COMPATIBLE]);
        $this->assertSame(Protocol::HEADER_MISMATCH, $version->json('error.code'));

        $name = $this->modern('tools/call', ['name' => 'search', 'arguments' => []], headers: [Protocol::HEADER_NAME => 'fetch']);
        $this->assertSame(Protocol::HEADER_MISMATCH, $name->json('error.code'));

        $wrapped = $this->modern('tools/call', ['name' => 'search', 'arguments' => []], headers: [Protocol::HEADER_NAME => '=?base64?'.base64_encode('search').'?=']);
        $this->assertNotSame(Protocol::HEADER_MISMATCH, $wrapped->json('error.code'), 'a Base64-wrapped name is decoded before comparing');
    }

    public function test_a_batch_is_refused(): void
    {
        $response = $this->raw((string) json_encode([['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping']]));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(Protocol::INVALID_REQUEST, $response->json('error.code'));
    }

    public function test_a_body_over_64_kib_is_refused_before_it_is_read(): void
    {
        $body = (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['pad' => str_repeat('x', 65 * 1024)]]);

        $response = $this->raw($body);

        $this->assertSame(413, $response->getStatusCode());
        $this->assertSame('mcp.body_too_large', $response->json('error'));
    }

    public function test_get_is_405(): void
    {
        $response = $this->call('GET', $this->url());

        $this->assertSame(405, $response->getStatusCode());
        $this->assertSame('POST', $response->headers->get('Allow'));
    }

    /** 🛑 mcp-001: a dashboard or documentation cookie is not a credential here. */
    public function test_a_cookie_without_a_bearer_token_is_refused(): void
    {
        config(['docup.mcp.anonymous' => false]);

        $response = $this->call('POST', $this->url(), [], ['docup_session' => 'stolen', '__Host-docup_reader' => 'stolen'], [], $this->server(), $this->body('server/discover'));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertSame(AbuseCorpus::expect('mcp-001'), $response->json('error'));
        $this->assertStringContainsString(
            '/.well-known/oauth-protected-resource/mcp/'.$this->organisation->slug.'"',
            (string) $response->headers->get('WWW-Authenticate'),
        );
        $this->assertStringContainsString('scope="docs:read"', (string) $response->headers->get('WWW-Authenticate'));
    }

    /** 🛑 mcp-002: a credential in the query string is refused, whatever it is. */
    public function test_a_token_in_the_query_string_is_refused(): void
    {
        $response = $this->call('POST', $this->url().'?access_token=abc', [], [], [], $this->server(), $this->body('server/discover'));

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(AbuseCorpus::expect('mcp-002'), $response->json('error'));
    }

    /** 🛑 mcp-003: a page on another origin cannot drive the endpoint from a browser. */
    public function test_an_unlisted_origin_is_refused_and_a_listed_one_gets_cors_naming_it_alone(): void
    {
        $foreign = $this->call('POST', $this->url(), [], [], [], $this->server(['HTTP_ORIGIN' => 'https://evil.example.test']), $this->body('server/discover'));

        $this->assertSame(403, $foreign->getStatusCode());
        $this->assertSame(AbuseCorpus::expect('mcp-003'), $foreign->json('error'));
        $this->assertNull($foreign->headers->get('Access-Control-Allow-Origin'));

        $listed = $this->call('POST', $this->url(), [], [], [], $this->server(['HTTP_ORIGIN' => 'https://agent.example.test']), $this->body('server/discover'));
        $listed->assertOk();
        $this->assertSame('https://agent.example.test', $listed->headers->get('Access-Control-Allow-Origin'));

        $preflight = $this->call('OPTIONS', $this->url(), [], [], [], $this->server(['HTTP_ORIGIN' => 'https://agent.example.test']));
        $this->assertSame(204, $preflight->getStatusCode());
        $this->assertStringContainsString('Authorization', (string) $preflight->headers->get('Access-Control-Allow-Headers'));
    }

    public function test_an_unknown_bearer_token_is_invalid(): void
    {
        $response = $this->call('POST', $this->url(), [], [], [], $this->server(['HTTP_AUTHORIZATION' => 'Bearer nobody-issued-this']), $this->body('server/discover'));

        $this->assertSame(401, $response->getStatusCode());
        $this->assertStringContainsString('error="invalid_token"', (string) $response->headers->get('WWW-Authenticate'));
    }

    /** 🛑 §8.24.2: disabled answers exactly as an unknown organisation does. */
    public function test_a_disabled_endpoint_cannot_be_told_from_an_unknown_one(): void
    {
        $unknown = $this->call('POST', '/mcp/no-such-organisation', [], [], [], $this->server(), $this->body('server/discover'));

        $this->organisation->forceFill(['agent_access' => 'off'])->save();
        $off = $this->call('POST', $this->url(), [], [], [], $this->server(), $this->body('server/discover'));

        $this->organisation->forceFill(['agent_access' => 'opt_in'])->save();
        config(['docup.mcp.enabled' => false]);
        $installationOff = $this->call('POST', $this->url(), [], [], [], $this->server(), $this->body('server/discover'));

        foreach ([$off, $installationOff] as $response) {
            $this->assertSame($unknown->getStatusCode(), $response->getStatusCode());
            $this->assertSame($unknown->getContent(), $response->getContent());
            $this->assertSame($unknown->headers->get('Content-Type'), $response->headers->get('Content-Type'));
        }

        $this->assertSame(404, $unknown->getStatusCode());
    }

    /**
     * A 2026-07-28 request, its headers filled in as a conforming client
     * would; `$headers` overrides any of them.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function modern(string $method, array $params = [], string $version = Protocol::LATEST, array $headers = []): TestResponse
    {
        $params['_meta'] = [Protocol::META_PROTOCOL_VERSION => $version];
        $name = Protocol::nameFor($method, $params);

        return $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], [
            Protocol::HEADER_VERSION => $version,
            Protocol::HEADER_METHOD => $method,
            ...($name === null ? [] : [Protocol::HEADER_NAME => $name]),
            ...$headers,
        ]);
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function send(array $message, array $headers = []): TestResponse
    {
        $server = [];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->call('POST', $this->url(), [], [], [], $this->server($server), (string) json_encode($message));
    }

    /** @return TestResponse<Response> */
    private function raw(string $body): TestResponse
    {
        return $this->call('POST', $this->url(), [], [], [], $this->server(), $body);
    }

    private function body(string $method): string
    {
        return (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => ['_meta' => [Protocol::META_PROTOCOL_VERSION => Protocol::LATEST]]]);
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function server(array $extra = []): array
    {
        return [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json, text/event-stream',
            'HTTP_MCP_PROTOCOL_VERSION' => Protocol::LATEST,
            'HTTP_MCP_METHOD' => 'server/discover',
            ...$extra,
        ];
    }

    private function url(): string
    {
        return '/mcp/'.$this->organisation->slug;
    }
}
