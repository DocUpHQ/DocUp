<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Audit\AnchorDigest;
use App\Audit\Audit;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/**
 * 🛑 §8.22.1: the anchor is only independent if it is stored somewhere
 * the database cannot reach.
 *
 * A warning, not a failure, because an installation with no digest still
 * has a verifying chain — it just cannot prove the chain was not rewritten
 * wholesale by somebody holding both the database and `k_audit`. Promoting
 * it to a failure would stop the dead-simple single-host install that most
 * operators begin with, and §8.1.9's contract is that `doctor` tells the
 * truth about the posture rather than refusing to run until it is perfect.
 *
 * An unwritable configured path IS close to a failure in effect: the
 * operator asked for the independent store and is not getting one, and
 * `docup:audit:anchor` will carry on succeeding while the digest silently
 * stays empty. It is reported with the directory named so the fix is one
 * `chown` away.
 */
final class AuditAnchorDigestCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $digest = app(AnchorDigest::class);
        $path = $digest->path();

        if ($path === null) {
            $report->warn(
                'Audit anchor digest',
                'DOCUP_AUDIT_ANCHOR_DIGEST is not set, so `docup:audit:verify` compares the database '
                .'with itself; set it to a path on storage the database server cannot write',
                'SPEC 8.22.1',
            );

            return;
        }

        $directory = dirname($path);

        if (! is_dir($directory)) {
            // Not yet created is not yet broken: the first anchor run makes it.
            // Reported anyway, because an operator who typed the path into .env
            // and never ran `docup:audit:anchor` has no digest and does not
            // know it.
            $report->warn(
                'Audit anchor digest',
                $directory.' does not exist. The first `docup:audit:anchor` run creates it where it can; '
                .'in the containers only /var/lib/docup/audit is writable (RM-518)',
                'SPEC 8.22.1',
            );

            return;
        }

        if (! is_writable(is_file($path) ? $path : $directory)) {
            $report->warn(
                'Audit anchor digest',
                $path.' is not writable by the application user. Anchors are still made in the '
                .'database, and `docup:audit:anchor` fails until it can write them here too; then it '
                .'writes every one it missed (RM-518)',
                'SPEC 8.22.1',
            );

            return;
        }

        $broken = $digest->brokenLines();

        if ($broken !== []) {
            $report->fail(
                'Audit anchor digest',
                count($broken).' line(s) of '.$path.' no longer chain to their predecessor; the '
                .'digest file has been edited. Run `docup:audit:verify` for the detail.',
                'SPEC 8.22.1',
            );

            return;
        }

        $report->pass(
            'Audit anchor digest',
            count($digest->entries()).' anchor(s) recorded independently at '.$path,
            'SPEC 8.22.1',
        );
    }
}
