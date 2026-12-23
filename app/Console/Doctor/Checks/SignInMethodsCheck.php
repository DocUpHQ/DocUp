<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/**
 * §8.12.19 (RM-500): a sign-in method the scheduled probe has marked
 * `degraded`.
 *
 * Readers of every project it serves are refused with a 503 naming it until
 * it recovers, and nothing told an operator: the probe ran only when somebody
 * pressed a button. `docup:auth:probe` now runs every five minutes, and this
 * is where its verdict reaches doctor and the Health page.
 */
final readonly class SignInMethodsCheck implements DoctorCheck
{
    private const string NAME = 'Sign-in methods';

    private const string REF = 'SPEC 8.12.19';

    public function run(DoctorReport $report): void
    {
        $degraded = Bindings::namesIn(BindingState::Degraded);

        if ($degraded === []) {
            $report->pass(self::NAME, 'none is degraded', self::REF);

            return;
        }

        $report->warn(
            self::NAME,
            'degraded, so their readers are refused with a 503: '.implode(', ', array_slice($degraded, 0, 5))
            .(count($degraded) > 5 ? ' and '.(count($degraded) - 5).' more' : '')
            .'. Run `docup:auth:probe` to see why',
            self::REF,
        );
    }
}
