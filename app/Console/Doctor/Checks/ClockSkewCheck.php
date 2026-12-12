<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Audit\Audit;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Retention\Retention;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §15.4: "NTP is a requirement, not an assumption … `doctor` MUST
 * check clock skew."
 *
 * What this measures and what it cannot, stated plainly, because a clock
 * check that is read as more than it is is worse than none.
 *
 * It measures the skew between the **two clocks this installation actually
 * uses to decide things**: PHP writes a grant's `expires_at` and a SAML
 * assertion's validity window, and MySQL compares them. Those two drifting
 * apart expires sessions early, accepts assertions late, and presents as
 * users being logged out at random — with every component reporting
 * healthy. That pair is checkable from here, deterministically, with no
 * network and no new egress surface.
 *
 * It cannot detect an installation where both clocks are wrong **together**,
 * which is what an unsynchronised host looks like. No check inside the host
 * can: a second opinion has to come from outside it. So the pass detail
 * names NTP as the operator's job rather than implying it has been
 * verified, and the backwards-jump signal below is the one symptom of a
 * shared wrong clock that is visible from in here.
 *
 * The thresholds are §8.12.18's SAML window, not round numbers: 120
 * seconds is where assertions start being refused, so it is a failure, and
 * 2 seconds is far enough past normal jitter to be a real finding.
 */
final class ClockSkewCheck implements DoctorCheck
{
    /**
     * §8.12.18's SAML skew window, in seconds, as the clock check's failure
     * threshold.
     *
     * 🛑 Not a round number chosen for comfort. 120 seconds is where an
     * assertion starts being refused, so an installation at or past it has a
     * single sign-on that is already broken for some logins and working for
     * others — which is the hardest kind of outage to diagnose and the reason
     * this is a failure rather than a warning.
     */
    private const float SKEW_FAIL_SECONDS = 120.0;

    /** Far enough past query-latency jitter to be a real finding, not noise. */
    private const float SKEW_WARN_SECONDS = 2.0;

    public function run(DoctorReport $report): void
    {
        $appZone = (string) config('app.timezone');

        if (strtoupper($appZone) !== 'UTC') {
            $report->fail(
                'Clock',
                "app.timezone is '{$appZone}', not UTC. Every stored timestamp and every comparison against one assumes UTC (§9.1).",
                'SPEC 15.4',
            );

            return;
        }

        try {
            /*
             * One round trip, and the application's clock read on both sides
             * of it, so the measurement includes the query latency rather than
             * attributing it to skew. Half the round trip is the best estimate
             * of when the server's answer was true.
             */
            $before = microtime(true);
            $server = (float) DB::scalar('SELECT UNIX_TIMESTAMP(NOW(3))');
            $after = microtime(true);

            $skew = $server - (($before + $after) / 2);

            /*
             * 🛑 Resolved through `SYSTEM`, which is MySQL's default and what
             * this installation reports. A check that printed `SYSTEM` would
             * be telling an operator the name of a lookup rather than its
             * answer, and the answer is the thing that can be wrong.
             */
            $session = (string) DB::scalar('SELECT @@session.time_zone');
            $zone = strtoupper($session) === 'SYSTEM'
                ? (string) DB::scalar('SELECT @@system_time_zone')
                : $session;
        } catch (\Throwable $caught) {
            $report->fail('Clock', 'cannot read the database clock: '.$caught->getMessage(), 'SPEC 15.4');

            return;
        }

        $magnitude = abs($skew);
        $reading = sprintf('%+.3fs between this process and the database', $skew);

        /*
         * 🛑 A separate finding from skew, because the two fail differently
         * and the epoch arithmetic above cannot see this one: `UNIX_TIMESTAMP(NOW())`
         * converts out of the session zone and back, so it is correct whatever
         * the zone is. What is NOT correct is a raw `NOW()` compared against a
         * DATETIME column — Eloquent writes those as UTC strings and MySQL
         * stores them verbatim, so a session zone of `Europe/London` makes
         * every retention sweep and partition boundary an hour wrong for half
         * the year, in the direction of deleting data early.
         */
        if (! in_array(strtoupper($zone), ['UTC', '+00:00', 'Z'], true)) {
            $report->fail(
                'Clock',
                "the database session time zone is {$zone}, not UTC. Timestamps are stored as UTC DATETIME strings, so "
                .'every raw `NOW()` comparison — retention sweeps, partition boundaries — is wrong by that offset, '
                ."and wrong in the direction of deleting data early. {$reading}.",
                'SPEC 15.4',
            );

            return;
        }

        if ($magnitude >= self::SKEW_FAIL_SECONDS) {
            $report->fail(
                'Clock',
                $reading.'. §8.12.18 refuses a SAML assertion past '.self::SKEW_FAIL_SECONDS
                .'s of skew, and grant expiry is written by one of these clocks and compared by the other.',
                'SPEC 15.4',
            );

            return;
        }

        if ($magnitude >= self::SKEW_WARN_SECONDS) {
            $report->warn(
                'Clock',
                $reading.'. Past normal jitter; the two clocks are drifting and will reach §8.12.18\'s '
                .self::SKEW_FAIL_SECONDS.'s window if nothing synchronises them.',
                'SPEC 15.4',
            );

            return;
        }

        /*
         * 🛑 The one symptom of a clock that is wrong on BOTH sides which is
         * visible from inside the host: an audit event in the future. §8.22.1's
         * events are append-only and written with the application's clock, so
         * a row dated after now means the clock went backwards since it was
         * written — a leap correction, a restored snapshot, or a host that was
         * never synchronised and has just been.
         */
        $future = $this->newestAuditEventAhead();

        if ($future !== null && $future >= self::SKEW_WARN_SECONDS) {
            $report->warn(
                'Clock',
                sprintf(
                    'the newest audit event is %.0fs in the future, so this clock has gone backwards since it was written. '
                    .'%s now, but §8.22.1\'s chain is ordered by a clock that moved.',
                    $future,
                    $reading,
                ),
                'SPEC 15.4',
            );

            return;
        }

        $report->pass(
            'Clock',
            $reading.", session zone {$zone}. This compares the two clocks DocUp decides with; "
            .'an unsynchronised host where both are wrong together is only visible to NTP, which stays the operator\'s job.',
            'SPEC 15.4',
        );
    }

    /**
     * How far ahead of now the newest audit event is, in seconds, or null.
     *
     * Null rather than zero for an installation with no events yet, so a fresh
     * install is not reported as having a healthy signal it has not produced.
     */
    private function newestAuditEventAhead(): ?float
    {
        try {
            $newest = DB::scalar('SELECT MAX(occurred_at) FROM `audit_events`');
        } catch (\Throwable) {
            // The table may not exist yet on a half-migrated installation, and
            // `PartitionsCheck` is the check that says so.
            return null;
        }

        if (! is_string($newest) || $newest === '') {
            return null;
        }

        return max(0.0, Carbon::parse($newest, 'UTC')->getTimestamp() - (float) time());
    }
}
