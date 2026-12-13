<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Audit\Audit;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;

/**
 * 🛑 §8.22.1: the audit chain needs `k_audit`, held outside `APP_KEY`.
 *
 * A failure rather than a warning. Without the key every audited action
 * throws, and §8.22.4 commits the audit row in the same transaction as the
 * mutation — so an installation missing this key cannot perform a
 * state-changing action at all. Reporting that as a warning would describe
 * a dead installation as merely imperfect.
 */
final class AuditKeyCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        if (! Audit::hasKey()) {
            $report->fail(
                'Audit key',
                'DOCUP_AUDIT_KEY is not set; every audited action will fail',
                'SPEC 8.22.1',
            );

            return;
        }

        $appKey = config('app.key');
        $auditKey = config('docup.audit.key');

        // The one way to satisfy the check while defeating its purpose: set the
        // audit key to APP_KEY. §8.22.1 separates them so that holding the key
        // the application needs daily is not enough to forge the log.
        if (is_string($appKey) && is_string($auditKey) && hash_equals($appKey, $auditKey)) {
            $report->fail(
                'Audit key',
                'DOCUP_AUDIT_KEY is the same value as APP_KEY, which defeats the separation',
                'SPEC 8.22.1',
            );

            return;
        }

        $report->pass('Audit key', 'set, and distinct from APP_KEY', 'SPEC 8.22.1');
    }
}
