<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Auth\SeparationOfDuty;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Models\RoleAssignment;

/**
 * The doctor's "Separation of duty" check (SPEC 8.13.2).
 */
final class SeparationOfDutyCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        if (! class_exists(RoleAssignment::class)) {
            return;
        }

        $duty = app(SeparationOfDuty::class);
        $admins = $duty->securityAdmins();

        if ($admins === 0) {
            $report->warn(
                'Separation of duty',
                'nobody holds installation_security_admin, so installation identity providers and the '
                    .'audit export have no holder. Grant it with docup:roles:assign <email> '
                    .'installation_security_admin --as=<your email>.',
                'SPEC 8.13.2',
            );

            return;
        }

        $combined = $duty->combined();

        if ($combined > 0) {
            $report->warn(
                'Separation of duty',
                ($combined === 1 ? 'one person holds' : $combined.' people hold')
                    .' both installation_owner and installation_security_admin. Expected on a '
                    .'single-operator installation; otherwise grant installation_security_admin to '
                    .'someone else with docup:roles:assign <email> installation_security_admin --as=<your email> '
                    .'and remove it from the owner with docup:roles:revoke <email> installation_security_admin '
                    .'--as=<your email>.',
                'SPEC 8.13.2',
            );

            return;
        }

        $report->pass(
            'Separation of duty',
            ($admins === 1 ? 'one security administrator' : $admins.' security administrators')
                .', none of them an installation owner',
            'SPEC 8.13.2',
        );
    }
}
