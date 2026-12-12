<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Doctor\Checks;

use App\Auth\InstallationOwners;
use App\Auth\Role;
use App\Console\Doctor\DoctorCheck;
use App\Console\Doctor\DoctorReport;
use App\Models\RoleAssignment;

/**
 * 🛑 Somebody must be able to create the first organisation.
 *
 * §12 gives `installation.organisation.create` to `installation_owner`
 * alone and §8.13.6 forbids any bearer token from holding it, so an
 * installation with no owner cannot be bootstrapped — not through the
 * dashboard, not through the API, not at all. Phase 33 found that
 * `docup:install` had never written the role, so every installation created
 * before this check was in exactly that state while reporting healthy.
 *
 * A **failure** rather than a warning. A warning is for a configuration
 * that is worse than it could be; this is a product that cannot be used,
 * and §4.3/8's "a self-hoster's first ten minutes decide everything" is
 * the argument for saying so in the loudest register available.
 */
final class InstallationOwnerCheck implements DoctorCheck
{
    public function run(DoctorReport $report): void
    {
        if (! class_exists(RoleAssignment::class)) {
            return;
        }

        /*
         * 🛑 The same class `docup:install` writes through. Two queries would
         * be two definitions of "owned", and the one that drifts is the one in
         * the check nobody reads until something is already wrong.
         */
        $owners = app(InstallationOwners::class)->count();

        if ($owners > 0) {
            $report->pass(
                'Installation owner',
                $owners === 1 ? 'one installation owner' : $owners.' installation owners',
                'SPEC 12',
            );

            return;
        }

        $report->fail(
            'Installation owner',
            'no user holds the installation_owner role, so nobody can create the first '
                .'organisation - installation.organisation.create belongs to that role alone '
                .'and SPEC 8.13.6 forbids any API token from holding it. Run docup:install to '
                .'create the first administrator, or grant the role to an existing account.',
            'SPEC 12',
        );
    }
}
