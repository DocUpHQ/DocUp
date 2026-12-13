<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Serving\IgnoredForwarding;

/**
 * RM-172 (S1-14): a proxy in front of the application whose forwarded
 * client address is being ignored.
 */
final class ForwardedClientsCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $ref = 'SPEC 8.12.23';
        $peer = IgnoredForwarding::seenFrom();

        if ($peer === null) {
            $report->pass('Client addresses', 'no proxy has forwarded a client address that was ignored in the last day', $ref);

            return;
        }

        $report->fail(
            'Client addresses',
            'a proxy at '.$peer.' is forwarding client addresses and DOCUP_TRUSTED_PROXIES trusts nothing, so every '
            .'visitor looks like '.$peer.'. Every per-client limit is then one bucket for everybody: five wrong '
            .'guesses from a stranger close a password-protected project to all of its readers for fifteen minutes. '
            .'Set DOCUP_TRUSTED_PROXIES to that proxy\'s address (or `*` if the application is reachable only through it).',
            $ref,
        );
    }
}
