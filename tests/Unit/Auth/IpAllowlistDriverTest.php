<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Auth;

use App\Access\AccessLeaf;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\Drivers\IpAllowlistDriver;
use App\Auth\Providers\ReaderPresentation;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.12.4's `ip_allowlist`: a gate, never a credential.
 *
 * The serving tests show a gated page served or refused. They cannot show
 * which check refused a configuration, what the stored form of a range is,
 * or that an unmatched address is "unsatisfied" rather than "rejected".
 * That last one matters: §8.12.23 turns a rejected credential into a 401,
 * and an address is not a credential. This file asks the driver directly.
 */
final class IpAllowlistDriverTest extends TestCase
{
    /** What the driver is, as the registry and the decision table read it. */
    public function test_it_is_a_gate_permitted_at_project_scope_that_maps_no_roles(): void
    {
        $this->assertSame('ip_allowlist', IpAllowlistDriver::type());
        $this->assertSame(AccessLeaf::Gate, IpAllowlistDriver::leaf());
        $this->assertTrue(IpAllowlistDriver::allowsProjectScope());
        $this->assertFalse(IpAllowlistDriver::mayMapDashboardRoles(), '🛑 an address is not a person, so it holds no dashboard role');
    }

    /** A configuration is stored canonical and once each, as a list. */
    public function test_ranges_are_stored_canonical_and_once_each(): void
    {
        $validated = (new IpAllowlistDriver)->validate([
            'ranges' => ['10.1.2.3/8', '192.0.2.77', '10.0.0.0/8', '2001:db8::1', '192.0.2.77/32'],
        ]);

        $this->assertSame(['ranges' => ['10.0.0.0/8', '192.0.2.77/32', '2001:db8::1/128']], $validated);
    }

    /** 🛑 Each refusal, by its exact message: the operator reads it beside the field they typed. */
    public function test_a_configuration_is_refused_with_the_reason(): void
    {
        $cases = [
            'no ranges at all' => [[], 'ip_allowlist needs a non-empty `ranges` list'],
            'ranges not a list' => [['ranges' => '10.0.0.0/8'], 'ip_allowlist needs a non-empty `ranges` list'],
            'an empty list' => [['ranges' => []], 'ip_allowlist needs a non-empty `ranges` list'],
            'one range too many' => [['ranges' => $this->ranges(201)], 'ip_allowlist accepts at most 200 ranges'],
            'a range not a string' => [['ranges' => ['10.0.0.0/8', 10]], 'every range must be a string'],
            'a range that is not one' => [['ranges' => ['10.0.0.0/8', '10.0.0.0/33']], '"10.0.0.0/33" is not an address or a CIDR range'],
        ];

        foreach ($cases as $case => [$config, $message]) {
            try {
                (new IpAllowlistDriver)->validate($config);
                $this->fail($case.': nothing was refused');
            } catch (BindingRefused $refused) {
                $this->assertSame(BindingRejection::ConfigInvalid, $refused->rejection, $case);
                $this->assertSame($message, $refused->getMessage(), $case);
            }
        }

        $this->assertCount(200, (new IpAllowlistDriver)->validate(['ranges' => $this->ranges(200)])['ranges'], 'two hundred is the limit, not past it');
    }

    /** 🛑 §8.12.19: a gate that would admit nobody fails its probe. */
    public function test_the_probe_fails_a_gate_with_no_ranges(): void
    {
        $driver = new IpAllowlistDriver;

        $passed = $driver->probe($this->binding(['ranges' => ['10.0.0.0/8', '192.0.2.0/24']]));
        $this->assertTrue($passed->passed);
        $this->assertSame('2 range(s) configured', $passed->summary);

        foreach (['no ranges' => [], 'an empty list' => ['ranges' => []], 'a list with a non-string' => ['ranges' => [10]]] as $case => $config) {
            $failed = $driver->probe($this->binding($config));

            $this->assertFalse($failed->passed, $case);
            $this->assertSame('no ranges configured; this gate would admit nobody', $failed->summary, $case);
        }
    }

    /**
     * 🛑 An address inside a range satisfies the gate, with no subject. One
     * outside it, or no address at all, leaves the gate unsatisfied, never
     * rejected (§8.12.23).
     */
    public function test_an_address_satisfies_the_gate_or_leaves_it_unsatisfied(): void
    {
        $driver = new IpAllowlistDriver;
        $gate = $this->binding(['ranges' => ['10.0.0.0/8', '2001:db8::/32']]);

        foreach (['10.200.0.1', '2001:db8::5'] as $address) {
            $result = $driver->attempt($gate, new ReaderPresentation(remoteAddress: $address));

            $this->assertTrue($result->satisfied, $address);
            $this->assertSame(AccessLeaf::Gate, $result->leaf, $address);
            $this->assertNull($result->subject, $address.': an address is not a person');
            $this->assertFalse($result->credentialRejected, $address);
        }

        $unsatisfied = [
            'an address outside every range' => [$gate, '192.0.2.1'],
            'no address' => [$gate, null],
            'a gate with no ranges' => [$this->binding([]), '10.200.0.1'],
        ];

        foreach ($unsatisfied as $case => [$binding, $address]) {
            $result = $driver->attempt($binding, new ReaderPresentation(remoteAddress: $address));

            $this->assertFalse($result->satisfied, $case);
            $this->assertFalse($result->credentialRejected, '🛑 '.$case.' is not a rejected credential');
            $this->assertNull($result->leaf, $case);
        }
    }

    /** @param  array<string, mixed>  $config */
    private function binding(array $config): BindingContext
    {
        return new BindingContext(
            id: str_repeat("\x2b", 16),
            type: 'ip_allowlist',
            name: 'Office',
            config: $config,
            state: BindingState::Active,
        );
    }

    /** @return list<string> distinct /32 ranges, one per address */
    private function ranges(int $count): array
    {
        $ranges = [];

        for ($i = 0; $i < $count; $i++) {
            $ranges[] = '10.0.'.intdiv($i, 256).'.'.($i % 256).'/32';
        }

        return $ranges;
    }
}
