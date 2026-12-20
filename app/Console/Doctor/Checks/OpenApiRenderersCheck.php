<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Artifacts\OpenApiRenderers;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Projects\ApiReferenceSettings;

/**
 * §8.23.12: "`docup:doctor` reports each renderer's pinned version."
 *
 * The versions are the release's, not the installation's choice: renderers
 * "ship only with DocUp releases" and pages load them through the loader, so
 * this row is how an operator answers "which ReDoc are my readers running?"
 * without opening a browser. A renderer missing from the release is a
 * warning, never a failure: its references still serve, with the page's own
 * download link in place of the viewer.
 */
final class OpenApiRenderersCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $installed = OpenApiRenderers::installed();
        $missing = array_values(array_diff(ApiReferenceSettings::RENDERERS, array_keys($installed)));

        $versions = implode(', ', array_map(
            static fn (string $name, array $entry): string => $name.' '.$entry['version'],
            array_keys($installed),
            $installed,
        ));

        if ($missing !== []) {
            $report->warn(
                'API reference renderers',
                ($versions === '' ? 'none installed' : 'installed: '.$versions).'; missing: '.implode(', ', $missing)
                .'. A reference set to a missing renderer shows its download link instead.',
                'SPEC 8.23.12',
            );

            return;
        }

        $report->pass('API reference renderers', $versions, 'SPEC 8.23.12');
    }
}
