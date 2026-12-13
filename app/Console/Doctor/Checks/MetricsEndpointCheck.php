<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Metrics\MetricsToken;

/**
 * 🛑 §15.1's endpoint, and whether it answers at all.
 *
 * A WARNING rather than a failure. An installation with no monitoring is
 * running, and §17's phases do not make Prometheus a precondition for
 * serving documentation. But it is reported every time, because the failure
 * mode is silent in the worst way: an unconfigured endpoint 404s, Prometheus
 * shows the target as DOWN, and a target that is down looks exactly like an
 * application that is down. An operator can spend a long time debugging the
 * wrong thing, and nothing else in the product will tell them.
 *
 * 🛑 The token's VALUE is never printed, nor its length beyond the one
 * boundary that matters. `doctor` output ends up in support channels and
 * issue reports: §8.5.21's redactor exists because secrets travel in logs,
 * and a diagnostic that helpfully echoes a bearer token would be the one
 * place that rule was not applied.
 */
final class MetricsEndpointCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $token = app()->make(MetricsToken::class);

        if (! $token->isSet()) {
            $report->warn(
                'Metrics endpoint',
                'DOCUP_METRICS_TOKEN is not set, so /metrics answers 404 and Prometheus '
                .'reports this installation as down; generate one with `openssl rand -base64 32`',
                'SPEC 15.1',
            );

            return;
        }

        if ($token->configured() === null) {
            $report->fail(
                'Metrics endpoint',
                'DOCUP_METRICS_TOKEN is '.$token->length().' characters, short of the required '
                .MetricsToken::MINIMUM_LENGTH
                .', and is REFUSED rather than accepted weakly, so /metrics answers 404',
                'SPEC 15.1',
            );

            return;
        }

        $report->pass('Metrics endpoint', 'token configured; /metrics requires a bearer token', 'SPEC 15.1');
    }
}
