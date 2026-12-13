<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Egress;

use App\Egress\MeilisearchTransport;
use PHPUnit\Framework\TestCase;

/**
 * {@see MeilisearchTransport}'s two settings, read as values.
 *
 * The transport's own tests drive a real listener. They cannot see which
 * origin a setting without a port names, because nothing listens on port
 * 80 in a test, and they cannot see a timeout's bounds without waiting
 * them out. This file asks the two readers directly.
 */
final class MeilisearchTransportSettingsTest extends TestCase
{
    /**
     * 🛑 Only the scheme, host and port leave the setting. Credentials or a
     * path written into the URL are not sent to the engine or anywhere else.
     */
    public function test_the_origin_is_the_scheme_host_and_port_and_nothing_else(): void
    {
        $this->assertSame('http://meili.internal', MeilisearchTransport::originOf('http://meili.internal'), 'no port, none added');
        $this->assertSame('https://Meili.Internal:7700', MeilisearchTransport::originOf(' HTTPS://Meili.Internal:7700/indexes?x=1 '));
        $this->assertSame('http://meili:7700', MeilisearchTransport::originOf('http://operator:secret@meili:7700/'), '🛑 no credentials');
    }

    public function test_anything_but_an_http_url_with_a_host_names_no_origin(): void
    {
        foreach ([null, 7700, '', '   ', 'meili:7700', '//meili:7700', 'ftp://meili', 'file:///etc/passwd', 'http://', 'http:///path'] as $configured) {
            $this->assertNull(MeilisearchTransport::originOf($configured), (string) json_encode($configured));
        }
    }

    /** A reader waits between one and thirty seconds, and five when the setting is not a number. */
    public function test_the_timeout_is_clamped_and_defaults_to_five_seconds(): void
    {
        $cases = [
            [null, 5],
            ['soon', 5],
            ['7', 7],
            ['7.9', 7],
            [0, 1],
            [-3, 1],
            [1, 1],
            [30, 30],
            [31, 30],
        ];

        foreach ($cases as [$configured, $seconds]) {
            $this->assertSame($seconds, MeilisearchTransport::timeoutOf($configured), (string) json_encode($configured));
        }
    }
}
