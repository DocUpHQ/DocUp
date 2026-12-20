<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Egress;

use App\Egress\MeilisearchTransport;
use App\Search\SearchRefused;
use App\Search\SearchRejection;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\LoopbackHttpServer;
use Tests\TestCase;

/**
 * 🛑 §8.11's engine transport, against a real listener.
 *
 * It is DocUp's one route to the search engine. It speaks only the
 * community endpoints this installation calls, never follows a redirect,
 * caps what it reads, and gives up in a time a reader can wait for. Each of
 * those is asserted here at its edge. A transport that quietly widened any
 * of them would still pass every search test, because those use a fake
 * transport.
 *
 * The listener is PHP's built-in server, started per test so that a request
 * one test leaves stalled cannot hold up the next.
 */
final class MeilisearchTransportTest extends TestCase
{
    /** Exactly the transport's response cap: `MAX_RESPONSE_BYTES`. */
    private const int CAP = 8 * 1024 * 1024;

    private ?LoopbackHttpServer $server = null;

    /** Where the listener writes each request line it receives. */
    private string $requests = '';

    protected function tearDown(): void
    {
        $this->server?->stop();

        if ($this->requests !== '') {
            @unlink($this->requests);
        }

        parent::tearDown();
    }

    // ------------------------------------------------- the endpoint list

    /** Each endpoint the installation calls is permitted, in any case of method. */
    public function test_each_community_endpoint_is_permitted(): void
    {
        $permitted = [
            ['GET', '/health'],
            ['get', '/health'],
            ['POST', '/indexes'],
            ['GET', '/indexes/docup_search-1'],
            ['PATCH', '/indexes/docs/settings'],
            ['GET', '/indexes/docs/settings/filterable-attributes'],
            ['POST', '/indexes/docs/documents'],
            ['PUT', '/indexes/docs/documents'],
            ['POST', '/indexes/docs/documents/delete'],
            ['GET', '/indexes/docs/stats'],
            ['POST', '/indexes/docs/search'],
            ['GET', '/tasks/42'],
        ];

        foreach ($permitted as [$method, $path]) {
            $this->assertTrue(MeilisearchTransport::permits($method, $path), $method.' '.$path);
        }
    }

    /**
     * 🛑 And nothing near one: another method, a longer or shorter path, an
     * index or task id outside its alphabet, or an endpoint the engine has
     * but this installation never calls (its keys, its federation).
     */
    public function test_nothing_near_a_community_endpoint_is_permitted(): void
    {
        $refused = [
            ['POST', '/health'],
            ['GET', '/health/'],
            ['GET', '/healthz'],
            ['GET', 'x/health'],
            ['GET', "/health\n"],
            ['DELETE', '/indexes/docs'],
            ['GET', '/indexes/'],
            ['GET', '/indexes/do.cs'],
            ['GET', '/indexes/do/cs'],
            ['GET', '/indexes/docs/settings/'],
            ['GET', '/tasks/'],
            ['GET', '/tasks/4a'],
            ['GET', '/keys'],
            ['POST', '/multi-search'],
        ];

        foreach ($refused as [$method, $path]) {
            $this->assertFalse(MeilisearchTransport::permits($method, $path), $method.' '.json_encode($path));
        }
    }

    // ------------------------------------------------- the engine address

    /** Only an http or https URL with a host names an engine. */
    public function test_only_an_http_url_with_a_host_names_an_engine(): void
    {
        $configured = [
            'https://search.internal' => true,
            ' HTTP://search.internal:7700/ignored ' => true,
            'http://search.internal' => true,
            'ftp://search.internal' => false,
            'mailto:search@internal' => false,
            'http:search' => false,
            'http://' => false,
            '   ' => false,
            '' => false,
        ];

        foreach ($configured as $url => $names) {
            config(['docup.search.meilisearch.url' => $url]);
            $this->assertSame($names, app(MeilisearchTransport::class)->isConfigured(), (string) json_encode($url));
        }

        config(['docup.search.meilisearch.url' => 7700]);
        $this->assertFalse(app(MeilisearchTransport::class)->isConfigured(), 'a URL that is not a string');

        config(['docup.search.meilisearch.url' => null]);
        $this->assertFalse(app(MeilisearchTransport::class)->isConfigured(), 'no URL');
    }

