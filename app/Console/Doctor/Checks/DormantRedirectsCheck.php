<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Facades\DB;

/**
 * §8.11.4: regex redirects switched off are kept, and counted.
 *
 * Turning DOCUP_REDIRECT_REGEX off skips every regex rule rather than deleting
 * it, and `config/redirects.php` said doctor reports how many stopped working.
 * It did not, so an operator saw nothing of the redirects they had just
 * turned off (RM-780, B37-6).
 */
final class DormantRedirectsCheck implements DoctorCheck
{
    private const string LABEL = 'Regex redirects';

    public function run(DoctorReport $report): void
    {
        if ((bool) config('redirects.regex_enabled', true)) {
            $report->pass(self::LABEL, 'on (DOCUP_REDIRECT_REGEX)', 'SPEC 8.11.4');

            return;
        }

        $dormant = DB::table('redirect_rules')->where('kind', 'regex')->where('enabled', true)->count();

        if ($dormant === 0) {
            $report->pass(self::LABEL, 'off, and no project has a regex rule', 'SPEC 8.11.4');

            return;
        }

        $report->warn(
            self::LABEL,
            "off, so {$dormant} regex rule(s) are kept and not applied: readers following them get a 404. "
            .'Set DOCUP_REDIRECT_REGEX=true to apply them again.',
            'SPEC 8.11.4',
        );
    }
}
