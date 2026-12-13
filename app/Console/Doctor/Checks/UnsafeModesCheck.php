<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Unsafe\UnsafeModes;

/**
 * 🛑 §8.22.11: every entry in §20.4's registry produces its own `doctor`
 * finding.
 *
 * One aggregate line naming the config keys is what this was, and it is
 * not what the clause asks for. "enabled: single_origin,
 * allow_raw_html_branding" tells an operator that two hatches are open
 * and leaves them to work out what each one costs and how to close it;
 * the registry knows both, per entry.
 *
 * A warning rather than a failure: an open hatch is a decision somebody
 * made deliberately, and `doctor` exits non-zero on things that are
 * broken, not on postures. An UNREADABLE value is different and does
 * fail — `DOCUP_ALLOW_RAW_HTML_BRANDING=maybe` is read as closed, which is
 * the safe direction and is also not what the operator asked for, so
 * leaving it as a warning would let a misunderstanding about a
 * code-execution hatch sit in a yellow line forever.
 */
final class UnsafeModesCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $modes = app(UnsafeModes::class);

        foreach ($modes->unreadable() as $mode) {
            $report->fail(
                'Unsafe mode: '.$mode->variable(),
                'is set to a value that is neither a yes nor a no, so it was read as CLOSED. '
                .'Set it to true, or unset it.',
                'SPEC 20.4',
            );
        }

        foreach ($modes->enabled() as $mode) {
            $report->warn(
                'Unsafe mode: '.$mode->variable(),
                $mode->doctorDetail(),
                'SPEC 20.4',
            );
        }

        if ($modes->enabled() === [] && $modes->unreadable() === []) {
            $report->pass(
                'Unsafe modes',
                'all '.count($modes->all()).' of §20.4 closed',
                'SPEC 8.22.11',
            );
        }
    }
}
