<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Features\Exceptions\FeatureRegistryInvalid;
use App\Features\Feature;
use App\Features\Features;
use App\Telemetry\Telemetry;
use App\Telemetry\TelemetryOutcome;
use Illuminate\Support\Facades\Cache;

/**
 * §8.22.12's two switches, and the one that is worth recommending.
 *
 * 🛑 Telemetry gets a finding only when it is ON, and then only to say what
 * is leaving. An installation that sends nothing is in the specified
 * default state and does not need telling.
 *
 * The advisory check is the other way round. §8.22.12 calls it "more
 * valuable than telemetry", and an installation that never learns about a
 * vulnerability in the version it runs has a real problem that nothing
 * else here will report. So it is recommended when off — with its privacy
 * cost stated in the same sentence, because §15 makes surfacing the
 * recommendation `doctor`'s job and a recommendation that hides its cost
 * is advice an operator cannot weigh.
 */
final class TelemetryCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $features = app(Features::class);

        /*
         * 🛑 An unsound registry is reported by `FeatureFlagsCheck` and
         * resolving a flag against it THROWS, so this check stands down rather
         * than taking the whole command with it. `doctor` is what an operator
         * runs when something is wrong, and a diagnostic that dies on the
         * third of twenty checks tells them about two.
         */
        try {
            $features->assertRegistryIsSound();
        } catch (FeatureRegistryInvalid) {
            return;
        }

        $telemetry = $features->enabled(Feature::Telemetry);
        $endpoint = config('docup.telemetry.endpoint');
        $hasEndpoint = is_string($endpoint) && $endpoint !== '';

        if ($telemetry && ! $hasEndpoint) {
            $report->fail(
                'Telemetry',
                'DOCUP_TELEMETRY is true and DOCUP_TELEMETRY_ENDPOINT is unset, so nothing is sent. '
                .'Either set the endpoint or turn telemetry off; an opted-in installation sending '
                .'nowhere is a configuration that looks like it works.',
                'SPEC 8.22.12',
            );
        } elseif ($telemetry) {
            $report->warn(
                'Telemetry',
                'on: the aggregate payload is sent to '.(string) $endpoint.'. Run `docup:telemetry` '
                .'to see exactly what leaves. It never gates a feature.',
                'SPEC 8.22.12',
            );
        } else {
            $report->pass('Telemetry', 'off, which is the default', 'SPEC 8.22.12');
        }

        if ($features->enabled(Feature::AdvisoryCheck)) {
            /*
             * 🛑 RM-641: what the check last found, not only that it is on. An
             * advisory found by the weekly run was printed where nobody read it.
             */
            $last = Cache::get(Telemetry::LAST_ADVISORY_CHECK);

            if (is_array($last) && ($last['advisories'] ?? []) !== []) {
                $report->fail(
                    'Security advisory check',
                    'advisories affect this release: '.implode(', ', array_map('strval', (array) $last['advisories']))
                    .'. Read them and upgrade.',
                    'SPEC 8.22.12',
                );
            } elseif (is_array($last) && ($last['outcome'] ?? null) !== TelemetryOutcome::Sent->value) {
                $report->warn(
                    'Security advisory check',
                    'on, but the last check did not complete: '.(is_string($last['detail'] ?? null) ? $last['detail'] : 'no reason given'),
                    'SPEC 8.22.12',
                );
            } else {
                $report->pass(
                    'Security advisory check',
                    is_array($last) ? 'on: the last check found no advisory for this release' : 'on: not run yet',
                    'SPEC 8.22.12',
                );
            }

            return;
        }

        $report->warn(
            'Security advisory check',
            'off: this installation will not learn about security advisories affecting the version '
            .'it runs. Set DOCUP_ADVISORY_CHECK=true and DOCUP_ADVISORY_ENDPOINT. The cost, plainly: '
            .'the check reveals this installation\'s IP address and its version to whoever serves '
            .'the feed, and sends nothing else.',
            'SPEC 8.22.12',
        );
    }
}
