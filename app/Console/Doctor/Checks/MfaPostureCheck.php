<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Auth\MfaEnforcement;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Features\Features;

/**
 * §8.13.4: the recommendation to require two-step sign-in.
 *
 * MFA ships off, so an upgrade cannot lock out the administrator who would
 * have to turn it back off, and `.env.example` gives this check as the reason
 * that is acceptable: "doctor recommends it". It did not (RM-780, B37-6).
 */
final class MfaPostureCheck implements DoctorCheck
{
    private const string LABEL = 'Two-step sign-in';

    public function run(DoctorReport $report): void
    {
        /*
         * 🛑 A value DocUp cannot read is a failure, not "off" (RM-686): it
         * was written by somebody who meant something, and a requirement
         * read as off is the one outcome nobody meant.
         */
        $setting = config('docup.mfa.setting');

        if (! Features::readable($setting)) {
            $report->fail(
                self::LABEL,
                'DOCUP_MFA_REQUIRED is set to a value DocUp cannot read, so two-step sign-in is NOT required. Write true or false',
                'SPEC 8.13.4',
            );

            return;
        }

        if (MfaEnforcement::installationRequires()) {
            $report->pass(self::LABEL, 'required for every dashboard account (DOCUP_MFA_REQUIRED)', 'SPEC 8.13.4');

            return;
        }

        $optional = MfaEnforcement::organisationsNotRequiring();

        if ($optional === 0) {
            $report->pass(self::LABEL, 'every organisation requires it', 'SPEC 8.13.4');

            return;
        }

        $report->warn(
            self::LABEL,
            "{$optional} organisation(s) do not require two-step sign-in, and neither does the installation. "
            .'Set DOCUP_MFA_REQUIRED=true once every administrator has enrolled, or have each organisation require it.',
            'SPEC 8.13.4',
        );
    }
}
