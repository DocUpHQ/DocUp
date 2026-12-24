<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.22.1: a day with no anchor is a day that can be rewritten unnoticed.
 *
 * `docup:audit:verify` walks the anchors that exist, so a run of days with
 * none passed it, and nothing else looked at the date of the newest one: a
 * scheduler down for a week went unreported (RM-801, B25-11). Warned once the
 * newest anchor is more than two days old, which a nightly run that failed
 * once does not reach. `docup:audit:anchor` then anchors every day it missed.
 */
final class AuditAnchorFreshnessCheck implements DoctorCheck
{
    /** Days the newest anchor may lag yesterday before this warns. */
    private const int GRACE_DAYS = 2;

    public function run(DoctorReport $report): void
    {
        $hasEvents = DB::table('audit_events')->where('occurred_at', '<', now('UTC')->startOfDay())->exists();

        if (! $hasEvents) {
            $report->pass('Audit anchors', 'no finished day has audit events yet', 'SPEC 8.22.1');

            return;
        }

        $newest = DB::table('audit_anchors')->max('anchored_on');

        if (! is_string($newest) || $newest === '') {
            $report->warn(
                'Audit anchors',
                'no day has been anchored. Run `docup:audit:anchor`, and check that the scheduler is running',
                'SPEC 8.22.1',
            );

            return;
        }

        $age = (int) Carbon::parse(substr($newest, 0, 10), 'UTC')->diffInDays(now('UTC')->startOfDay());

        if ($age > self::GRACE_DAYS) {
            $report->warn(
                'Audit anchors',
                sprintf('the newest anchor is for %s, %d days ago. Run `docup:audit:anchor`, which anchors every day it '
                    .'missed, and check that the scheduler is running', substr($newest, 0, 10), $age),
                'SPEC 8.22.1',
            );

            return;
        }

        $report->pass('Audit anchors', 'the newest anchor is for '.substr($newest, 0, 10), 'SPEC 8.22.1');
    }
}
