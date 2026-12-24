<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use App\Http\Middleware\ApplyTransportSecurity;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\ConvertShareLink;
use App\Http\Middleware\PenaltyBoxLimiter;
use App\Http\Middleware\RecordServingMetrics;
use App\Http\Middleware\RedirectForwardedPlaintext;
use App\Http\Middleware\RefuseOversizedMcpRequest;
use App\Http\Middleware\RefuseOversizedWebhook;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Http\Middleware\TrustEdgeProxies;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Kernel;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\InvokeDeferredCallbacks;
use Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Middleware\HandleCors;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Middleware\ValidatePathEncoding;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Routing\Router;
use Inertia\Middleware\EnsureDeferredCallbacksRun;
use Inertia\Middleware\EnsureGetOnRedirect;
use Tests\TestCase;

/**
 * 🛑 §8.12.22's architecture proofs for the documentation origin.
 *
 * > §8.12.22: "an architecture test asserting no documentation route carries
 * > extra middleware and no dashboard route is reachable by the reader guard"
 *
 * The middleware half is an **allowlist, exact and in order**, per group of
 * `routes/docs.php`. Exact, because a middleware added to a documentation group
 * is code that runs on attacker-chosen paths before anything else has looked at
 * them. In order, because §8.9.6's rejection is worth nothing behind a
 * middleware that reads the cache — which is what S2-17 found:
 * RejectNonCanonicalPath sat fourth in both document groups, behind
 * PenaltyBoxLimiter, while the route file's own header said "FIRST", and the
 * bare apexes did not run it at all.
 *
 * The lists are read from the router as a request would get them, after the
 * HTTP kernel's priority sort, rather than from the route file's text: a
 * priority entry added in `bootstrap/app.php` re-sorts a route's middleware
 * without touching `routes/docs.php`, and that is the change a reviewer would
 * not think to read this file for.
 */
final class ContainmentArchitectureTest extends TestCase
{
    /**
     * 🛑 The three groups that serve documents: a default subdomain of each
     * apex, and a custom domain.
     *
     * §8.9.6's rejection first; then the proxy resolution, before everything
     * that reads the client address; then §8.10.19's HSTS, which reads the
     * scheme the proxy resolution gave and wraps everything after it, so the
     * limiter's 429 and the share-link redirect carry it (RM-807, B22-11);
     * then the metrics, which wrap the limiter
     * so a refused flood is counted as the 429 it was; then §8.11.8's limiter;
     * then §8.12.16's share-link conversion, last, so the controller never sees
     * a secret in a URL.
     *
     * @var list<class-string>
     */
    private const array DOCUMENT_GROUP = [
        RejectNonCanonicalPath::class,
        TrustEdgeProxies::class,
        ApplyTransportSecurity::class,
        RecordServingMetrics::class,
        PenaltyBoxLimiter::class,
        ConvertShareLink::class,
    ];

    /**
     * The bare documentation apex: §8.2.7's index, its `robots.txt` and its
     * sitemap. Nothing that needs a project, because this page belongs to none.
     *
     * @var list<class-string>
     */
    private const array INDEX_GROUP = [
        RejectNonCanonicalPath::class,
        TrustEdgeProxies::class,
        RecordServingMetrics::class,
    ];

    /**
     * The bare preview apex, which answers `robots.txt` and nothing else.
     *
     * @var list<class-string>
     */
    private const array PREVIEW_INDEX_GROUP = [
        RejectNonCanonicalPath::class,
        TrustEdgeProxies::class,
    ];

    /**
     * 🛑 §8.12.22: the global stack, which runs on every documentation request
     * before any group's list, is exactly this (RM-760, B48-7). A middleware
     * prepended or appended globally reaches documentation routes without
     * touching a group, so the group allowlists alone could not see it. The
     * note at the top of routes/docs.php names the same list.
     */
    public function test_the_global_stack_ahead_of_every_documentation_route_is_exactly_this(): void
    {
        $kernel = $this->app->make(HttpKernel::class);
        $this->assertInstanceOf(Kernel::class, $kernel);

        $this->assertSame([
            // Inertia's provider prepends and appends one each at boot.
            EnsureDeferredCallbacksRun::class,
            AssignRequestId::class,
            RefuseOversizedWebhook::class,
            RefuseOversizedMcpRequest::class,
            RedirectForwardedPlaintext::class,
            ValidatePathEncoding::class,
            InvokeDeferredCallbacks::class,
            TrustProxies::class,
            HandleCors::class,
            PreventRequestsDuringMaintenance::class,
            ValidatePostSize::class,
            TrimStrings::class,
            ConvertEmptyStringsToNull::class,
            EnsureGetOnRedirect::class,
        ], $kernel->getGlobalMiddleware(), '§8.12.22: the global stack changed; check what the new entry reads, then update this list and routes/docs.php');
    }

