<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Models\AcmeAccount;

/**
 * 🛑 TLS issuance can actually complete (SPEC 8.10.13, SPEC 8.10.18).
 *
 * TLS is mandatory on every serving host, so a misconfiguration here does
 * not degrade the installation — it makes every new hostname unreachable.
 * The two failures below are both silent from inside the application,
 * which is what puts them in a report rather than in a log.
 *
 * 🛑 Port 80 is the one that costs people days. An ACME `http-01`
 * validation reaches a hostname that has no certificate yet, so it arrives
 * on 80. Publish only 443 and every public issuance fails at the CA with
 * NOTHING logged on this side: the installation looks healthy, existing
 * certificates keep serving, and new domains simply never work.
 *
 * The `https`-on-a-served-hostname deadlock is deliberately NOT checked
 * here — SPEC 8.10.12 makes the application refuse to boot on it, so by
 * the time this command runs it cannot be true. A check for an
 * impossibility reads as reassurance and is worth nothing.
 */
final class TlsIssuanceCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        /*
         * The published HTTP port, as Compose interpolates it. A front proxy
         * may map 80 to something else, which is why an unexpected value warns
         * rather than fails: this is advice the operator can overrule, and a
         * report that goes red for a supported topology is one they learn to
         * ignore.
         *
         * 🛑 Read from config, never `env()`. `env()` returns null once
         * `config:cache` has run, so an `env()` call here would report a PASS
         * on every production installation — including the ones that really
         * are unreachable on 80. Larastan caught it; see `config/tls.php`.
         */
        $http = config('tls.published_http_port');
        $http = is_scalar($http) ? (string) $http : '';

        if ($http !== '' && $http !== '80') {
            $report->warn(
                'ACME http-01 reachability',
                "DOCUP_HTTP_PORT is {$http}, so this installation is not on port 80. An http-01 "
                .'validation reaches a hostname that has no certificate yet, so it arrives on 80 — '
                .'if nothing in front maps 80 here, every public issuance fails at the CA with '
                .'nothing logged on this side.',
                'SPEC 8.10.18',
            );
        } else {
            $report->pass(
                'ACME http-01 reachability',
                'port 80 is published, so an http-01 validation can reach a hostname with no certificate yet',
                'SPEC 8.10.18',
            );
        }

        /*
         * 🛑 An ACME directory with no registered account. §8.10.14 requires
         * an operator-supplied account — nothing is auto-registered, because
         * an ACME account is an agreement to a CA's terms and a rate budget
         * that is the operator's to spend. So configuring the directory and
         * stopping there is a half-finished state the application will not
         * finish for them, and the symptom is an issuance that fails at the
         * first order rather than at startup.
         */
        $directory = config('tls.acme.directory');

        if (! is_string($directory) || trim($directory) === '') {
            $report->pass(
                'ACME account',
                'no ACME directory configured, so the proxy obtains certificates on demand (SPEC 8.10.11)',
                'SPEC 8.10.14',
            );

            return;
        }

        // 🛑 Registered, for this directory (RM-614): a pending row cannot issue anything.
        if (AcmeAccount::query()->where('state', 'pending')->where('directory_url', $directory)->exists()
            && AcmeAccount::query()->where('state', 'registered')->where('directory_url', $directory)->doesntExist()) {
            $report->fail(
                'ACME account',
                "The ACME account for {$directory} is still pending: its registration did not finish, so "
                .'every issuance will fail. Run `php artisan docup:tls:account` again with the same label.',
                'SPEC 8.10.14',
            );

            return;
        }

        if (AcmeAccount::query()->where('state', 'registered')->where('directory_url', $directory)->doesntExist()) {
            $report->fail(
                'ACME account',
                "DOCUP_ACME_DIRECTORY is set to {$directory} but no ACME account is registered, so "
                .'every issuance will fail at its first order. Run `php artisan docup:tls:account`. '
                .'🛑 Nothing registers one for you: an ACME account is an agreement to that CA'."'".'s '
                .'terms and a rate budget that is yours to spend.',
                'SPEC 8.10.14',
            );

            return;
        }

        $report->pass(
            'ACME account',
            'an ACME account is registered for the configured directory',
            'SPEC 8.10.14',
        );
    }
}
