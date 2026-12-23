<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Route;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route as Router;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Tests\TestCase;

/**
 * 🛑 §8.24.2: the MCP endpoint is "served by routes with no session, cookie or
 * CSRF middleware", and "Credentials MUST arrive only as `Authorization:
 * Bearer`, never in a cookie".
 *
 * Held two ways, because either alone can be defeated quietly: the routes'
 * resolved middleware, which a move into the `web` group would change; and
 * the MCP namespace's source, which a helper reading `$request->cookie()`
 * would change without touching a route.
 */
final class McpArchitectureTest extends TestCase
{
    /** Middleware that would read or write a cookie or a session, or ask for a CSRF token. */
    private const array FORBIDDEN = [
        'web',
        'auth',
        StartSession::class,
        EncryptCookies::class,
        AddQueuedCookiesToResponse::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        VerifyCsrfToken::class,
    ];

    public function test_the_mcp_routes_carry_no_session_cookie_or_csrf_middleware(): void
    {
        $routes = array_values(array_filter(
            Router::getRoutes()->getRoutes(),
            // §8.24.10: the token, revocation and metadata endpoints take no cookie either.
            static fn (Route $route): bool => str_starts_with($route->uri(), 'mcp/')
                || in_array($route->uri(), ['oauth/token', 'oauth/revoke', '.well-known/oauth-authorization-server'], true)
                || str_starts_with($route->uri(), '.well-known/oauth-protected-resource/'),
        ));

        $this->assertCount(5, $routes, 'the MCP endpoint, the token and revocation endpoints and the two metadata documents');

        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();

            foreach (self::FORBIDDEN as $forbidden) {
                $this->assertNotContains($forbidden, $middleware, $route->uri().' carries '.$forbidden);
            }

            $this->assertContains('docup.dashboard_host', $middleware, $route->uri().' answers on the dashboard origin only');
        }
    }

    public function test_nothing_in_the_mcp_namespace_reads_a_cookie_or_the_session(): void
    {
        $offenders = [];
        $base = dirname(__DIR__, 2);

        foreach ([...glob($base.'/app/Mcp/*.php') ?: [], ...glob($base.'/app/Http/Controllers/Mcp/*.php') ?: []] as $file) {
            $source = (string) file_get_contents($file);

            if (preg_match('/->cookie\(|->cookies\b|Cookie::|session\(|->session\(\)|Session::/', $source) === 1) {
                $offenders[] = substr($file, strlen($base) + 1);
            }
        }

        $this->assertSame([], $offenders, 'an MCP principal comes from the bearer token and nothing else');
    }
}
