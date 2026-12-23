<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * 🛑 Every `curl` example that sends an API token names a route that reads
 * one, on the dashboard host (§8.19.2).
 *
 * The reader-chrome guide sent a token to a session-only route, which answers
 * 401 to every token, and the MFA example sent one to a documentation host,
 * which is the wrong place for a credential to go (RM-774, B19-16, B73-8).
 * Nothing compared an example with the routes, so both read as right.
 */
final class BearerExamplesTest extends TestCase
{
    /** The dashboard hosts the guides use, and the variable some examples put it in. */
    private const array DASHBOARD_HOSTS = ['docs-admin.example.com', 'docup.example.com', 'docup.localhost:8080', '$DOCUP'];

    public function test_every_bearer_example_names_a_token_route_on_the_dashboard_host(): void
    {
        $examples = $this->examples();
        $this->assertGreaterThan(10, count($examples), 'the guides no longer hold token examples, so this test reads nothing');

        $routes = $this->tokenRoutes();
        $wrong = [];

        foreach ($examples as [$file, $method, $host, $path]) {
            if (! in_array($host, self::DASHBOARD_HOSTS, true)) {
                $wrong[] = "{$file}: {$method} {$path} is sent to {$host}, which is not the dashboard host";
            }

            $concrete = (string) preg_replace('/\$[A-Z_]+/', 'x', $path);
            $matched = array_filter(
                $routes,
                static fn (array $route): bool => in_array($method, $route['methods'], true) && preg_match($route['pattern'], $concrete) === 1,
            );

            if ($matched === []) {
                $wrong[] = "{$file}: {$method} {$path} is no route that reads an API token";
            }
        }

        $this->assertSame([], $wrong);
    }

    /**
     * Every `curl` line with a bearer token in the guides and the README.
     *
     * @return list<array{string, string, string, string}> file, method, host and path
     */
    private function examples(): array
    {
        $files = [base_path('README.md')];

        foreach ((new Finder)->files()->in(base_path('docs'))->name('*.md') as $file) {
            $files[] = $file->getRealPath();
        }

        $found = [];

        foreach ($files as $file) {
            $text = (string) file_get_contents((string) $file);
            // A command continued over several lines is one command.
            $text = (string) preg_replace('/\\\\\n\s*/', ' ', $text);

            preg_match_all('/^.*\bcurl\b.*Authorization: Bearer.*$/m', $text, $lines);

            foreach ($lines[0] as $line) {
                if (preg_match('#(?:https?://)?([A-Za-z0-9.:$_-]+)(/api/v3/[^\s"\'?)]*)#', $line, $url) !== 1) {
                    continue;
                }

                $method = preg_match('/-X\s+([A-Z]+)/', $line, $verb) === 1 ? $verb[1] : 'GET';
                $found[] = [basename((string) $file), $method, $url[1], $url[2]];
            }
        }

        return $found;
    }

    /**
     * The routes whose middleware reads an API token, each as a pattern.
     *
     * @return list<array{methods: list<string>, pattern: non-empty-string}>
     */
    private function tokenRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            /** @var RoutingRoute $route */
            $reads = array_filter(
                $route->gatherMiddleware(),
                static fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'api.token'),
            );

            if ($reads === []) {
                continue;
            }

            $uri = '/'.ltrim($route->uri(), '/');
            $pattern = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote($uri, '#')).'$#';

            $routes[] = ['methods' => array_values($route->methods()), 'pattern' => $pattern];
        }

        return $routes;
    }
}
