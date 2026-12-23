<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Testing;

use App\Egress\EgressOptions;
use App\Egress\Transport;
use Tests\Support\RefusingTransport;
use Tests\TestCase;

/**
 * 🛑 The suite's own guard against real outbound requests (RM-773, B72-2).
 *
 * §8.20.5 requires the preview announcer to swallow every error, so the
 * exception {@see RefusingTransport} throws never reached a test: a caller
 * that caught it passed. The refusal is now recorded as well, and the base
 * `TestCase` fails any test that leaves one behind.
 */
final class RefusingTransportTest extends TestCase
{
    public function test_a_refusal_the_caller_swallows_is_still_recorded(): void
    {
        $transport = app(Transport::class);
        $this->assertInstanceOf(RefusingTransport::class, $transport, 'every test starts on the refusing transport');

        try {
            $transport->send('POST', 'https://api.github.com/repos/docup/docs/statuses/x', 'api.github.com', 443, '140.82.121.6', [], EgressOptions::fromConfig());
        } catch (\Throwable) {
            // As the announcer does: nothing the test can see.
        }

        $this->assertSame(['POST https://api.github.com/repos/docup/docs/statuses/x'], $transport->attempted);

        // This test's subject is the refusal, so tearDown() is told not to fail it.
        $this->expectRefusedEgress();
    }
}
