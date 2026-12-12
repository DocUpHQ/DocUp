<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/**
 * The doctor's "Compiled dashboard assets" check (SPEC 8.1.9).
 */
final class CompiledAssetsCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $manifest = public_path('build/manifest.json');

        if (! is_file($manifest)) {
            $report->fail(
                'Compiled dashboard assets',
                'no Vite manifest at public/build/manifest.json: the dashboard will render blank. '
                .'Run `npm ci && npm run build` (or the containerised form in the README), '
                .'then reload. Documentation serving is unaffected, which is why nothing else fails.',
                'SPEC 8.1.9',
            );

            return;
        }

        $decoded = json_decode((string) file_get_contents($manifest), true);

        if (! is_array($decoded) || $decoded === []) {
            $report->fail(
                'Compiled dashboard assets',
                'public/build/manifest.json is present but not a usable manifest, which is what a '
                .'half-finished or interrupted asset build leaves behind. Rebuild it.',
                'SPEC 8.1.9',
            );

            return;
        }

        /*
         * 🛑 Assert the entry points the layout actually asks for, not merely
         * that a manifest exists. A manifest from an older build with
         * different entry names satisfies file_exists() and still renders a
         * blank page, and that failure is far harder to diagnose than a
         * missing file because everything looks built.
         */
        foreach (['resources/css/app.css', 'resources/js/app.js'] as $entry) {
            if (! isset($decoded[$entry])) {
                $report->fail(
                    'Compiled dashboard assets',
                    "the Vite manifest has no entry for `{$entry}`, which the dashboard layout "
                    .'requests: this manifest was built from different sources. Rebuild it.',
                    'SPEC 8.1.9',
                );

                return;
            }
        }

        $report->pass(
            'Compiled dashboard assets',
            'the Vite manifest has both entry points the dashboard layout requests',
            'SPEC 8.1.9',
        );
    }
}
