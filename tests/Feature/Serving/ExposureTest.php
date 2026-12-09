<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * 🛑 What the document root exposes (ASVS 5.0.0 V13.4.1 and V13.4.3).
 *
 * Both properties were already true when Phase 37's matrix asked — the
 * Caddyfile's root is `public/` and nothing else is reachable — and neither
 * was asserted. They are worth asserting because the cost of losing either is
 * total and the way to lose them is ordinary: a `root` line edited while
 * debugging, or a `file_server browse` added to look at a tree.
 *
 * V13.4.1 is about `.git`, and this installation's version of it is sharper
 * than the requirement. The repository root holds `.env`, `.git`, the
 * `_docs/` construction material and the agent working directories — so
 * serving one directory above `public/` would publish not only the source
 * control history but the application key.
 */
final class ExposureTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 🛑 Nothing above the document root is reachable, by any of the names
     * that would matter.
     *
     * Each path is one a scanner tries within the first hundred requests of
     * meeting a new host, so this is also the shortest possible answer to
     * "has anybody checked".
     */
    public function test_nothing_above_the_document_root_is_reachable(): void
    {
        foreach ([
            '/.env',
            '/.env.example',
            '/.git/config',
            '/.git/HEAD',
            '/composer.json',
            '/composer.lock',
            '/artisan',
            '/phpunit.xml',
            '/docker-compose.yml',
            '/storage/logs/laravel.log',
            '/vendor/autoload.php',
        ] as $path) {
            $response = $this->get($path);

            $this->assertContains(
                $response->getStatusCode(),
                [403, 404, 405],
                $path.' is reachable over HTTP',
            );

            $this->assertStringNotContainsString(
                'APP_KEY',
                $response->getContent() ?: '',
                $path.' served something that names APP_KEY',
            );
        }
    }

    /**
     * The shipped edge roots at `public/` and nowhere else.
     *
     * 🛑 Asserted against the configuration as well as over HTTP, because the
     * HTTP half above passes for the wrong reason if a route happens to
     * answer 404 — what makes the property structural is the `root` line.
     */
    public function test_the_edge_roots_at_the_public_directory(): void
    {
        $caddyfile = (string) file_get_contents(base_path('deploy/Caddyfile'));

        $roots = [];

        foreach (explode("\n", $caddyfile) as $line) {
            $code = trim($line);

            if (str_starts_with($code, '#') || ! str_starts_with($code, 'root')) {
                continue;
            }

            $roots[] = $code;
        }

        $this->assertNotEmpty($roots, 'the Caddyfile declares no root at all');

        foreach ($roots as $root) {
            $this->assertMatchesRegularExpression(
                '#^root (\* )?/(app/public|var/lib/docup/artifacts)$#',
                $root,
                'an unexpected document root: '.$root,
            );
        }
    }

    /**
     * 🛑 No directory listing, anywhere.
     *
     * This matters more here than in most products: the edge serves artifact
     * bytes it does not read, so a listing would enumerate a private
     * documentation tree without any authorisation decision having been made
     * about the individual files.
     */
    public function test_no_edge_configuration_enables_directory_browsing(): void
    {
        foreach (['deploy/Caddyfile', 'deploy/nginx.conf'] as $relative) {
            $contents = (string) file_get_contents(base_path($relative));

            foreach (explode("\n", $contents) as $line) {
                $code = trim($line);

                if ($code === '' || str_starts_with($code, '#')) {
                    continue;
                }

                $this->assertStringNotContainsString(
                    'browse',
                    $code,
                    $relative.' enables directory browsing: '.$code,
                );
                $this->assertDoesNotMatchRegularExpression(
                    '/^autoindex\s+on/',
                    $code,
                    $relative.' enables autoindex: '.$code,
                );
            }
        }
    }

    /**
     * A directory inside an artifact answers from the manifest, not from the
     * filesystem — so there is no path by which a listing could be produced
     * even if the file server were asked for one.
     */
    public function test_a_path_with_no_manifest_entry_is_a_404(): void
    {
        $this->assertContains(
            $this->get('/this-project/does/not/exist/')->getStatusCode(),
            [403, 404],
        );
    }
}
