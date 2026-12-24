<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Edge;

use Tests\TestCase;

/**
 * 🛑 ASVS V13.4.1 (RM-717): the web server serves from two roots, the
 * application's `public/` and the artifact store, in both edges. Read from
 * their configuration, because Laravel's test client never touches a web
 * server's file root: a `root` pointed at the application's own directory
 * would serve `.env` with every test still passing.
 */
final class DocumentRootTest extends TestCase
{
    private const array ROOTS = ['/app/public', '/var/lib/docup/artifacts'];

    public function test_each_edge_serves_from_the_two_roots_and_no_other(): void
    {
        foreach (['deploy/Caddyfile', 'deploy/nginx.conf'] as $config) {
            $text = (string) file_get_contents(base_path($config));

            // `root /x`, `root * /x` (Caddy) and `root /x;` (nginx), outside comments.
            preg_match_all('/^\s*root\s+(?:\*\s+)?(\S+?);?\s*$/m', $text, $roots);

            $this->assertNotSame([], $roots[1], $config.' declares no root, so this proves nothing');

            foreach ($roots[1] as $root) {
                $this->assertContains($root, self::ROOTS, '🛑 '.$config.' serves files from '.$root);
            }
        }
    }
}