    /**
     * The engine is reached at the URL's scheme, host and port, and nothing
     * else in it: the path is dropped, and so is the whitespace an
     * environment file leaves around a value.
     */
    public function test_the_engine_is_reached_at_the_urls_origin_alone(): void
    {
        $this->serve();
        config(['docup.search.meilisearch.url' => ' HTTP://127.0.0.1:'.$this->server()->port().'/somewhere/else ']);

        $this->assertSame('GET', $this->send('GET', '/health')['body']['method'] ?? null);
    }

    // ------------------------------------------------- refused before a request

    /** 🛑 Each refusal is made before a request leaves, so none reaches the listener. */
    public function test_a_request_the_transport_will_not_make_is_refused_before_it_leaves(): void
    {
        $this->serve();

        $refusals = [
            'a method it does not speak' => [['TRACE', '/health', null], SearchRejection::EngineRefused, ['method' => 'TRACE']],
            'a path with no leading slash' => [['GET', 'health', null], SearchRejection::EngineRefused, ['reason' => 'path is not origin-relative']],
            'a protocol-relative path' => [['GET', '//127.0.0.1/health', null], SearchRejection::EngineRefused, ['reason' => 'path is not origin-relative']],
            'a path that climbs' => [['GET', '/indexes/../health', null], SearchRejection::EngineRefused, ['reason' => 'path is not origin-relative']],
            'an endpoint it never calls' => [['GET', '/keys', null], SearchRejection::EngineRefused, ['reason' => 'not a community endpoint this installation calls']],
            'a search across instances' => [['POST', '/indexes/docs/search', ['q' => 'x', 'useNetwork' => true]], SearchRejection::EngineRefused, ['reason' => 'a search parameter that reaches past this instance']],
            'a federated search' => [['POST', '/indexes/docs/search', ['q' => 'x', 'federationOptions' => []]], SearchRejection::EngineRefused, ['reason' => 'a search parameter that reaches past this instance']],
            'a payload JSON cannot carry' => [['POST', '/indexes/docs/search', ['q' => "\xB1\x31"]], SearchRejection::EngineRefused, ['reason' => 'payload could not be encoded']],
        ];

        foreach ($refusals as $case => [[$method, $path, $payload], $rejection, $context]) {
            $refused = $this->refusal(fn (): array => $this->send($method, $path, $payload));

            $this->assertSame($rejection, $refused->rejection, $case);
            $this->assertSame($context, $refused->context, $case);
        }

        $this->assertSame('', (string) file_get_contents($this->requests), '🛑 no refused request reached the listener');
    }

    /** With no engine configured, nothing is sent and the refusal says why. */
    public function test_no_engine_configured_is_unreachable(): void
    {
        config(['docup.search.meilisearch.url' => '']);

        $refused = $this->refusal(fn (): array => app(MeilisearchTransport::class)->send('GET', '/health'));

        $this->assertSame(SearchRejection::EngineUnreachable, $refused->rejection);
        $this->assertSame(['reason' => 'no engine address configured'], $refused->context);
    }

    // ------------------------------------------------- what is sent

    /**
     * The request carries the method, JSON both ways, the payload exactly as
     * JSON encodes it unescaped, and the key as a bearer token, trimmed.
     */
    public function test_a_request_carries_its_method_payload_and_key(): void
    {
        $this->serve();
        config(['docup.search.meilisearch.key' => "  admin-key \n"]);

        $sent = $this->send('PUT', '/indexes/echo/documents', ['q' => 'café/menu'])['body'];

        $this->assertSame('PUT', $sent['method'] ?? null);
        $this->assertSame('{"q":"café/menu"}', $sent['body'] ?? null);
        $this->assertSame('application/json', $sent['accept'] ?? null);
        $this->assertSame('application/json', $sent['content-type'] ?? null);
        $this->assertSame('Bearer admin-key', $sent['authorization'] ?? null);

        $read = $this->send('get', '/health')['body'];

        $this->assertSame('GET', $read['method'] ?? null, 'the method is spoken in upper case');
        $this->assertSame('', $read['body'] ?? null, 'a read carries no body');
    }

