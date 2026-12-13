<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Serving;

use App\Serving\RoutingSnapshotLoader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.10.6: "Suspended and unverified hosts MUST be neither served nor
 * certified."
 *
 * `canServe()` is that rule's one statement. The loader asks it of every
 * domain row, and `CanonicalLocations` asks it before naming a host in an
 * `hreflang` alternate or a canonical link. Each case is one kind of host in
 * one state.
 */
final class ServableHostTest extends TestCase
{
    /**
     * @return array<string, array{string, string, ?string, bool}>
     */
    public static function hosts(): array
    {
        $proved = '2026-12-01 00:00:00';

        return [
            'a suspended custom host, whatever its proof' => ['custom', 'suspended', $proved, false],
            'a suspended default subdomain' => ['default_subdomain', 'suspended', null, false],
            'a custom host with no proof' => ['custom', 'active', null, false],
            'an apex host with no proof' => ['apex', 'active', null, false],
            'a custom host still pending' => ['custom', 'pending', $proved, false],
            'an apex host still pending' => ['apex', 'pending', $proved, false],
            'a proved, active custom host' => ['custom', 'active', $proved, true],
            'a proved apex host' => ['apex', 'verified', $proved, true],
            'a proved custom host in its seven days of grace' => ['custom', 'failing', $proved, true],
            'a pending default subdomain, proved by the apex' => ['default_subdomain', 'pending', null, true],
            'a pending preview host' => ['preview', 'pending', null, true],
        ];
    }

    #[DataProvider('hosts')]
    public function test_only_a_proved_host_that_is_not_suspended_is_served(string $kind, string $state, ?string $verifiedAt, bool $served): void
    {
        $this->assertSame($served, RoutingSnapshotLoader::canServe($kind, $state, $verifiedAt));
    }
}
