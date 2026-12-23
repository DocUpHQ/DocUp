<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Readers\Containment;

/**
 * 🛑 §8.12.22's "`doctor` probe for cached private content", as the verdict
 * of the containment self-test.
 *
 * `doctor` does not fetch: {@see Containment} says why at
 * length — §8.3.9 gives PHP no way to reach the edge, and the one
 * allowlisted exemption to that gate carries a note about allowlists that
 * grow by a case per phase. What `doctor` does is refuse to call an
 * installation healthy when nothing has proved its containment.
 */
final class ContainmentCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $containment = app(Containment::class);

        match ($containment->state()) {
            'passed' => $report->pass(
                'Private-asset containment',
                'a known-private asset was refused through the real edge with no credentials',
                'SPEC 8.12.22',
            ),
            'not_applicable' => $report->pass(
                'Private-asset containment',
                'nothing private is published on this installation, so there is no asset to probe',
                'SPEC 8.12.22',
            ),
            'unprobeable' => $report->warn(
                'Private-asset containment',
                'private documentation exists, but none of it is served anywhere the self-test can '
                .'reach: its domains are not verified, or its versions are inactive or outside every '
                .'mount\'s scope. Nothing private is exposed, and nothing has been proved either (RM-492).',
                'SPEC 8.12.22',
            ),
            'never_run' => $report->fail(
                'Private-asset containment',
                'this installation publishes private documentation and the containment self-test '
                .'has never run. Run deploy/containment-self-test.sh — at start-up and in CI. '
                .'A control nobody has exercised is indistinguishable from one that fails.',
                'SPEC 8.12.22',
            ),
            default => $report->fail(
                'Private-asset containment',
                'the containment self-test FAILED: '.($containment->verdict()['summary'] ?? 'no detail'),
                'SPEC 8.12.22',
            ),
        };
    }
}
