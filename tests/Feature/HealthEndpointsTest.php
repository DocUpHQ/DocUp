<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Builds\Runner\Spool;
use App\Http\Middleware\RequireDashboardHost;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * §8.1.10's three health endpoints.
 *
 * 🛑 **These exist because the compose healthcheck was failing and nothing
 * noticed.** `bootstrap/app.php` passes `health: '/up'` to `withRouting()`,
 * and that parameter is silently ignored when `using:` is supplied — which it
 * is, for the route-ordering reason recorded there. So `/up` 404'd,
 * `curl -fsS` returned non-zero every ten seconds, and `docup-app-1` sat
 * **unhealthy**.
 *
 * The same defect on the worker container had already taught the right
 * lesson — "a configuration comment cannot fail a build; assert the
 * outcome" — and the application container had it the whole time. This file
 * is that lesson applied: the endpoints are asserted by request, not by
 * reading the routing configuration.
 */
final class HealthEndpointsTest extends TestCase
{
    /** Liveness answers without touching anything. */
    public function test_liveness_is_200_and_uncacheable(): void
    {
        $response = $this->get('/_/health');

        $response->assertOk();
        $response->assertJson(['status' => 'ok']);
        $response->assertHeader('Cache-Control', 'no-store, private');
    }

    /** 🛑 The regression guard: the old path must stay gone, or nobody fixes it twice. */
    public function test_the_old_up_path_is_not_what_the_healthcheck_uses(): void
    {
        $this->assertStringContainsString(
            '/_/health',
            (string) file_get_contents(base_path('compose.yaml')),
            'the compose healthcheck must point at the endpoint that exists',
        );

        $this->assertStringNotContainsString(
            'http://localhost/up',
            (string) file_get_contents(base_path('compose.yaml')),
        );
    }

    /** Readiness reports each dependency separately. */
    public function test_readiness_reports_its_dependencies(): void
    {
        $response = $this->get('/_/health/ready');

        $response->assertOk();
        $response->assertJsonStructure(['status', 'checks' => ['database', 'cache']]);
        $response->assertJson(['status' => 'ready']);
    }

    /**
     * 🛑 The self-test endpoint reports `never_run` rather than passing
     * when no runner has written a verdict.
     *
     * An endpoint that said "ok" because it had nothing to report would be
     * worse than one that said nothing at all: §8.5.12 exists to make the
     * absence of a check visible.
     */
    public function test_the_self_test_endpoint_is_503_when_no_verdict_exists(): void
    {
        config()->set('builds.enabled', true);
        config()->set('builds.spool', sys_get_temp_dir().'/docup-health-'.bin2hex(random_bytes(6)));
        $this->app->forgetInstance(Spool::class);

        $response = $this->get('/_/health/self-test');

        $response->assertStatus(503);
        $response->assertJson(['sandbox_isolation' => 'never_run']);
    }

    /**
     * 🛑 RM-617 (§8.1.10): a failed verdict's detail goes only to a caller
     * with the metrics token. Sent to anybody, a failed containment check
     * named the private path that was answering with no credentials.
     */
    public function test_a_failed_verdicts_detail_is_only_for_the_metrics_token(): void
    {
        config()->set('builds.enabled', true);
        config()->set('builds.spool', sys_get_temp_dir().'/docup-health-'.bin2hex(random_bytes(6)));
        config()->set('docup.metrics.token', str_repeat('m', 40));
        $this->app->forgetInstance(Spool::class);
        app(Spool::class)->writeSelfTest(false, 'MARKER-internal-service-reachable');

        $anonymous = $this->get('/_/health/self-test');
        $anonymous->assertStatus(503)->assertJson(['sandbox_isolation' => 'failed']);
        $this->assertStringNotContainsString('MARKER', (string) $anonymous->getContent(), '🛑 a failed self-test told the internet why');

        $this->get('/_/health/self-test', ['Authorization' => 'Bearer '.str_repeat('m', 40)])
            ->assertStatus(503)
            ->assertJsonPath('detail', 'MARKER-internal-service-reachable');
    }

    /** ...and `not_applicable` in hosting-only mode, which is a 200. */
    public function test_the_self_test_endpoint_is_200_in_hosting_only_mode(): void
    {
        config()->set('builds.enabled', false);
        config()->set('builds.spool', sys_get_temp_dir().'/docup-health-'.bin2hex(random_bytes(6)));
        $this->app->forgetInstance(Spool::class);

        $response = $this->get('/_/health/self-test');

        $response->assertOk();
        $response->assertJson(['sandbox_isolation' => 'not_applicable', 'builds_enabled' => false]);
    }

    /**
     * 🛑 None of the three leaks anything.
     *
     * They are unauthenticated by design — an orchestrator has no session —
     * so the response must contain nothing a reader could not already
     * infer by making a request.
     */
    public function test_no_health_endpoint_discloses_a_hostname_or_a_credential(): void
    {
        config()->set('builds.enabled', true);

        foreach (['/_/health', '/_/health/ready', '/_/health/self-test'] as $path) {
            $body = $this->get($path)->getContent();

            $this->assertIsString($body);

            foreach ([(string) config('database.connections.mysql.password'), (string) config('app.key')] as $secret) {
                if ($secret !== '') {
                    $this->assertStringNotContainsString($secret, $body, $path.' leaked a credential');
                }
            }

            $this->assertStringNotContainsString('mysql:host', $body);
        }
    }

    /**
     * 🛑 RM-169 (S1-02): an anonymous probe starts no session and writes no
     * `sessions` row.
     *
     * In the `web` group every hit on `/_/health` wrote a row to the
     * credential store and set a session cookie, so the liveness probe
     * depended on the session store and an anonymous client could grow it.
     */
    public function test_a_probe_starts_no_session(): void
    {
        config(['session.driver' => 'database']);
        $before = DB::table('sessions')->count();

        foreach (['/_/health', '/_/health/ready', '/_/schema/docup-yaml/v1.json'] as $path) {
            $response = $this->get($path);

            $this->assertContains($response->getStatusCode(), [200, 503], $path);
            $this->assertSame([], $response->headers->getCookies(), $path.' set a cookie');
        }

        $this->assertSame($before, DB::table('sessions')->count(), '🛑 a probe wrote a session row');
    }

    /**
     * The probes run without the session stack and CSRF, but `/metrics` still
     * answers on the dashboard origin only (§20.2): the explicit list in
     * bootstrap/app.php keeps the dashboard-host check.
     */
    public function test_the_probes_keep_the_host_check_and_nothing_session_shaped(): void
    {
        // The HTTP kernel registers the groups; without it they gather as empty.
        $this->app->make(HttpKernel::class);

        foreach (['health.live', 'health.ready', 'health.self-test', 'schema.docup-yaml.v1', 'metrics'] as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);

            $gathered = Route::gatherRouteMiddleware($route);

            $this->assertNotContains(StartSession::class, $gathered, $name.' starts a session');
            $this->assertNotContains(PreventRequestForgery::class, $gathered, $name);
            $this->assertContains(RequireDashboardHost::class, $gathered, $name.' lost the dashboard-host check');
        }
    }
}
