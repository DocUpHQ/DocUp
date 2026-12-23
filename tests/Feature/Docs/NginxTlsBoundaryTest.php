<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The TLS guide states the nginx edge's certificate boundary, and it is the real one (RM-118).
 *
 * §8.10.11–§8.10.16 are delivered by Caddy calling two edge endpoints during
 * the handshake. `deploy/nginx.conf` listens on port 80 only and has no hook
 * that calls out during a handshake, so an nginx deployment gets none of
 * them, and no page said so. These tests hold the page to both configurations:
 * if nginx gains TLS, or Caddy stops calling the endpoints, the page is wrong
 * and the test says which half moved.
 */
final class NginxTlsBoundaryTest extends TestCase
{
    #[Test]
    public function the_guide_says_the_nginx_edge_terminates_no_tls(): void
    {
        $page = $this->read('docs/operator/docs/tls.md');

        $this->assertStringContainsString('## The nginx edge terminates no TLS', $page);
        $this->assertStringContainsString('/_/edge/tls-permission', $page);
        $this->assertStringContainsString('/_/edge/certificate', $page);
    }

    #[Test]
    public function nginx_listens_in_clear_text_only(): void
    {
        $nginx = $this->read('deploy/nginx.conf');

        preg_match_all('/^\s*listen\s+([^;]+);/m', $nginx, $listens);
        $this->assertNotSame([], $listens[1]);

        foreach ($listens[1] as $listen) {
            $this->assertStringNotContainsString('ssl', $listen, 'nginx terminates TLS now: rewrite "The nginx edge terminates no TLS"');
        }

        $this->assertDoesNotMatchRegularExpression('/^\s*ssl_certificate/m', $nginx);
    }

    #[Test]
    public function caddy_is_what_calls_the_two_handshake_endpoints(): void
    {
        $caddy = $this->read('deploy/Caddyfile');

        // Through the settings the boot check validates, defaulting to the loopback (RM-780, B37-4).
        $this->assertMatchesRegularExpression('#^\s*ask \{\$DOCUP_TLS_PERMISSION_ENDPOINT:http://127\.0\.0\.1/_/edge/tls-permission\}#m', $caddy);
        $this->assertMatchesRegularExpression('#^\s*get_certificate http \{\$DOCUP_TLS_CERTIFICATE_ENDPOINT:http://127\.0\.0\.1/_/edge/certificate\}#m', $caddy);
        $this->assertStringNotContainsString('/_/edge/certificate', $this->read('deploy/nginx.conf'));
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(base_path($path));
    }
}
