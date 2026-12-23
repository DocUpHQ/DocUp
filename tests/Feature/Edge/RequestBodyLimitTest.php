<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Edge;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * 🛑 §9.3.5 (RM-478): nobody stops the installation by sending bodies slowly.
 *
 * The edge reads a small body before PHP starts, and gives a large one a thread
 * from a pool of its own. deploy/verify-edge.sh attacks a running edge; this
 * holds the file it runs from to the application's routes.
 */
final class RequestBodyLimitTest extends TestCase
{
    /** The routes whose body can be larger than the edge should keep in memory. */
    private const array LARGE = [
        'api.v3.versions.uploads.store',
        'api.v3.projects.theme-assets.store',
        'organisations.projects.versions.uploads.store',
        'organisations.projects.theme.assets',
        'webhook.deliver',
    ];

    /**
     * 🛑 One address the edge does not know is an upload refused over 1 MB, and one
     * too many is a body PHP reads where the edge should have.
     */
    public function test_the_edge_knows_every_address_that_takes_a_large_body(): void
    {
        preg_match('/@large \{\s+method POST\s+path ([^\n]+)\n/', $this->config(), $found);
        $patterns = explode(' ', $found[1] ?? '');
        $matched = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $path = '/'.preg_replace('/\{[^}]+\}/', 'x', $route->uri());

            foreach (in_array('POST', $route->methods(), true) ? $patterns : [] as $pattern) {
                if (fnmatch($pattern, $path, FNM_PATHNAME)) {
                    $matched[] = (string) $route->getName();
                }
            }
        }

        $this->assertCount(count(self::LARGE), $patterns);
        $this->assertEqualsCanonicalizing(self::LARGE, $matched);
    }

    /** 🛑 Every way to PHP is behind the limit, on both listeners. */
    public function test_the_edge_reads_every_other_body_before_php_starts(): void
    {
        $config = $this->config();

        $this->assertMatchesRegularExpression(
            '/request_body @small \{\s+max_size 1MiB\s+\}\s+vars @small docup_body \{http\.request\.body\}/',
            $config,
            'the limit comes before the read, or the copy has none',
        );
        $this->assertSame(2, preg_match_all('/^\timport php$/m', $config), 'both listeners');
        $this->assertSame(['php_server @large {', 'php_server {'], $this->directives('php_server'));
        $this->assertStringContainsString('max_threads {$DOCUP_EDGE_MAX_THREADS:64}', $config);
    }

    /**
     * 🛑 §11.3: no request sees what an earlier one left. FrankenPHP repeats a
     * worker whose script loops, and this one must not.
     */
    public function test_the_script_for_large_bodies_answers_one_request_and_ends(): void
    {
        $this->assertStringContainsString('file /app/deploy/large-body-worker.php', $this->config());

        $script = (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents(base_path('deploy/large-body-worker.php')));

        $this->assertSame(1, substr_count($script, 'frankenphp_handle_request('));
        $this->assertDoesNotMatchRegularExpression('/\b(while|for|foreach|do|goto)\b/', $script);
        $this->assertSame(1, substr_count($script, 'require '), 'nothing is loaded before the request');
    }

    /** @return list<string> the lines that begin with this directive, in order */
    private function directives(string $name): array
    {
        preg_match_all('/^\t+('.preg_quote($name, '/').'\b[^\n]*)$/m', $this->config(), $found);

        return $found[1];
    }

    /** The configuration without its comments. */
    private function config(): string
    {
        return (string) preg_replace('/^\s*#.*$/m', '', (string) file_get_contents(base_path('deploy/Caddyfile')));
    }
}