    /** An engine that needs no key is sent none, not an empty bearer token. */
    public function test_no_key_is_sent_when_none_is_configured(): void
    {
        $this->serve();

        $keys = ['empty' => '', 'blank' => '   ', 'not a string' => 1234];

        foreach ($keys as $case => $key) {
            config(['docup.search.meilisearch.key' => $key]);
            $this->assertNull($this->send('GET', '/health')['body']['authorization'] ?? null, $case);
        }
    }

    // ------------------------------------------------- what is read back

    /** The engine's status is passed back as it came, with its JSON body. */
    public function test_the_engines_status_and_json_come_back_as_they_were_sent(): void
    {
        $this->serve();

        $this->assertSame(['status' => 503, 'body' => ['task' => 503]], $this->send('GET', '/tasks/503'));
        $this->assertSame(['status' => 202, 'body' => ['task' => 202]], $this->send('GET', '/tasks/202'));
    }

    /** 🛑 A redirect is returned as it came, never followed to wherever it points. */
    public function test_a_redirect_is_never_followed(): void
    {
        $this->serve();

        $this->assertSame(['status' => 302, 'body' => []], $this->send('GET', '/indexes/moved/stats'));
    }

    /** A body that is not a JSON object or array reads as an empty one. */
    public function test_a_body_that_is_not_json_structure_reads_as_empty(): void
    {
        $this->serve();

        $this->assertSame(['status' => 200, 'body' => []], $this->send('GET', '/indexes/text/stats'));
        $this->assertSame(['status' => 200, 'body' => []], $this->send('GET', '/indexes/scalar/stats'));
        $this->assertSame(['status' => 204, 'body' => []], $this->send('GET', '/indexes/empty/stats'));
    }

    /** JSON is read to a depth of 64: 63 nested arrays parse, and 64 read as empty. */
    public function test_json_is_read_to_a_fixed_depth(): void
    {
        $this->serve();

        $this->assertNotSame([], $this->send('GET', '/indexes/deep63/stats')['body']);
        $this->assertSame([], $this->send('GET', '/indexes/deep64/stats')['body']);
    }

    /** 🛑 A response of exactly the cap is read; one byte more is refused mid-transfer. */
    public function test_the_response_cap_holds_to_the_byte(): void
    {
        $this->serve();

        $this->assertSame(200, $this->send('GET', '/indexes/capped/stats')['status']);

        $refused = $this->refusal(fn (): array => $this->send('GET', '/indexes/over/stats'));

        $this->assertSame(SearchRejection::EngineRefused, $refused->rejection);
        $this->assertSame(['reason' => 'response exceeded the byte cap'], $refused->context);
    }

    // ------------------------------------------------- an engine that is not there

    /** Nothing listening is unreachable, with curl's reason kept for the log. */
    public function test_an_engine_that_is_not_listening_is_unreachable(): void
    {
        $gone = (new LoopbackHttpServer('<?php'))->start();
        $gone->stop();
        config(['docup.search.meilisearch.url' => $gone->origin()]);

        $refused = $this->refusal(fn (): array => app(MeilisearchTransport::class)->send('GET', '/health'));

        $this->assertSame(SearchRejection::EngineUnreachable, $refused->rejection);
        $this->assertGreaterThan(0, $refused->context['curl'] ?? 0);
    }

    /**
     * 🛑 An engine that answers its headers and then stalls is unreachable
     * once the timeout passes. It has a status by then, so the transport must
     * not take a status for an answer.
     */
    public function test_an_engine_that_stalls_after_its_headers_is_unreachable(): void
    {
        $this->serve();
        config(['docup.search.meilisearch.timeout_seconds' => 1]);

        $refused = $this->refusal(fn (): array => $this->send('GET', '/indexes/stall/stats'));

        $this->assertSame(SearchRejection::EngineUnreachable, $refused->rejection);
    }

