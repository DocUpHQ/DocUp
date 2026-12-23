<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Http\Middleware\AssignRequestId;
use App\Logging\StructuredLogs;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Log\Logger;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger as MonologLogger;
use Tests\TestCase;

/**
 * §15.1's identifier at the HTTP boundary.
 *
 * Driven through `$this->app->handle()` rather than `$this->get()` wherever a
 * host matters: the global middleware stack is what is under test, and the
 * test client's own host handling is not it.
 */
final class RequestIdHeaderTest extends TestCase
{
    use DatabaseTransactions;

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    public function test_every_response_names_the_request(): void
    {
        $response = $this->get('/login');

        $response->assertOk();

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{32}$/',
            (string) $response->headers->get(AssignRequestId::HEADER),
        );
    }

    /**
     * 🛑 On a documentation host too, which is why the middleware is global.
     *
     * `routes/docs.php`, `routes/edge.php` and `routes/branding.php` are
     * required OUTSIDE the `web` group, so a group registration would have
     * covered the dashboard and silently omitted every reader-facing origin.
     * Asserted on §8.10.18's ACME challenge path, which `routes/edge.php`
     * serves on a wildcard domain and which answers `no-store` — so it is both
     * outside the `web` group and outside the publicly cacheable set below.
     * A route registered here for the purpose would not do: the documentation
     * catch-all is registered first within the same domain bucket and wins.
     */
    public function test_a_documentation_host_names_the_request_as_well(): void
    {
        $host = 'unknown-project.'.$this->docsApex();

        $response = $this->app->handle(
            Request::create('http://'.$host.'/.well-known/acme-challenge/no-such-token', 'GET')
        );

        $this->assertFalse($response->headers->hasCacheControlDirective('public'));
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{32}$/',
            (string) $response->headers->get(AssignRequestId::HEADER),
            '§15.1: a reader-facing origin produced no identifier',
        );
    }

    /**
     * 🛑 ...and the documentation 404 an unknown host gets is a private
     * response, so it carries an identifier.
     *
     * This used to be the example of the opposite: §8.11.8's not-found chain
     * answered an unknown host with `max-age=15, public`, and so with no
     * identifier. S2-08 made it the same response a private
     * project's refusal is — private on both axes — because a public cache
     * class on one and not the other told anybody which hostnames were taken.
     * The identifier is now what ties a reader's report of that 404 to the
     * reason the server log keeps for it. A publicly cacheable response still
     * carries none; the test below holds that.
     */
    public function test_a_concealed_documentation_404_carries_an_identifier(): void
    {
        $response = $this->app->handle(
            Request::create('http://unknown-project.'.$this->docsApex().'/en/latest/', 'GET')
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFalse(
            $response->headers->hasCacheControlDirective('public'),
            '🛑 S2-08: an unknown host must take the cache class of a private refusal',
        );
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{32}$/',
            (string) $response->headers->get(AssignRequestId::HEADER),
            '§15.1: a private documentation response produced no identifier',
        );
    }

    /** Two requests are two units of work. */
    public function test_two_requests_are_told_apart(): void
    {
        $first = (string) $this->get('/login')->headers->get(AssignRequestId::HEADER);

        // A fresh container, which is what a second request really is: the
        // binding is `scoped`, so this is also the test that the scope resets.
        $this->refreshApplication();

        $second = (string) $this->get('/login')->headers->get(AssignRequestId::HEADER);

        $this->assertNotSame('', $first);
        $this->assertNotSame($first, $second);
    }

    /**
     * 🛑 The caller cannot choose the identifier.
     *
     * `X-Request-Id` is attacker-controlled on every public documentation host
     * (§8.1.4). Honouring it would let a caller collide with another tenant's
     * identifier deliberately, or make their own traffic unfindable by sending
     * one value for ever.
     */
    public function test_an_inbound_identifier_is_not_echoed_back_as_ours(): void
    {
        $chosen = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

        $response = $this->withHeaders([AssignRequestId::HEADER => $chosen])->get('/login');

        $this->assertNotSame(
            $chosen,
            (string) $response->headers->get(AssignRequestId::HEADER),
            '§15.1: the caller chose our identifier',
        );
    }

    /** ...and it is recorded beside ours, because an operator asks about both. */
    public function test_an_inbound_identifier_is_recorded_as_the_upstream_one(): void
    {
        /*
         * Sent through HTTP and read out of a real log channel, so it is the
         * middleware that records it: the test used to call recordUpstream()
         * itself and log into a spy, which passed with the middleware's call
         * deleted (RM-769, B58-7).
         */
        $path = sys_get_temp_dir().'/docup-upstream-'.bin2hex(random_bytes(6)).'.log';
        $logger = new Logger(new MonologLogger('probe', [new StreamHandler($path, Level::Debug)]));
        (new StructuredLogs)($logger);

        $this->app['router']->get('/_test/upstream', static function () use ($logger) {
            $logger->info('a thing happened');

            return response('logged');
        });

        try {
            $response = $this->withHeaders([AssignRequestId::HEADER => 'cdn-trace-9f3b'])->get('/_test/upstream');
            $response->assertOk();

            $line = (string) file_get_contents($path);

            $this->assertStringContainsString('"upstream_request_id":"cdn-trace-9f3b"', $line, 'the inbound identifier is not in the log line');
            $this->assertStringContainsString('"request_id":"'.$response->headers->get(AssignRequestId::HEADER).'"', $line, 'and ours is beside it');
        } finally {
            @unlink($path);
        }
    }

    /**
     * 🛑 Not on a publicly cacheable response (§9.3.2's neighbourhood).
     *
     * A shared cache stores headers with the body, so one reader's identifier
     * would be handed to every later reader of that URL and an operator would
     * chase a request that never happened.
     */
    public function test_a_publicly_cacheable_response_carries_no_identifier(): void
    {
        $this->app['router']->get('/_test/public', function () {
            return response('cacheable')->header('Cache-Control', 'public, max-age=600');
        })->middleware(AssignRequestId::class);

        $response = $this->get('/_test/public');

        $response->assertOk();
        $this->assertNull($response->headers->get(AssignRequestId::HEADER));
    }

    /** ...while a private one does, which is the direction that must not regress. */
    public function test_a_private_response_still_carries_one(): void
    {
        $this->app['router']->get('/_test/private', function () {
            return response('private')->header('Cache-Control', 'private, no-store');
        })->middleware(AssignRequestId::class);

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{32}$/',
            (string) $this->get('/_test/private')->headers->get(AssignRequestId::HEADER),
        );
    }
}
