<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Audit\Audit;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.22.1: the audit log must be insert-only for the application.
 *
 * A failure, not a warning. An operator who skipped the setup script has a
 * log that looks chained and verifies, while being rewritable by the very
 * application that writes it — a worse position than having no audit log,
 * because it is believed.
 *
 * Checked by looking for the guards rather than by attempting an UPDATE:
 * `doctor` must be safe to run against a production installation, and a
 * diagnostic that writes to the audit log in order to prove it cannot
 * write to the audit log is not one anybody should run twice.
 */
final class AuditAppendOnlyCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $present = $this->guards();

        $missing = array_values(array_filter(
            ['audit_events:UPDATE', 'audit_events:DELETE', 'audit_anchors:UPDATE', 'audit_anchors:DELETE'],
            static fn (string $guard): bool => ! in_array($guard, $present, true),
        ));

        if ($missing !== []) {
            $report->fail(
                'Audit log is append-only',
                'missing guards ('.implode(', ', $missing).'); apply '
                .'deploy/mysql/init/10-audit-append-only.sql as a database administrator',
                'SPEC 8.22.1',
            );

            return;
        }

        $report->pass('Audit log is append-only', 'UPDATE and DELETE refused on both tables', 'SPEC 8.22.1');
    }

    /**
     * The guards on both tables, as `table:EVENT`.
     *
     * 🛑 Asked through the function the hardening script creates (RM-282).
     * MySQL shows a trigger only to an account holding the TRIGGER privilege,
     * and the hardened account must not hold it, so reading the catalogue
     * directly reports a missing guard exactly where everything is right.
     *
     * The direct read stays for an installation hardened by an earlier
     * release's script. If that cannot see them either, the failure names the
     * script, and running it again creates the function.
     *
     * @return list<string>
     */
    private function guards(): array
    {
        try {
            /** @var object{guards: string|null} $row */
            $row = DB::selectOne('SELECT `docup_audit_guards`() AS `guards`');

            return $row->guards === null ? [] : explode(',', $row->guards);
        } catch (QueryException) {
            /** @var list<object{EVENT_OBJECT_TABLE: string, EVENT_MANIPULATION: string}> $triggers */
            $triggers = DB::select(
                'SELECT EVENT_OBJECT_TABLE, EVENT_MANIPULATION
                   FROM information_schema.TRIGGERS
                  WHERE TRIGGER_SCHEMA = ? AND EVENT_OBJECT_TABLE IN (?, ?)',
                [DB::connection()->getDatabaseName(), 'audit_events', 'audit_anchors'],
            );

            return array_map(
                static fn (object $trigger): string => $trigger->EVENT_OBJECT_TABLE.':'.$trigger->EVENT_MANIPULATION,
                $triggers,
            );
        }
    }
}
