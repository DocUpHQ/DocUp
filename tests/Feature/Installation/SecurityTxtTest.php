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
        $body = (string) $response->getContent();

        $this->assertSame($this->shipped(), (string) preg_replace('/^Canonical: .*\R/m', '', $body));
        $this->assertStringStartsWith('text/plain', (string) $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
    }

    /**
     * 🛑 The bare documentation apex is DocUp's own too, and each host's copy
     * names itself as Canonical. It named the file on GitHub, so a reader
     * following RFC 9116 section 2.5.2 distrusted every served copy (RM-783,
     * B42-7).
     */
    public function test_the_documentation_apex_serves_it_naming_itself(): void
    {
        // The dashboard first: a relative request after an absolute one keeps that host.
        $dashboard = $this->get('/.well-known/security.txt')->assertOk();
        $apex = $this->get('https://'.$this->apex().'/.well-known/security.txt')->assertOk();

        $this->assertSame(
            ['https://'.$this->apex().'/.well-known/security.txt'],
            $this->field((string) $apex->getContent(), 'Canonical'),
        );
        $this->assertSame(
            ['https://'.parse_url((string) config('app.url'), PHP_URL_HOST).'/.well-known/security.txt'],
            $this->field((string) $dashboard->getContent(), 'Canonical'),
        );
        $this->assertStringNotContainsString('resources/well-known/security.txt', (string) $apex->getContent());
    }

    /**
     * An installation sets its own contact and expiry without building its
     * own image. The file is inside the image, so the advice to edit it could
     * not be followed (RM-783, B42-7).
     */
    public function test_an_installation_sets_its_own_contact_and_expiry(): void
    {
        config([
            'docup.security_txt.contact' => 'mailto:security@example.test, https://example.test/report, javascript:alert(1)',
            'docup.security_txt.expires' => '2027-06-30',
        ]);

        $body = (string) $this->get('/.well-known/security.txt')->assertOk()->getContent();

        $this->assertSame(['mailto:security@example.test', 'https://example.test/report'], $this->field($body, 'Contact'));
        $this->assertSame(['2027-06-30T00:00:00.000Z'], $this->field($body, 'Expires'));
    }

    /**
     * The shipped expiry is no more than a year and a month away, as RFC 9116
     * asks. Renewing it is a release step (RM-392).
     */
    public function test_the_shipped_expiry_is_within_a_year(): void
    {
        $expires = $this->field($this->shipped(), 'Expires');

        $this->assertCount(1, $expires);
        $this->assertLessThanOrEqual(now()->addDays(400)->getTimestamp(), strtotime($expires[0]));
    }

    /** @return list<string> every value of one field, in order */
    private function field(string $body, string $name): array
    {
        preg_match_all('/^'.$name.': (.*)$/m', $body, $matches);

        return array_map('trim', $matches[1]);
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
