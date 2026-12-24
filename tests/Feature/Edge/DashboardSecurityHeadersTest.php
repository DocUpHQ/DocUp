<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Edge;

use App\Http\Middleware\DashboardSecurityHeaders;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.14.16: the dashboard sends a nonce-based CSP with `frame-ancestors
 * 'none'`, and HSTS (D1-02 and S2-21).
 *
 * Without a test pinning them, no dashboard response carried a CSP or an
 * anti-framing header, and the admin actions could be framed.
 */
final class DashboardSecurityHeadersTest extends TestCase
{
    private ?string $publicPath = null;

    /**
     * 🛑 A front-end build of this test's own, so the sign-in page renders the
     * tags whose nonce the first test asserts.
     *
     * CI's corpus job builds no front end, and without
     * `public/build/manifest.json` the layout's `@vite` throws, so the page
     * is a 500 before any header is examined. Found by that job on PR #41;
     * locally the developer's own build hid it. `withoutVite()` would hide
     * it too, by removing the very tags under test. A two-entry manifest in
     * a temporary public directory is the whole of what `@vite` reads.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->publicPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'docup-vite-'.bin2hex(random_bytes(6));
        mkdir($this->publicPath.DIRECTORY_SEPARATOR.'build', 0o755, true);

        file_put_contents($this->publicPath.DIRECTORY_SEPARATOR.'build'.DIRECTORY_SEPARATOR.'manifest.json', json_encode([
            'resources/css/app.css' => ['file' => 'assets/app.css', 'src' => 'resources/css/app.css', 'isEntry' => true],
            'resources/js/app.js' => ['file' => 'assets/app.js', 'src' => 'resources/js/app.js', 'isEntry' => true],
        ], JSON_THROW_ON_ERROR));

        $this->app->usePublicPath($this->publicPath);
    }

    protected function tearDown(): void
    {
        if ($this->publicPath !== null) {
            $manifest = $this->publicPath.DIRECTORY_SEPARATOR.'build'.DIRECTORY_SEPARATOR.'manifest.json';

            if (is_file($manifest)) {
                unlink($manifest);
            }

            if (is_dir($this->publicPath.DIRECTORY_SEPARATOR.'build')) {
                rmdir($this->publicPath.DIRECTORY_SEPARATOR.'build');
            }

            if (is_dir($this->publicPath)) {
                rmdir($this->publicPath);
            }
        }

        parent::tearDown();
    }

    /**
     * 🛑 `header-006`: the sign-in page, the one a clickjacker frames first,
     * refuses every frame, and its scripts run on a nonce alone.
     */
    public function test_a_dashboard_page_refuses_framing_and_inline_code(): void
    {
        $response = $this->get('/login');

        $response->assertOk();

        $policy = (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringContainsString(AbuseCorpus::expect('header-006'), $policy);
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertStringNotContainsString('unsafe-inline', $policy, '🛑 §8.14.16: no unsafe-inline');
        $this->assertStringNotContainsString('unsafe-eval', $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);

        $this->assertSame(1, preg_match("/script-src 'self' 'nonce-([A-Za-z0-9+\\/=_-]+)'/", $policy, $matched));
        $nonce = $matched[1] ?? '';
        $this->assertSame(1, preg_match("/style-src 'self' 'nonce-".preg_quote($nonce, '/')."'/", $policy));

        // The nonce is the one Vite stamped on the page's own tags, and those
        // tags come from this test's build, not from whatever a developer
        // last compiled.
        $content = (string) $response->getContent();
        $this->assertStringContainsString('nonce="'.$nonce.'"', $content);
        $this->assertSame(
            1,
            preg_match('#<script[^>]*src="[^"]*/build/assets/app\.js"[^>]*nonce="'.preg_quote($nonce, '#').'"#', $content),
            'the page loads the test build\'s script under the response\'s nonce',
        );

        /*
         * And the layout hands it to Inertia, whose progress bar and error
         * dialog inject <style> elements at runtime. Found in the browser: the
         * first version of this policy refused the progress bar's style on
         * every dashboard page.
         */
        $this->assertStringContainsString('<meta property="csp-nonce" nonce="'.$nonce.'">', $content);
        $this->assertStringContainsString(
            "nonce: document.querySelector('meta[property=\"csp-nonce\"]')?.nonce",
            (string) file_get_contents(resource_path('js/app.js')),
        );
    }

    /**
     * RM-717 (ASVS V3.4.5): another site learns the dashboard's origin, never
     * a path naming an organisation, a project or a search; and a response
     * that chose `no-referrer` keeps it.
     */
    public function test_a_dashboard_page_tells_another_site_its_origin_and_no_more(): void
    {
        $this->assertSame('strict-origin-when-cross-origin', $this->get('/login')->headers->get('Referrer-Policy'));

        $kept = (new DashboardSecurityHeaders)->handle(
            Request::create('/invitations/x'),
            static fn (): Response => new Response('', 200, ['Referrer-Policy' => 'no-referrer']),
        );
        $this->assertSame('no-referrer', $kept->headers->get('Referrer-Policy'), 'a stricter policy a response set was replaced');
    }

    /** Every response mints its own nonce, or a nonce is a password everyone has. */
    public function test_each_response_has_its_own_nonce(): void
    {
        $first = (string) $this->get('/login')->headers->get('Content-Security-Policy');
        $second = (string) $this->get('/login')->headers->get('Content-Security-Policy');

        $this->assertNotSame($first, $second);
    }

    /**
     * S2-21: HSTS for a year on a secure dashboard response, never with
     * `includeSubDomains` or `preload`, and not over plain HTTP.
     */
    public function test_a_secure_dashboard_response_carries_hsts(): void
    {
        $secure = $this->get('https://localhost/login');

        $this->assertSame(
            'max-age='.DashboardSecurityHeaders::HSTS_MAX_AGE,
            $secure->headers->get('Strict-Transport-Security'),
        );

        $this->assertNull($this->get('http://localhost/login')->headers->get('Strict-Transport-Security'));
    }

    /** The documentation keeps its own policy: a dashboard one would break every page. */
    public function test_the_dashboard_and_the_api_carry_it_and_the_documentation_does_not(): void
    {
        // The HTTP kernel copies its groups and aliases to the router when it
        // is built, and a test that sends no request has not built it yet.
        app(HttpKernel::class);
        $router = app(Router::class);

        $this->assertContains(DashboardSecurityHeaders::class, $router->getMiddlewareGroups()['web'] ?? []);

        $api = $this->routeWhere(static fn (Route $route): bool => str_starts_with($route->uri(), 'api/v3/'));
        $this->assertContains(DashboardSecurityHeaders::class, $router->gatherRouteMiddleware($api));

        $docs = $this->routeWhere(static fn (Route $route): bool => str_starts_with((string) $route->getName(), 'docs.auth.callback.'));
        $this->assertNotContains(DashboardSecurityHeaders::class, $router->gatherRouteMiddleware($docs));
    }

    /** @param  callable(Route): bool  $matches */
    private function routeWhere(callable $matches): Route
    {
        foreach (app(Router::class)->getRoutes()->getRoutes() as $route) {
            if ($matches($route)) {
                return $route;
            }
        }

        $this->fail('no such route');
    }
}
