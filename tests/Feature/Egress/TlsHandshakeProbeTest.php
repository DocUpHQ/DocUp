<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Egress;

use App\Egress\AddressGuard;
use App\Egress\EgressRejection;
use App\Egress\IpAddressClassifier;
use App\Egress\TlsHandshakeProbe;
use Tests\Support\FakeDnsResolver;
use Tests\TestCase;

/** 🛑 §8.3.4 — a handshake is egress, and takes the address checks egress takes. */
final class TlsHandshakeProbeTest extends TestCase
{
    /**
     * A tenant's domain may point anywhere, the installation's own network
     * included. Unless the caller says the name is the installation's own
     * (§8.10.10), a private address is refused before anything connects.
     */
    public function test_a_private_address_is_refused_unless_it_is_asked_for(): void
    {
        $guard = new AddressGuard((new FakeDnsResolver)->stable('inside.example.test', ['10.255.255.1']), new IpAddressClassifier);

        $this->assertSame(
            ['trusted' => false, 'error' => EgressRejection::PrivateAddressDenied->value, 'certificate' => null],
            (new TlsHandshakeProbe($guard, timeoutSeconds: 1))->probe('inside.example.test'),
        );

        // Nothing is there. What matters is that the answer is a connection's
        // own failure, and no longer the guard's.
        $asked = (new TlsHandshakeProbe($guard, timeoutSeconds: 1, permitPrivateAddress: true))->probe('inside.example.test');
        $this->assertFalse($asked['trusted']);
        $this->assertStringStartsNotWith('egress.', (string) $asked['error']);
        $this->assertNull($asked['certificate']);
    }
}
