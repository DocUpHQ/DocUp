<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Support\Origins;
use App\Unsafe\UnsafeMode;

/** 🛑 The invariant that loses an evaluator in minute one if it is wrong. */
final class OriginsCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $app = config('docup.origins.app');
        $docs = config('docup.origins.docs');
        $preview = config('docup.origins.preview');

        try {
            Origins::assert(
                is_string($app) ? $app : null,
                is_string($docs) ? $docs : null,
                is_string($preview) ? $preview : null,
                UnsafeMode::SingleOrigin->isOn(),
            );

            if (UnsafeMode::SingleOrigin->isOn()) {
                $report->warn(
                    'Origin separation',
                    'DOCUP_UNSAFE_SINGLE_ORIGIN is set: every project is forced public and '
                    .'private sharing and tenant CSS are disabled.',
                    'SPEC 8.1.5',
                );
            } else {
                $report->pass(
                    'Origin separation',
                    sprintf('dashboard %s, docs %s', Origins::registrable((string) $app), Origins::registrable((string) $docs)),
                    'SPEC 8.1.4',
                );
            }
        } catch (\Throwable $e) {
            $report->fail('Origin separation', $e->getMessage(), 'SPEC 8.1.4');
        }

        if (! Origins::previewsEnabled()) {
            $report->warn(
                'Pull-request previews',
                'DOCUP_PREVIEW_APEX is unset, so previews are disabled. That is a supported '
                .'configuration, not an error - previews need a third registrable domain.',
                'SPEC 8.1.4',
            );
        }
    }
}
