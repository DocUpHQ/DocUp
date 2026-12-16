<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/**
 * §12.4's two dashboard cookies, as the sign-in page sets them.
 *
 * `XSRF-TOKEN` is the table's one exception to "`__Host-` prefixed and
 * HttpOnly" (RM-214). The exception is for that name alone, so this asserts
 * the whole set the dashboard sends: a third cookie, or a session cookie that
 * a script could read, fails here.
 */
final class DashboardCookieTest extends TestCase
{
    use DatabaseTransactions;

    public function test_only_the_csrf_cookie_is_readable_by_script(): void
    {
        $cookies = $this->dashboardCookies();

        $readable = array_keys(array_filter($cookies, static fn (Cookie $cookie): bool => ! $cookie->isHttpOnly()));

        $this->assertSame(['XSRF-TOKEN'], $readable);
        $this->assertCount(2, $cookies, '§12.4 lists two dashboard cookies: the session and XSRF-TOKEN');
    }

    /** What §12.4 still asks of the exception: one origin, TLS, and Lax. */
    public function test_the_csrf_cookie_keeps_every_other_attribute(): void
    {
        $csrf = $this->dashboardCookies()['XSRF-TOKEN'];

        $this->assertTrue($csrf->isSecure());
        $this->assertSame('/', $csrf->getPath());
        $this->assertNull($csrf->getDomain(), 'host-only, so no documentation origin ever receives it');
        $this->assertSame(Cookie::SAMESITE_LAX, $csrf->getSameSite());
    }

    /** @return array<string, Cookie> */
    private function dashboardCookies(): array
    {
        config(['session.secure' => true]);

        $response = $this->get('https://localhost/login');
        $response->assertOk();

        $cookies = [];

        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[(string) $cookie->getName()] = $cookie;
        }

        return $cookies;
    }
}
