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

    /**
     * 🛑 RM-612 (§8.10.17): on a private network a healthy domain resolves to
     * the edge's private address. One the operator declared as ingress is
     * probed; another private address, or a mix, is still refused.
     */
    public function test_a_declared_ingress_address_is_probed_and_no_other_private_one_is(): void
    {
        $dns = (new FakeDnsResolver)
            ->stable('docs.example.test', ['10.0.0.5'])
            ->stable('other.example.test', ['10.0.0.6'])
            ->stable('mixed.example.test', ['10.0.0.5', '10.0.0.6'])
            ->stable('loop.example.test', ['127.0.0.1']);
        $probe = new TlsHandshakeProbe(new AddressGuard($dns, new IpAddressClassifier), timeoutSeconds: 1, ingressAddresses: ['10.0.0.5', '127.0.0.1']);

        $edge = $probe->probe('docs.example.test');
        $this->assertStringStartsNotWith('egress.', (string) $edge['error'], '🛑 the edge\'s own address was refused, so every healthy domain reads as failing');

        $this->assertSame(EgressRejection::PrivateAddressDenied->value, $probe->probe('other.example.test')['error']);
        $this->assertSame(EgressRejection::PrivateAddressDenied->value, $probe->probe('mixed.example.test')['error']);
        $this->assertStringStartsWith('egress.', (string) $probe->probe('loop.example.test')['error'], '🛑 a declared list never waives loopback');
    }
}
