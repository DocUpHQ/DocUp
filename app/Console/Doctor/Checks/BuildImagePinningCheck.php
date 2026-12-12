<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Builds\Sandbox\SandboxPolicy;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Retention\Retention;
use App\Unsafe\UnsafeMode;

/**
 * 🛑 §8.5.14's digest pinning, and the §20.4 flag that was supposed to
 * cover its absence.
 *
 * `config/builds.php` has said since Phase 06 that "a null digest means
 * resolve from the local daemon at run time ... `docup:doctor` reports it,
 * and SPEC 20.4's DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES is what a production
 * installation needs in order to boot that way". Neither half was true
 * when Phase 35 built the registry: no check reported an unpinned image,
 * nothing refused to boot, and the flag had **no reader anywhere in the
 * codebase**. A §20.4 entry promising to permit something nothing forbids
 * is the same defect as a §20.3 retention period nothing enforces, and
 * this phase has now found it twice.
 *
 * This is the reporting half, which belongs here. The boot refusal belongs
 * with §8.5.11's other refusals in `SandboxPolicy::assertBootable()` and
 * is NOT added here: the shipped images carry no digests by default, so
 * refusing would stop every installation that has not published a pinned
 * image set, which is a release-process change (§17's Phase 36/37) and not
 * a thing to slip into a data-protection phase. The build log records it.
 */
final class BuildImagePinningCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        if (config('builds.enabled') === false) {
            return;
        }

        /** @var array<string, mixed> $images */
        $images = (array) config('builds.images');

        $unpinned = [];

        foreach ($images as $key => $image) {
            if (! is_array($image)) {
                continue;
            }

            $digest = $image['digest'] ?? null;

            if (! is_string($digest) || $digest === '') {
                $unpinned[] = (string) $key;
            }
        }

        if ($unpinned === []) {
            $report->pass(
                'Build image pinning',
                count($images).' images pinned by digest',
                'SPEC 8.5.14',
            );

            return;
        }

        $detail = implode(', ', $unpinned).' resolve from a mutable tag rather than a digest, so '
            .'`env_digest` cannot describe what ran the build and a rebuilt image does not '
            .'invalidate the §8.5.2 short-circuit. Set DOCUP_IMAGE_<NAME>_DIGEST for each.';

        /*
         * Acknowledged is still reported, as a warning rather than a pass: the
         * flag says the operator accepts it, not that it stopped being true.
         */
        if (UnsafeMode::AllowUnverifiedBuildImages->isOn()) {
            $report->warn(
                'Build image pinning',
                $detail.' Acknowledged by DOCUP_ALLOW_UNVERIFIED_BUILD_IMAGES.',
                'SPEC 20.4',
            );

            return;
        }

        $report->warn('Build image pinning', $detail, 'SPEC 8.5.14');
    }
}
