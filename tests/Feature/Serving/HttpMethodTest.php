<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Console\Doctor\Checks\DebugModeCheck;
use App\Console\Doctor\Doctor;
use App\Console\Doctor\DoctorReport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 🛑 Which HTTP methods answer, and what a version banner costs (§13.4, ASVS
 * 5.0.0 V13.4.2 and V13.4.4).
 *
 * Both findings came out of the ASVS matrix probing a running edge rather
 * than reading the code, and the pair is instructive about what each kind of
 * check is good for:
 *
 * - **TRACE was already refused**, with `405` and an `Allow` header. Nothing
 *   had asserted it, so the project could not have told you that — the method
 *   policy was an emergent property of Laravel's router rather than a
 *   decision, and an emergent property is one route definition away from
 *   changing. It has a test now.
 *
 * - **`X-Powered-By: PHP/8.5.11` was on every application response.** The
 *   Caddyfile strips it on the artifact handoff, which is the path that serves
 *   documentation and therefore the path everybody looked at; the dashboard
 *   and the API were never checked. `expose_php=Off` in the image closes it.
 */
final class HttpMethodTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * The ini file both Dockerfiles write to turn the version banner off.
     *
     * Named once, because two tests depend on the same path: one skips when it
     * is absent and the other asserts the Dockerfiles write it.
     */
    private const string BANNER_INI = '/usr/local/etc/php/conf.d/31-docup-no-banner.ini';

    /**
     * TRACE is refused, and refused as a method rather than as an error.
     *
     * 🛑 The `Allow` header is part of the assertion. A bare 405 tells a
     * client nothing; `Allow: GET, HEAD` is what makes the refusal a
     * statement of policy, and it is also the thing that proves the router
     * refused rather than something further in throwing.
     */
    public function test_trace_is_refused(): void
    {
        $response = $this->call('TRACE', '/');

        $this->assertSame(405, $response->getStatusCode());
        $this->assertNotNull($response->headers->get('Allow'));

        /*
         * 🛑 Header reflection — the actual cross-site-tracing property — is
         * asserted below in `test_an_error_page_reflects_headers_only_while_
         * debug_is_on`, because it depends on the debug setting and this test
         * must hold whatever that is. What belongs here is the refusal
         * itself: 405, with an Allow header, from the router rather than from
         * something further in throwing.
         */
        $this->assertSame('GET, HEAD', $response->headers->get('Allow'));
    }

    /**
     * Only the methods a documentation host needs reach a route at all.
     *
     * The dashboard and the API use the rest, so this is asserted on the
     * documentation root specifically rather than installation-wide.
     */
    public function test_only_the_documented_methods_are_answered(): void
    {
        foreach (['TRACK', 'PUT', 'DELETE'] as $method) {
            $response = $this->call($method, '/');

            $this->assertSame(
                405,
                $response->getStatusCode(),
                $method.' is answered on the documentation root',
            );
        }

        // And the two that must work.
        $this->assertLessThan(400, $this->get('/')->getStatusCode());
        $this->assertLessThan(400, $this->head('/')->getStatusCode());
    }

    /**
     * 🛑 No version banner.
     *
     * `expose_php` is `PHP_INI_SYSTEM`, so it cannot be set at runtime and
     * this assertion is about the image rather than about the application: it
     * fails when somebody builds without
     * `conf.d/31-docup-no-banner.ini`, which is the only way it can regress.
     */
    public function test_php_announces_no_version(): void
    {
        /*
         * 🛑 Skipped OUTSIDE DocUp's own image, and the condition is the
         * shipped ini file rather than an environment variable.
         *
         * `expose_php` is a property of the runtime, not of the application:
         * it is set by a file the Dockerfiles write, so it can only be
         * asserted where that file is. The baseline CI job runs on `setup-php`
         * with PHP's defaults, where this assertion measured the runner and
         * failed - correctly, and uselessly.
         *
         * Keying the skip on the presence of DocUp's own ini file means the
         * skip states a fact ("this is not an image DocUp built") rather than
         * trusting a flag somebody can set. The static half of the claim -
         * that BOTH images turn the banner off - is asserted unconditionally
         * by the test below and is what gates every job.
         */
        if (! file_exists(self::BANNER_INI)) {
            $this->markTestSkipped(
                'not running in an image DocUp built ('.self::BANNER_INI.' is absent), so '
                .'expose_php here is the runner default; test_both_images_turn_the_banner_off '
                .'is the assertion that holds everywhere'
            );
        }

        $this->assertFalse(
            (bool) ini_get('expose_php'),
            'expose_php is on, so every response carries X-Powered-By with the patch level',
        );

        // has(), which ignores case: all() lower-cases its keys, so a mixed-case key was never there (RM-768, B65-2).
        $this->assertFalse($this->get('/')->headers->has('X-Powered-By'));
    }

    /**
     * The image sets it in both variants, because an installation on the
     * nginx profile runs the FPM image and would otherwise be the one that
     * still leaks.
     */
    public function test_both_images_turn_the_banner_off(): void
    {
        foreach (['deploy/Dockerfile', 'deploy/Dockerfile.fpm'] as $dockerfile) {
            $contents = (string) file_get_contents(base_path($dockerfile));

            $this->assertStringContainsString(
                'expose_php=Off',
                $contents,
                $dockerfile.' no longer turns the version banner off',
            );

            /*
             * 🛑 And it writes it to the path the runtime test keys its skip
             * on. Without this the two tests could drift: the Dockerfile
             * could set `expose_php=Off` in a differently named file, the
             * runtime test would skip for ever, and the pair would report a
             * pass nobody had earned.
             */
            $this->assertStringContainsString(
                basename(self::BANNER_INI),
                $contents,
                $dockerfile.' writes expose_php somewhere other than '.self::BANNER_INI
                .', so the runtime assertion will skip instead of running',
            );
        }
    }

    /**
     * 🛑 The probe that found the real finding, kept as the test for it.
     *
     * The echo below is Laravel's debug exception renderer, which dumps the
     * trace, the request line and every inbound header. In development that
     * is the feature. In production it is a session token in an HTML page,
     * because the headers it dumps include `Cookie` — and that is why
     * `docup:doctor` FAILS on `APP_DEBUG` in production rather than warning.
     *
     * This test asserts the two halves that make the finding true: that the
     * renderer does reflect an arbitrary header when debug is on (so the
     * doctor check is guarding something real, not a theory), and that the
     * check exists and is a failure.
     */
    public function test_an_error_page_reflects_headers_only_while_debug_is_on(): void
    {
        $probe = 'docup-reflection-probe';

        config()->set('app.debug', true);

        $reflected = $this->call('TRACE', '/', server: [
            'HTTP_X_DOCUP_PROBE' => $probe,
        ])->getContent() ?: '';

        $this->assertStringContainsString(
            $probe,
            $reflected,
            'the debug renderer no longer reflects headers; if that is deliberate, say so here, '
            .'because the doctor check below exists because it does',
        );

        config()->set('app.debug', false);

        $plain = $this->call('TRACE', '/', server: [
            'HTTP_X_DOCUP_PROBE' => $probe,
        ])->getContent() ?: '';

        $this->assertStringNotContainsString(
            $probe,
            $plain,
            'a header is reflected into an error page with debug OFF, which is a leak on every '
            .'production installation',
        );
    }

    /**
     * 🛑 And the check that keeps it off, which is a failure and not a note:
     * debug on fails in production, and anywhere an origin other machines can
     * reach is configured (S2-03), whatever APP_ENV says.
     */
    public function test_doctor_fails_on_debug_mode_wherever_it_can_be_reached(): void
    {
        $this->assertContains(
            DebugModeCheck::class,
            (new \ReflectionClassConstant(Doctor::class, 'CHECKS'))->getValue(),
            'the debug-mode check has been removed from doctor',
        );

        /*
         * Run, not read (RM-768, B65-3): the strings a source grep looked
         * for survive an inverted condition. Debug on fails anywhere an
         * origin is reachable, and in production even with loopback
         * origins; only a loopback installation outside production passes.
         */
        $status = function (string $environment, string $origin): string {
            $previous = $this->app['env'];
            $this->app['env'] = $environment;
            config()->set('app.debug', true);

            foreach (['app', 'docs', 'preview', 'assets'] as $kind) {
                config()->set('docup.origins.'.$kind, $kind === 'app' ? $origin : null);
            }

            try {
                $report = new DoctorReport;
                (new DebugModeCheck)->run($report);

                return $report->results()[0]['status'];
            } finally {
                $this->app['env'] = $previous;
            }
        };

        $this->assertSame('fail', $status('production', 'https://docs-admin.example.com'));
        $this->assertSame('fail', $status('local', 'https://docs-admin.example.com'), 'APP_ENV=local does not excuse a reachable origin');
        $this->assertSame('fail', $status('production', 'http://docup.localhost'), 'production fails even on a loopback name');
        $this->assertSame('pass', $status('local', 'http://docup.localhost'), 'the control: a loopback installation passes');

        $report = new DoctorReport;
        $this->app['env'] = 'production';
        (new DebugModeCheck)->run($report);
        $this->app['env'] = 'testing';
        $this->assertStringContainsString('session', $report->results()[0]['detail'], 'the finding must say what it costs');
    }
}
