<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Egress\SentryTransport;
use App\Logging\BrowserErrorReporting;

/**
 * Whether errors are reported to Sentry, and to where (SPEC 15.1): the
 * server's (RM-375) and the dashboard's browser pages' (RM-376), one row each.
 *
 * Off is the default and passes: errors still reach the logs and `/metrics`.
 * On says where events go, as `TelemetryCheck` says what telemetry sends,
 * because an operator reading `doctor` should see every destination data
 * leaves for. A DSN this installation cannot send to fails, since it looks
 * like reporting is on when nothing will ever arrive; a host that does not
 * answer warns, since Sentry may only be down.
 */
final class ErrorReportingCheck implements DoctorCheck
{
    /** @param  DoctorReport  $report  where the rows are written */
    public function run(DoctorReport $report): void
    {
        $this->server($report);
        $this->browser($report);
    }

    /** The server's errors: DOCUP_SENTRY_DSN (RM-375). */
    private function server(DoctorReport $report): void
    {
        $dsn = config('sentry.dsn');

        if (! is_string($dsn) || trim($dsn) === '') {
            $report->pass('Error reporting', 'off, which is the default: errors go to the logs only', 'SPEC 15.1');

            return;
        }

        $origin = SentryTransport::originOf($dsn);

        if ($origin === null) {
            $report->fail(
                'Error reporting',
                'DOCUP_SENTRY_DSN is set but is not a Sentry DSN DocUp can send to (it must be an http or '
                .'https DSN with a key and a project number), so no error will arrive. Copy the DSN again '
                .'from the Sentry project\'s Client Keys page.',
                'SPEC 15.1',
            );

            return;
        }

        if (! SentryTransport::answers($dsn)) {
            $report->warn(
                'Error reporting',
                'on, but nothing answers at '.$origin.'. Errors are not reaching Sentry while it stays that '
                .'way; they still reach the logs.',
                'SPEC 15.1',
            );

            return;
        }

        $report->pass(
            'Error reporting',
            'on: unhandled errors are sent to '.$origin.', with credentials, email addresses, query '
            .'strings, cookies and IP addresses removed first',
            'SPEC 15.1',
        );
    }

    /**
     * The dashboard's browser errors: DOCUP_SENTRY_BROWSER_DSN (RM-376).
     * No reachability probe: the browser sends, not this server, and the
     * two may see different networks.
     */
    private function browser(DoctorReport $report): void
    {
        $configured = config('docup.error_reporting.browser_dsn');

        if (! is_string($configured) || trim($configured) === '') {
            $report->pass('Browser error reporting', 'off, which is the default: the dashboard loads no Sentry script', 'SPEC 15.1');

            return;
        }

        $origin = BrowserErrorReporting::origin();

        if ($origin === null) {
            $report->fail(
                'Browser error reporting',
                'DOCUP_SENTRY_BROWSER_DSN is set but is not a Sentry DSN, so the dashboard reports nothing. '
                .'Copy the DSN again from the Sentry project\'s Client Keys page.',
                'SPEC 15.1',
            );

            return;
        }

        $report->pass(
            'Browser error reporting',
            'on: errors in the dashboard\'s pages are sent from people\'s browsers to '.$origin
            .', named by screen, with no address, user, click history or form value',
            'SPEC 15.1',
        );
    }
}
