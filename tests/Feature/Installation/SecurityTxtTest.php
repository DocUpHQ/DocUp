<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Installation;

use App\Http\Middleware\DashboardMaintenance;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * RM-314: the installation's `security.txt` answers on DocUp's own hosts and
 * on no documentation host. The maintainer's decision, 2026-12-18.
 */
final class SecurityTxtTest extends TestCase
{
    /** The dashboard host answers with the shipped file, as plain text. */
    public function test_the_dashboard_serves_the_installation_security_txt(): void
    {
        $response = $this->get('/.well-known/security.txt')->assertOk();

        $this->assertSame($this->shipped(), $response->getContent());
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    /** The bare documentation apex is DocUp's own too, and answers the same. */
    public function test_the_documentation_apex_serves_it(): void
    {
        $this->get('https://'.$this->apex().'/.well-known/security.txt')
            ->assertOk()
            ->assertContent($this->shipped());
    }

    /**
     * 🛑 A documentation host, whether a default subdomain or a customer's own
     * domain, does not answer with the installation's contact. RFC 9116 makes
     * the file speak for the domain it is served from.
     */
    public function test_no_documentation_host_answers_with_it(): void
    {
        foreach (['https://acme.'.$this->apex(), 'https://docs.customer.example'] as $origin) {
            $response = $this->get($origin.'/.well-known/security.txt');

            $this->assertNotSame(200, $response->getStatusCode(), "{$origin} answered with a security.txt");
            $this->assertStringNotContainsString('security@docup.co.uk', (string) $response->getContent(), $origin);
        }
    }

    /** A finder can still read who to tell during a maintenance window. */
    public function test_it_is_exempt_from_maintenance_by_name(): void
    {
        $source = (string) file_get_contents(base_path(str_replace(['App\\', '\\'], ['app/', '/'], DashboardMaintenance::class).'.php'));

        $this->assertStringContainsString("'dashboard.security_txt'", $source);
        $this->assertNotNull(
            Route::getRoutes()->getByName('dashboard.security_txt'),
            'the route `dashboard.security_txt` was renamed, which silently un-exempts it from maintenance mode',
        );
    }

    private function shipped(): string
    {
        return (string) file_get_contents(resource_path('well-known/security.txt'));
    }

    /** `docup.origins.docs`, the bare documentation apex. */
    private function apex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
