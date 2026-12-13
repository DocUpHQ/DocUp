<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Serving;

use App\Serving\IgnoredForwarding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * RM-172's evidence for `docup:doctor`: what counts as a proxy whose
 * forwarded addresses are being ignored.
 *
 * Both halves matter. A rule that is too narrow lets every visitor share
 * one rate-limit bucket unnoticed; one that is too wide fails the doctor on
 * an installation with no proxy at all.
 */
final class IgnoredForwardingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    /**
     * A forwarded request from a private address is a proxy, and the first
     * one seen is the one named: the doctor reports a proxy, not the last of
     * several.
     */
    public function test_a_forwarded_request_from_a_private_peer_is_a_proxy(): void
    {
        IgnoredForwarding::notice($this->request('10.0.0.5', forwarded: true));
        IgnoredForwarding::notice($this->request('10.0.0.6', forwarded: true));

        $this->assertSame('10.0.0.5', IgnoredForwarding::seenFrom());
    }

    /**
     * A private peer that forwards nothing is a direct client, and a public
     * peer that forwards is a client that sent the header itself. Neither
     * is a proxy in front of the application.
     */
    public function test_a_direct_request_or_a_public_peer_is_not_a_proxy(): void
    {
        IgnoredForwarding::notice($this->request('10.0.0.5', forwarded: false));
        // Symfony counts the documentation ranges as private, so a routable address.
        IgnoredForwarding::notice($this->request('8.8.8.8', forwarded: true));

        $this->assertNull(IgnoredForwarding::seenFrom());
    }

    /** Once the setting is fixed the evidence goes with it. */
    public function test_forgetting_clears_the_evidence(): void
    {
        IgnoredForwarding::notice($this->request('10.0.0.5', forwarded: true));

        IgnoredForwarding::forget();

        $this->assertNull(IgnoredForwarding::seenFrom());
    }

    private function request(string $peer, bool $forwarded): Request
    {
        $request = Request::create('http://docs.example.test/', 'GET', server: ['REMOTE_ADDR' => $peer]);

        if ($forwarded) {
            $request->headers->set('X-Forwarded-For', '198.51.100.20');
        }

        return $request;
    }
}
