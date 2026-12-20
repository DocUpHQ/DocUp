<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Logging;

use App\Console\Doctor\Checks\ErrorReportingCheck;
use App\Console\Doctor\DoctorReport;
use App\Serving\DocumentationPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The dashboard's own errors, from the browser to Sentry (SPEC 15.1, RM-376).
 *
 * What the server decides, and the three places that must agree on it: the
 * settings a dashboard page receives (which is what makes the browser load
 * Sentry at all), the host the dashboard's Content-Security-Policy admits,
 * and `doctor`. The browser's own half, what an event may carry, is
 * `tests/Vue/error-reporting.test.js`.
 */
final class BrowserErrorReportingTest extends TestCase
{
    use DatabaseTransactions;

    private const string DSN = 'https://publickey@o1.ingest.sentry.io/42';

    protected function setUp(): void
    {
        parent::setUp();

        // The page's script tags are not what is under test, and need a build.
        $this->withoutVite();
    }

    /** 🛑 §8.22.12: with no browser DSN, a page gets nothing to load and the policy opens nothing. */
    public function test_nothing_is_offered_without_a_browser_dsn(): void
    {
        config(['docup.error_reporting.browser_dsn' => null]);

        $response = $this->get('/login')->assertOk();

        $response->assertInertia(fn (Assert $page) => $page->where('errorReporting', null));
        $this->assertSame("connect-src 'self'", $this->connectSrc($response->headers->get('Content-Security-Policy')));
    }

    /** With a browser DSN, the page gets it and the policy admits its host for sending only. */
    public function test_a_browser_dsn_is_given_to_the_page_and_its_host_admitted(): void
    {
        config([
            'docup.error_reporting.browser_dsn' => self::DSN,
            'sentry.environment' => 'staging',
            'sentry.release' => '1.0.0',
        ]);

        $response = $this->get('/login')->assertOk();

        $response->assertInertia(fn (Assert $page) => $page->where('errorReporting', [
            'dsn' => self::DSN,
            'environment' => 'staging',
            'release' => '1.0.0',
        ]));

        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertSame("connect-src 'self' https://o1.ingest.sentry.io", $this->connectSrc($policy));
        $this->assertStringNotContainsString('sentry', str_replace($this->connectSrc($policy), '', $policy), 'connect-src only: no script, style or image comes from Sentry');
    }

    /** 🛑 A mistyped DSN opens nothing: a page gets no settings and the policy no host. */
    public function test_a_dsn_docup_would_not_send_to_opens_nothing(): void
    {
        config(['docup.error_reporting.browser_dsn' => 'ftp://publickey@sentry.example/1']);

        $response = $this->get('/login')->assertOk();

        $response->assertInertia(fn (Assert $page) => $page->where('errorReporting', null));
        $this->assertSame("connect-src 'self'", $this->connectSrc($response->headers->get('Content-Security-Policy')));
    }

    /** 🛑 Documentation pages never admit Sentry, whatever the dashboard is set to. */
    public function test_documentation_pages_never_admit_sentry(): void
    {
        config(['docup.error_reporting.browser_dsn' => self::DSN]);

        $this->assertStringNotContainsString('sentry', DocumentationPolicy::for("'self'"));
    }

    /** `doctor`'s browser row: off passes, a bad DSN fails, a good one says where. */
    public function test_doctor_reports_browser_error_reporting(): void
    {
        $this->assertSame(['pass', 'off'], $this->browserRow(null));
        $this->assertSame(['fail', 'DOCUP_SENTRY_BROWSER_DSN'], $this->browserRow('not a dsn'));
        $this->assertSame(['pass', 'https://o1.ingest.sentry.io'], $this->browserRow(self::DSN));
    }

    /** The `connect-src` directive of a policy. */
    private function connectSrc(?string $policy): string
    {
        foreach (explode(';', (string) $policy) as $directive) {
            if (str_starts_with(trim($directive), 'connect-src')) {
                return trim($directive);
            }
        }

        return '';
    }

    /**
     * The browser row's status, and which of the expected phrases its detail has.
     *
     * @return array{0: string, 1: string}
     */
    private function browserRow(?string $dsn): array
    {
        config(['sentry.dsn' => null, 'docup.error_reporting.browser_dsn' => $dsn]);
        $report = new DoctorReport;
        (new ErrorReportingCheck)->run($report);
        $row = $report->results()[1];

        $this->assertSame('Browser error reporting', $row['check']);

        foreach (['off', 'DOCUP_SENTRY_BROWSER_DSN', 'https://o1.ingest.sentry.io'] as $phrase) {
            if (str_contains($row['detail'], $phrase)) {
                return [$row['status'], $phrase];
            }
        }

        return [$row['status'], $row['detail']];
    }
}
