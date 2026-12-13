<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * 🛑 A policy generation is never an authorisation epoch (RM-212, §10.8).
 *
 * `projects.authz_epoch` and `projects.policy_generation` are two counters
 * that move on different writes: every change to who may read moves the
 * epoch, and only a policy or rule write moves the generation (§10.8). The
 * kernel reads the generation on a surface that requires the current search
 * generation, so a caller that passes the epoch in its place asks under a
 * generation that is not the policy's, and is right only for as long as no
 * such surface asks it. `PublicReadability` once did exactly that: harmless
 * while no surface asked, and wrong for the first one that would have.
 *
 * No behaviour shows the mistake while no surface reads the value, so the
 * mistake is held where it is made: every `policyGeneration:` argument in the
 * application is read for its source, and one built from an epoch fails.
 */
final class GenerationArchitectureTest extends TestCase
{
    public function test_no_policy_generation_is_built_from_an_authorisation_epoch(): void
    {
        $checked = 0;
        $offenders = [];

        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
            $source = $file->getContents();

            if (preg_match_all('/policyGeneration:\s*([^,\n]+)/', $source, $matches) === 0) {
                continue;
            }

            foreach ($matches[1] as $expression) {
                $checked++;

                if (preg_match('/authz_?epoch/i', $expression) === 1) {
                    $offenders[] = $file->getRelativePathname().': policyGeneration: '.trim($expression);
                }
            }
        }

        // Vacuity guard: the scan must have found the arguments it exists for.
        $this->assertGreaterThanOrEqual(5, $checked, 'the scan found no policyGeneration arguments; the pattern is stale');

        $this->assertSame([], $offenders, "🛑 a policy generation was built from an authorisation epoch:\n".implode("\n", $offenders));
    }
}
