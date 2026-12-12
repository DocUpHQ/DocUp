<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Operations\SchemaPrivileges;

/**
 * 🛑 §8.22.1, Phase 38 (D2-03): the application's database account cannot
 * change a table's definition.
 *
 * The check above finds the triggers. This one finds out whether they
 * mean anything: an account holding `TRIGGER` drops them, one holding
 * `ALTER` drops a partition of the log, and one holding `DROP` truncates
 * it. None of those fire a row trigger. The MySQL image grants the
 * application's user ALL on its schema, so until
 * `deploy/mysql/init/30-application-principal.sql` is applied this fails on
 * every installation, which is the point.
 *
 * A FAILURE, for the reason the check above gives: a log the application
 * can quietly rewrite, while it verifies, is worse than none.
 *
 * Read from the account's own grants rather than by trying a statement,
 * because a probe that tries `ALTER` succeeds by changing the table.
 */
final class AuditPrincipalCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        $name = 'Application cannot alter the audit log';

        try {
            $account = SchemaPrivileges::account();
            $held = SchemaPrivileges::held();
            $roles = SchemaPrivileges::viaRoles();
        } catch (\Throwable $thrown) {
            $report->fail($name, 'could not read the account\'s grants: '.$thrown->getMessage(), 'SPEC 8.22.1');

            return;
        }

        if ($held !== []) {
            $report->fail(
                $name,
                $account.' holds '.implode(', ', $held).' on this schema, so it can remove the guards above. '
                .'Apply deploy/mysql/init/30-application-principal.sql as a database administrator, '
                .'after migrations; upgrades and restores then run as the database\'s owner',
                'SPEC 8.22.1',
            );

            return;
        }

        if ($roles) {
            $report->warn(
                $name,
                $account.' takes privileges from a role, which this check cannot see through. '
                .'Confirm the role grants none of: '.implode(', ', SchemaPrivileges::DEFINITION),
                'SPEC 8.22.1',
            );

            return;
        }

        $report->pass($name, $account.' holds no privilege that changes a table\'s definition', 'SPEC 8.22.1');
    }
}
