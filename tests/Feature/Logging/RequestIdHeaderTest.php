<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Http\Middleware\AssignRequestId;
use App\Logging\RequestId;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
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
     * 🛑 ...and the one interaction worth stating plainly: most documentation
     * responses deliberately carry no identifier, because they are publicly
     * cacheable.
     *
     * §8.9.7's not-found chain answers with `max-age=15, public`. That is the
     * right answer and this is the right consequence — a shared cache would
     * otherwise hand one reader's identifier to every later reader of the URL.
     * The requests that DO carry one are the ones worth correlating: a private
     * project's response (`no-store`), the dashboard, and the API.
     */
    public function test_a_cacheable_documentation_404_is_deliberately_anonymous(): void
    {
        $response = $this->app->handle(
            Request::create('http://unknown-project.'.$this->docsApex().'/en/latest/', 'GET')
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertTrue(
            $response->headers->hasCacheControlDirective('public'),
            'if this is no longer publicly cacheable, the reasoning below needs revisiting',
        );
        $this->assertNull($response->headers->get(AssignRequestId::HEADER));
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
        $id = app(RequestId::class);
        $id->recordUpstream('cdn-trace-9f3b');

        Log::spy();
        Log::info('a thing happened');

        $this->assertSame('cdn-trace-9f3b', $id->upstream());
        $this->assertNotSame('cdn-trace-9f3b', $id->value());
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
