<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Edge;

use App\Http\Middleware\RequireDashboardHost;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.9.5: the dashboard and the API answer on the dashboard origin only, and
 * the host is compared as a literal (S2-02).
 *
 * Laravel's `TrustHosts` was global, unanchored and trusted every subdomain of
 * `APP_URL`, so look-alike hosts were trusted, and in production it judged the
 * documentation hosts too and 404ed all of them. {@see RequireDashboardHost}
 * replaces it on the two groups that need it and nowhere else.
 */
final class DashboardHostTest extends TestCase
{
    private const string DASHBOARD = 'docs-admin.example.test';

    /**
     * 🛑 `host-007`: a subdomain of the dashboard origin, which `TrustHosts`'
     * default trusted, is refused. So is every look-alike its unanchored
     * pattern admitted.
     */
    public function test_only_the_dashboard_origin_is_admitted(): void
    {
        config()->set('docup.origins.app', self::DASHBOARD);

        foreach ([
            self::DASHBOARD,
            strtoupper(self::DASHBOARD),
            self::DASHBOARD.':8443',
        ] as $admitted) {
            $this->assertSame(200, $this->through($admitted), $admitted.' is the dashboard origin');
        }

        $this->assertSame(
            (int) AbuseCorpus::expect('host-007'),
            $this->through('preview.'.self::DASHBOARD),
            '🛑 §8.9.5: a subdomain of APP_URL reached the dashboard',
        );

        foreach ([
            self::DASHBOARD.'.evil.net',
            'docs-adminXexample.test',
            'evil-'.self::DASHBOARD,
            'acme.docup-docs.test',
        ] as $refused) {
            $this->assertSame(404, $this->through($refused), '🛑 §8.9.5: '.$refused.' reached the dashboard');
        }
    }

    /** Where it is registered is the other half of the rule. */
    public function test_the_dashboard_and_the_api_carry_it_and_the_documentation_does_not(): void
    {
        // The HTTP kernel copies its groups and aliases to the router when it
        // is built, and a test that sends no request has not built it yet.
        app(Kernel::class);
        $router = app(Router::class);

        $this->assertContains(
            RequireDashboardHost::class,
            $router->getMiddlewareGroups()['web'] ?? [],
            'the web group, which carries the dashboard and Fortify',
        );

        $api = $this->routeWhere(static fn (Route $route): bool => str_starts_with($route->uri(), 'api/v3/'));
        $this->assertContains(RequireDashboardHost::class, $router->gatherRouteMiddleware($api), 'the API group');

        $docs = $this->routeWhere(static fn (Route $route): bool => str_starts_with((string) $route->getName(), 'docs.auth.callback.'));
        $this->assertNotContains(
            RequireDashboardHost::class,
            $router->gatherRouteMiddleware($docs),
            'a documentation route judged against the dashboard origin would refuse every reader',
        );
    }

    /** 🛑 The global list that 404ed every documentation request outside `local`. */
    public function test_no_global_trusted_host_list_remains(): void
    {
        $kernel = app(Kernel::class);

        $this->assertNotContains(TrustHosts::class, $kernel->getGlobalMiddleware());
    }

    /**
     * 🛑 §8.1.10's probes answer on any host, because the compose healthcheck
     * asks `localhost`; `/metrics` does not, because §20.2 serves it on the
     * dashboard origin only.
     */
    public function test_a_health_probe_answers_on_any_host_and_metrics_does_not(): void
    {
        app(Kernel::class);

        foreach (['health.live', 'health.ready', 'health.self-test'] as $name) {
            $this->assertSame(200, $this->through('localhost', $name), '🛑 '.$name.' refused the orchestrator');
        }

        $this->assertSame(404, $this->through('localhost', 'metrics'));
        $this->assertSame(404, $this->through('localhost', 'login'));
    }

    /**
     * 🛑 §8.9.5: enforced by default wherever the installation runs for real
     * (RM-767, B57-1). Every other case here constructs the middleware with
     * `enforce: true`, so a default turned off outside tests passed them all.
     * The middleware is resolved as the kernel resolves it, with the app in
     * `production`, which is also what makes `runningUnitTests()` false.
     */
    public function test_the_check_is_enforced_by_default_outside_tests_and_local(): void
    {
        $environment = $this->app['env'];

        try {
            $this->app['env'] = 'production';
            $this->assertFalse($this->app->runningUnitTests(), 'the premise');

            $this->assertSame(404, $this->defaulted('docs.'.$this->foreignApex()));

            // The control: a local installation is not held to it.
            $this->app['env'] = 'local';
            $this->assertSame(200, $this->defaulted('docs.'.$this->foreignApex()));
        } finally {
            $this->app['env'] = $environment;
        }
    }

    /** A foreign host for the default check, never the configured dashboard. */
    private function foreignApex(): string
    {
        return 'not-the-dashboard-'.bin2hex(random_bytes(3)).'.example';
    }

    /** The status through the middleware as the container makes it, with no override. */
    private function defaulted(string $host): int
    {
        $matched = app(Router::class)->getRoutes()->getByName('login');
        $this->assertNotNull($matched);

        $request = Request::create('https://'.$host.'/'.$matched->uri());
        $request->setRouteResolver(static fn (): Route => $matched);

        try {
            return $this->app->make(RequireDashboardHost::class)
                ->handle($request, static fn (): Response => new Response('the dashboard'))
                ->getStatusCode();
        } catch (NotFoundHttpException) {
            return 404;
        }
    }

    /** The status a request for the named route on this host receives. */
    private function through(string $host, string $route = 'login'): int
    {
        $matched = app(Router::class)->getRoutes()->getByName($route);
        $this->assertNotNull($matched, 'no route named '.$route);

        $request = Request::create('https://'.$host.'/'.$matched->uri());
        $request->setRouteResolver(static fn (): Route => $matched);

        try {
            return (new RequireDashboardHost(enforce: true))
                ->handle($request, static fn (): Response => new Response('the dashboard'))
                ->getStatusCode();
        } catch (NotFoundHttpException) {
            return 404;
        }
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
