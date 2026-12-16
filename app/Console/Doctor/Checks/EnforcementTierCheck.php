<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Readers\EpochFeed;

/**
 * The doctor's "Enforcement tier" check (SPEC 8.12.13).
 */
final class EnforcementTierCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $tier = strtolower((string) config('docup.edge.enforcement_tier', 'a'));

        if (! in_array($tier, ['a', 'b', 'c'], true)) {
            $report->fail(
                'Enforcement tier',
                'DOCUP_ENFORCEMENT_TIER is "'.$tier.'", which is not one of a, b or c. '
                .'Tier A authorises every request in PHP and is the shipped default.',
                'SPEC 8.12.13',
            );

            return;
        }

        if ($tier === 'b') {
            $report->pass(
                'Enforcement tier',
                'tier B: nginx caches each authorisation, so a revoked session or an edited '
                .'policy can keep serving what was already authorised for up to five minutes. '
                .'Tier A has no such window',
                'SPEC 10.8',
            );

            return;
        }

        if ($tier !== 'c') {
            $report->pass(
                'Enforcement tier',
                'tier A: the application makes every decision against the '
                .'current epoch, so revoking a session or editing a policy takes effect on the '
                .'next request',
                'SPEC 8.12.13',
            );

            return;
        }

        $interval = config('docup.edge.epoch_feed_seconds');

        if (! is_numeric($interval)) {
            $report->fail(
                'Tier C epoch feed',
                'DOCUP_ENFORCEMENT_TIER=c with no DOCUP_EDGE_EPOCH_FEED_SECONDS. Tier C verifies '
                .'grants at the edge, so a project flipped public→private keeps serving to '
                .'anonymous readers until every outstanding grant expires — unless the edge polls '
                .'/.well-known/docup-epochs and refuses any grant below the current epoch. '
                .'Configure the poll and declare its interval, or use tier A or B.',
                'SPEC 8.12.13',
            );

            return;
        }

        $seconds = (int) $interval;

        if ($seconds < 1 || $seconds > EpochFeed::INTERVAL_SECONDS) {
            $report->fail(
                'Tier C epoch feed',
                'the declared epoch-feed interval is '.$seconds.'s; SPEC 8.12.13 requires '
                .EpochFeed::INTERVAL_SECONDS.'s or less, because the interval IS the '
                .'exposure window after a visibility change.',
                'SPEC 8.12.13',
            );

            return;
        }

        $report->pass(
            'Tier C epoch feed',
            'the edge polls the revocation feed every '.$seconds.'s, so a stale grant is refused '
            .'within that window',
            'SPEC 8.12.13',
        );
    }
}
