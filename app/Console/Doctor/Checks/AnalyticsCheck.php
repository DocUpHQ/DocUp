<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Analytics\AnalyticsReports;
use App\Analytics\AnalyticsRetention;
use App\Analytics\DailySalt;
use App\Auth\Scope;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use Carbon\CarbonImmutable;

/**
 * §8.17's analytics, and the three numbers an operator can believe are in
 * force when they are not.
 *
 * 🛑 Every branch here is a PASS or a WARNING, never a failure. An
 * installation with analytics off is correct — it is the shipped default
 * — and an installation whose configured retention was clamped is working
 * as specified. What makes these worth printing is that each one is a
 * number an operator may have written into a privacy notice: the clamp is
 * silent at runtime, and the value they typed is the value they will quote.
 */
final class AnalyticsCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $enabled = config('analytics.enabled') === true;

        if (! $enabled) {
            $report->pass(
                'Analytics',
                'off (DOCUP_ANALYTICS_ENABLED). §8.17.1 ships it off; no project switch can turn it on.',
                'SPEC 8.17.1',
            );

            return;
        }

        $mode = config('analytics.consent.mode') === 'assumed' ? 'assumed' : 'required';

        if ($mode === 'assumed') {
            /*
             * 🛑 A warning, and the wording is careful. §8.17.1 forbids this
             * product from claiming that cookieless analytics is consent-free,
             * so `assumed` does not mean DocUp thinks no consent is needed — it
             * means the operator has asserted a lawful basis established
             * elsewhere. Printing it is how an operator who inherited the
             * installation finds out that assertion was made on their behalf.
             */
            $report->warn(
                'Analytics consent',
                'mode `assumed`: measurement is recorded without checking a consent signal, '
                .'on the operator\'s assertion of a lawful basis established elsewhere. DocUp makes no '
                .'consent-exemption claim. Set DOCUP_ANALYTICS_CONSENT_MODE=required to enforce a signal.',
                'SPEC 8.17.1',
            );
        } else {
            $signal = config('analytics.consent.signal');

            /*
             * 🛑 This row is the one an operator reads when they need a
             * compliance answer to be true, so it has been wrong twice in two
             * different directions and both are worth remembering.
             *
             * It first said "nothing is recorded unless window.X === true",
             * which over-claimed: {@see \App\Analytics\AnalyticsGate::decide()}
             * consulted no consent signal at all, and the search-query rollup
             * was written without one. It was then corrected to *describe* that
             * boundary — accurate, and an admission that a mode named
             * `required` governed two of three visitor-linked writes.
             *
             * §8.17.1's scope was amended on 2026-12-06 and the behaviour
             * changed to match it: every visitor-linked write now requires a
             * client assertion. So the row says what is governed and names the
             * one thing that is not, because "all measurement" would be the
             * third wrong version of this sentence — broken-link records are
             * deliberately outside, and an operator who assumed otherwise would
             * be surprised by a table that fills with no consent anywhere.
             *
             * 🛑 And the fourth wrong version, caught in review before it
             * shipped: the unset-signal case used to read "so nothing
             * visitor-linked records", which the SERVER cannot promise. It
             * never reads the signal name — `AddonsPayload` drops it from the
             * payload, so DocUp's own chrome asserts nothing, and that is the
             * true statement. A hand-made request is a different matter and
             * {@see \App\Analytics\AnalyticsGate} says so at length. Every
             * sentence in this row is therefore about what a reader's browser
             * does, which is the only thing this configuration decides.
             */
            $report->pass(
                'Analytics consent',
                sprintf(
                    'mode `required`: every visitor-linked write needs a consent assertion from the client. '
                    .'Page views and page feedback are sent only when window.%s === true in the reader\'s '
                    .'browser; a search query is recorded only when the search request asserts that same '
                    .'consent, which the chrome does from the document\'s own origin and only then (a '
                    .'search still answers in full either way, so a caller that asserts nothing is answered '
                    .'and not counted). Broken-link records are outside consent by §8.17.1\'s amended '
                    .'scope: they carry no visitor identifier, and they follow the two analytics switches '
                    .'alone.',
                    is_string($signal) && $signal !== '' ? $signal : '(unset — so this installation\'s chrome asserts nothing and no reader\'s browser records)',
                ),
                'SPEC 8.17.1',
            );
        }

        /* §8.17.5's floor, which cannot be configured downward. */
        $reports = app(AnalyticsReports::class);
        $configuredK = (int) config('analytics.k_anonymity');

        if ($configuredK !== $reports->threshold()) {
            $report->warn(
                'Analytics k-anonymity',
                sprintf(
                    'configured %d, in force %d. §8.17.5\'s floor is %d: a threshold below it is the '
                    .'feature switched off while the configuration still says it is on.',
                    $configuredK,
                    $reports->threshold(),
                    AnalyticsReports::MIN_K,
                ),
                'SPEC 8.17.5',
            );
        } else {
            $report->pass(
                'Analytics k-anonymity',
                sprintf(
                    '%d distinct visitors before a search query is displayed. A visitor is one truncated '
                    .'network per day (a /24, or a /64 for IPv6), not a person: one reader on several '
                    .'networks counts several times, and one office behind a single address counts once.',
                    $reports->threshold(),
                ),
                'SPEC 8.17.5',
            );
        }

        /* §20.3's 25-month ceiling, clamped rather than honoured. */
        $retention = app(AnalyticsRetention::class);

        if ($retention->clamped()) {
            $report->warn(
                'Analytics retention',
                sprintf(
                    'configured %d days, in force %d. §20.3 bounds these classes to %d–%d days '
                    .'(25 months is the audience-measurement ceiling §8.17.2 documents), so the '
                    .'configured value is clamped — do not quote it in a privacy notice.',
                    app(Retention::class)->configured(RetentionClass::PageViews) ?? 0,
                    $retention->retentionDays(),
                    AnalyticsRetention::MIN_DAYS,
                    AnalyticsRetention::MAX_DAYS,
                ),
                'SPEC 20.3',
            );
        } else {
            $report->pass(
                'Analytics retention',
                sprintf('%d days, purged nightly on a UTC day boundary', $retention->retentionDays()),
                'SPEC 8.17.4',
            );
        }

        /*
         * 🛑 The salt, by AGE and never by value. A rotation that stopped
         * leaves days of salts in place, and the symptom — rollups that can
         * all be re-linked to each other — is invisible from every other
         * angle.
         *
         * This check used to be `count() > 2`, reasoning that more than two is
         * more than today and yesterday. The reasoning holds; the converse
         * does not, and the converse is what a PASS asserts. An installation
         * whose scheduler stopped after one busy day and whose traffic resumed
         * a week later stores exactly two rows — one a week old, one today\'s
         * — so the count said two and the check said PASS while a week-old
         * day\'s rollups were still re-linkable from a known address. Review
         * found it.
         *
         * Yesterday is permitted because the purge runs at 03:50 UTC: between
         * midnight and then, yesterday\'s salt is expected to still be there
         * and warning about it would train an operator to ignore the check.
         * Anything older than yesterday is a stopped rotation whatever the
         * count.
         */
        $saltStore = app(DailySalt::class);
        $salts = $saltStore->count();
        $oldest = $saltStore->oldestDay();
        $yesterday = CarbonImmutable::now('UTC')->startOfDay()->subDay();

        if ($oldest !== null && $oldest->lessThan($yesterday)) {
            $report->warn(
                'Analytics salt rotation',
                sprintf(
                    'the oldest stored salt is for %s, %d days before yesterday, with %d stored in all. '
                    .'Rotation destroys all but today\'s, so a salt older than yesterday means '
                    .'docup:analytics-retention has not run — and §8.17.3\'s "yesterday\'s salt cannot '
                    .'re-link today\'s visitors" does not currently hold for those days.',
                    $oldest->toDateString(),
                    $oldest->diffInDays($yesterday),
                    $salts,
                ),
                'SPEC 8.17.3',
            );
        } else {
            $report->pass(
                'Analytics salt rotation',
                sprintf(
                    '%d stored, none older than yesterday; rotated nightly and DESTROYED, not archived',
                    $salts,
                ),
                'SPEC 8.17.3',
            );
        }
    }
}