    /**
     * 🛑 §8.9.6 and §8.12.22: every route on a documentation group runs that
     * group's list, exactly and in order.
     */
    public function test_every_documentation_group_runs_exactly_its_allowlist_in_order(): void
    {
        $router = $this->router();
        $allowlist = $this->allowlist();
        $seen = [];
        $offenders = [];

        foreach ($router->getRoutes()->getRoutes() as $route) {
            $domain = $route->getDomain();

            if ($domain === null || ! array_key_exists($domain, $allowlist)) {
                continue;
            }

            $seen[$domain] = true;
            $actual = array_values($router->gatherRouteMiddleware($route));

            if ($actual !== $allowlist[$domain]) {
                $offenders[] = ($route->getName() ?? $route->uri()).' on '.$domain.' runs ['
                    .implode(', ', array_map(
                        static fn (mixed $middleware): string => is_string($middleware) ? $middleware : get_debug_type($middleware),
                        $actual,
                    )).']';
            }
        }

        $this->assertSame(
            [],
            $offenders,
            '🛑 §8.9.6 / §8.12.22: a documentation route runs something other than its group\'s allowlist, '
            .'in that order, with RejectNonCanonicalPath first: '.implode('; ', $offenders),
        );

        foreach (array_keys($allowlist) as $domain) {
            $this->assertArrayHasKey(
                $domain,
                $seen,
                'no route answers on '.$domain.', so its allowlist checked nothing; has the group moved?',
            );
        }
    }

    /**
     * 🛑 And no documentation route lives outside a pinned group.
     *
     * The allowlist above is keyed on the groups' host patterns, so a new group
     * on a new pattern would be skipped by it rather than fail it. Every route
     * `routes/docs.php` registers is named `docs.*` or `installation.*`, and
     * every one of them must be on a host pattern the allowlist knows.
     */
    public function test_every_documentation_route_is_on_a_pinned_group(): void
    {
        $router = $this->router();
        $allowlist = $this->allowlist();
        $unpinned = [];
        $named = 0;

        foreach ($router->getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();

            if (! str_starts_with($name, 'docs.') && ! str_starts_with($name, 'installation.')) {
                continue;
            }

            $named++;

            if (! array_key_exists((string) $route->getDomain(), $allowlist)) {
                $unpinned[] = $name.' on '.($route->getDomain() ?? 'any host');
            }
        }

        $this->assertGreaterThan(0, $named, 'no documentation route was found, so nothing was checked');

        $this->assertSame(
            [],
            $unpinned,
            '🛑 §8.12.22: a documentation route is on a group this test does not pin: '.implode('; ', $unpinned),
        );
    }

    /**
     * Each documentation group's host pattern, and its allowlist.
     *
     * Built from configuration exactly as `routes/docs.php` builds the groups,
     * so the two agree on which groups exist in this environment.
     *
     * @return array<string, list<class-string>>
     */
    private function allowlist(): array
    {
        $docs = config('docup.origins.docs');
        $preview = config('docup.origins.preview');
        $allowlist = [];

        foreach ([$docs, $preview] as $apex) {
            if (is_string($apex) && $apex !== '') {
                $allowlist['{docupHostLabel}.'.$apex] = self::DOCUMENT_GROUP;
            }
        }

        $allowlist['{docupCustomHost}'] = self::DOCUMENT_GROUP;

        if (is_string($docs) && $docs !== '') {
            $allowlist[$docs] = self::INDEX_GROUP;
        }

        if (is_string($preview) && $preview !== '' && $preview !== $docs) {
            $allowlist[$preview] = self::PREVIEW_INDEX_GROUP;
        }

        return $allowlist;
    }

    /**
     * The router as a request meets it.
     *
     * The HTTP kernel copies its middleware groups and its priority list to the
     * router when it is built, and a test that sends no request has not built
     * it. Without this the sort is not the one a request gets.
     */
    private function router(): Router
    {
        $this->app->make(HttpKernel::class);

        return $this->app->make(Router::class);
    }
}