    /**
     * 🛑 A configured timeout of zero is clamped to a second, not taken as
     * curl's "wait forever": a reader's search must not hang on the engine.
     * The engine answers after two seconds, so a refusal well before then is
     * the one-second clock and not a slower one that happened to lose.
     */
    #[Group('timing')]
    public function test_a_timeout_of_zero_is_clamped_to_one_second(): void
    {
        $this->serve();
        config(['docup.search.meilisearch.timeout_seconds' => 0]);

        $started = hrtime(true);
        $refused = $this->refusal(fn (): array => $this->send('GET', '/indexes/slow/stats'));
        $seconds = (hrtime(true) - $started) / 1e9;

        $this->assertSame(SearchRejection::EngineUnreachable, $refused->rejection);
        $this->assertLessThan(1.8, $seconds, 'one second, not two');
    }

    // ------------------------------------------------- the listener

    /**
     * Start the listener, and point the transport at it.
     *
     * Each route answers one of the cases above. The engine's own endpoints
     * are the only paths the transport will call, so the cases are told
     * apart by the index name.
     */
    private function serve(): void
    {
        $cap = self::CAP;
        $this->requests = (string) tempnam(sys_get_temp_dir(), 'docup-meili');
        $requests = var_export($this->requests, true);

        $this->server = (new LoopbackHttpServer(<<<PHP
            <?php
            \$path = (string) parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
            file_put_contents({$requests}, \$_SERVER['REQUEST_METHOD'].' '.\$path."\\n", FILE_APPEND);
            \$nested = static function (int \$levels): string {
                \$value = [1];
                for (\$i = 1; \$i < \$levels; \$i++) {
                    \$value = [\$value];
                }
                return (string) json_encode(\$value);
            };

            if (\$path === '/health' || \$path === '/indexes/echo/documents') {
                \$headers = array_change_key_case(getallheaders(), CASE_LOWER);
                header('Content-Type: application/json');
                echo json_encode([
                    'method' => \$_SERVER['REQUEST_METHOD'],
                    'body' => file_get_contents('php://input'),
                    'accept' => \$headers['accept'] ?? null,
                    'content-type' => \$headers['content-type'] ?? null,
                    'authorization' => \$headers['authorization'] ?? null,
                ]);
                return;
            }

            if (preg_match('#^/tasks/([0-9]+)\$#', \$path, \$m) === 1) {
                http_response_code((int) \$m[1]);
                echo json_encode(['task' => (int) \$m[1]]);
                return;
            }

            switch (\$path) {
                case '/indexes/moved/stats':
                    header('Location: /health', true, 302);
                    return;
                case '/indexes/text/stats':
                    echo 'not json';
                    return;
                case '/indexes/scalar/stats':
                    echo '42';
                    return;
                case '/indexes/empty/stats':
                    http_response_code(204);
                    return;
                case '/indexes/deep63/stats':
                    echo \$nested(63);
                    return;
                case '/indexes/deep64/stats':
                    echo \$nested(64);
                    return;
                case '/indexes/capped/stats':
                    echo str_repeat('x', {$cap});
                    return;
                case '/indexes/over/stats':
                    echo str_repeat('x', {$cap} + 1);
                    return;
                case '/indexes/stall/stats':
                    echo '[';
                    flush();
                    sleep(2);
                    echo ']';
                    return;
                case '/indexes/slow/stats':
                    sleep(2);
                    echo '[]';
                    return;
            }

            http_response_code(404);
            PHP))->start();

        config(['docup.search.meilisearch.url' => $this->server->origin()]);
    }

    private function server(): LoopbackHttpServer
    {
        $this->assertNotNull($this->server);

        return $this->server;
    }

    /**
     * One request through the transport. Impure: each call is a request, so
     * two identical calls may answer differently.
     *
     * @phpstan-impure
     *
     * @param  array<string, mixed>|null  $payload
     * @return array{status: int, body: array<mixed>}
     */
    private function send(string $method, string $path, ?array $payload = null): array
    {
        return app(MeilisearchTransport::class)->send($method, $path, $payload);
    }

    /** @param  \Closure(): mixed  $attempt */
    private function refusal(\Closure $attempt): SearchRefused
    {
        try {
            $attempt();
        } catch (SearchRefused $refused) {
            return $refused;
        }

        $this->fail('the transport did not refuse');
    }
}
