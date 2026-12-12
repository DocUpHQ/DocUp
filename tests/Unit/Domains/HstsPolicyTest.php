<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Domains;

use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\HstsPolicy;
use App\Models\Domain;
use Tests\TestCase;

/**
 * 🛑 §8.10.19's HSTS rules, at each edge, with the detail each refusal gives.
 *
 * The feature tests prove the rules hold for real domains. These pin where
 * each one starts and stops: the ends of the max-age range, which flags
 * reach the tenancy checks and which return before them, and the words an
 * operator reads when one is refused.
 */
final class HstsPolicyTest extends TestCase
{
    /**
     * Zero and two years are both usable, and one past either end is not.
     * The ceiling is written out: a two-year cap a typo could move would
     * pin a hostname for longer than anybody asked.
     */
    public function test_max_age_is_usable_from_zero_to_two_years_inclusive(): void
    {
        foreach ([null, 0, 63_072_000] as $usable) {
            HstsPolicy::assertUsable($this->domain('docs.acme.example'), $usable, false, false, []);
        }

        foreach ([-1, 63_072_001] as $refused) {
            $this->assertRefused(
                'max-age must be between 0 and 63072000',
                fn () => HstsPolicy::assertUsable($this->domain('docs.acme.example'), $refused, false, false, []),
            );
        }
    }

    /**
     * Without either flag the header reaches only this hostname, so neither
     * a shared origin nor a hostname beneath it is a reason to refuse it.
     */
    public function test_no_flag_needs_no_tenancy_check(): void
    {
        HstsPolicy::assertUsable(
            $this->domain('acme.example', sharedOrigin: true),
            31_536_000,
            false,
            false,
            ['legacy.acme.example'],
        );

        $this->addToAssertionCount(1);
    }

    /**
     * `includeSubDomains` alone reaches the tenancy checks, so a shared
     * origin is refused with it, and is named in the refusal.
     */
    public function test_include_subdomains_alone_is_refused_on_a_shared_origin(): void
    {
        $this->assertRefused(
            'acme.example is a shared origin',
            fn () => HstsPolicy::assertUsable($this->domain('acme.example', sharedOrigin: true), 31_536_000, true, false, []),
        );
    }

    /**
     * `preload` without `includeSubDomains` is refused, rather than read as
     * both; with both, on a hostname nobody else sits under, it is usable.
     */
    public function test_preload_needs_include_subdomains_and_is_usable_with_it(): void
    {
        $this->assertRefused(
            'preload requires includeSubDomains',
            fn () => HstsPolicy::assertUsable($this->domain('acme.example'), 31_536_000, false, true, []),
        );

        HstsPolicy::assertUsable($this->domain('acme.example'), 31_536_000, true, true, ['other.example', 'acme.example']);

        $this->addToAssertionCount(1);
    }

    /** The refusal names the hostname the header would reach, and the one it would reach it from. */
    public function test_a_hostname_beneath_is_named_in_the_refusal(): void
    {
        $this->assertRefused(
            'legacy.acme.example sits under acme.example',
            fn () => HstsPolicy::assertUsable(
                $this->domain('acme.example'),
                31_536_000,
                true,
                false,
                ['other.example', 'legacy.acme.example'],
            ),
        );
    }

    private function domain(string $host, bool $sharedOrigin = false): Domain
    {
        return (new Domain)->forceFill(['host' => $host, 'shared_origin' => $sharedOrigin]);
    }

    private function assertRefused(string $detail, callable $attempt): void
    {
        try {
            $attempt();
            $this->fail("not refused: expected '{$detail}'");
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::HstsWouldSpanTenants, $refused->rejection);
            $this->assertSame($detail, $refused->detail);
        }
    }
}
