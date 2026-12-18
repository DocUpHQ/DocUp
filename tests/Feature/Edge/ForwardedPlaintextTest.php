<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Edge;

use App\Http\Middleware\RedirectForwardedPlaintext;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * RM-311: a TLS terminator in front sends plain HTTP with `X-Forwarded-Proto`.
 * The edge hands such a request to the application, and this is the
 * application's half of §8.10.18's redirect.
 *
 * The hosts are real-looking names on purpose: `.localhost` is exempt, and a
 * test on the test suite's own hosts would pass with the redirect gone.
 */
final class ForwardedPlaintextTest extends TestCase
{
    private const string TERMINATOR = '172.18.0.5';

    private const string STRANGER = '203.0.113.7';

    private const string TRUSTED = '172.18.0.0/16';

    public function test_a_trusted_terminator_that_says_https_is_served(): void
    {
        foreach (['https', 'HTTPS', 'https, http', 'on'] as $proto) {
            $this->assertServed(
                $this->pass($this->request('http://docs.example.net/en/latest/', self::TERMINATOR, $proto)),
                'a trusted terminator saying '.json_encode($proto).' was redirected: the tunnel would loop',
            );
        }
    }

    public function test_a_stranger_cannot_switch_the_redirect_off_with_the_header(): void
    {
        $this->assertSame('308', AbuseCorpus::expect('header-010'));

        $response = $this->pass($this->request('http://docs.example.net/en/latest/?q=1', self::STRANGER, 'https'));

        $this->assertSame(308, $response->getStatusCode(), '🛑 §8.10.18: an untrusted peer turned the HTTPS redirect off with a header');
        $this->assertSame('https://docs.example.net/en/latest/?q=1', $response->headers->get('Location'));
    }

    public function test_nothing_is_trusted_when_nothing_is_configured(): void
    {
        $response = $this->pass($this->request('http://docs.example.net/', self::TERMINATOR, 'https'), trusted: '');

        $this->assertSame(308, $response->getStatusCode(), 'an empty DOCUP_TRUSTED_PROXIES trusted the peer');
    }

    public function test_a_trusted_terminator_that_says_http_is_redirected(): void
    {
        $response = $this->pass($this->request('http://docup.example.com/login', self::TERMINATOR, 'http'));

        $this->assertSame(308, $response->getStatusCode(), 'a reader who came in over plain HTTP was served it');
        $this->assertSame('https://docup.example.com/login', $response->headers->get('Location'));
    }

    public function test_the_edges_exemptions_hold(): void
    {
        $exempt = [
            'http://docs.example.net/.well-known/acme-challenge/token',
            'http://docs.example.net/_/edge/tls-permission',
            'http://docs.example.net/_/health',
            'http://docup.localhost/login',
            'http://edgepub-a1.docup-docs.localhost/x',
            'http://127.0.0.1/_/x',
        ];

        foreach ($exempt as $url) {
            $this->assertServed($this->pass($this->request($url, self::STRANGER, 'http')), $url.' lost the edge\'s exemption');
        }
    }

    public function test_a_request_without_the_header_is_left_to_the_edge(): void
    {
        $request = Request::create('http://docs.example.net/x', 'GET', [], [], [], ['REMOTE_ADDR' => self::STRANGER]);

        $this->assertServed($this->pass($request), 'the application redirected a request the edge is responsible for');
    }

    public function test_the_tls_listener_is_https_whatever_the_header_says(): void
    {
        $request = $this->request('https://docs.example.net/x', self::STRANGER, 'http');

        $this->assertServed($this->pass($request), 'a request that arrived over TLS was redirected to TLS');
    }

    public function test_it_runs_on_every_request(): void
    {
        $kernel = $this->app->make(Kernel::class);
        $this->assertInstanceOf(HttpKernel::class, $kernel);

        $this->assertContains(
            RedirectForwardedPlaintext::class,
            $kernel->getGlobalMiddleware(),
            '🛑 the redirect is not global, so a route group without it serves plaintext',
        );
    }

    // ------------------------------------------------------------- fixtures

    private function request(string $url, string $peer, string $proto): Request
    {
        $request = Request::create($url, 'GET', [], [], [], ['REMOTE_ADDR' => $peer]);
        $request->headers->set('X-Forwarded-Proto', $proto);

        return $request;
    }

    private function pass(Request $request, string $trusted = self::TRUSTED): Response
    {
        Config::set('docup.edge.trusted_proxies', $trusted);

        return (new RedirectForwardedPlaintext)->handle($request, static fn (): Response => new Response('served'));
    }

    private function assertServed(Response $response, string $message): void
    {
        $this->assertSame(200, $response->getStatusCode(), $message);
        $this->assertSame('served', $response->getContent(), $message);
    }
}
