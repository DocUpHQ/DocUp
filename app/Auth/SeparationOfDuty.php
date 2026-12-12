<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.13.2's separation of duty, as something a person can see (Phase 42,
 * RM-131 C-11).
 *
 * > "`installation_security_admin` MUST hold IdP configuration and audit
 * > export as a **separation of duty** from `installation_owner`. On a fresh
 * > single-operator install the owner holds both, and `doctor` MUST surface
 * > the combination as a finding."
 *
 * Until Phase 42 the role existed and nothing used it: `docup:install` never
 * granted it, so a fresh installation had nobody who could configure an
 * installation-scope identity provider or export the audit log through the
 * dashboard, and no check said so. This class is the one definition of the
 * two facts the doctor and the role commands report — who holds both roles,
 * and whether anybody holds the second at all — so the warning a role
 * command prints and the finding the doctor shows cannot disagree.
 *
 * It warns rather than refuses, by the specification's own sentence: a
 * single-operator installation must be able to hold both, and refusing would
 * leave it with no security administrator instead of a flagged one.
 */
final readonly class SeparationOfDuty
{
    /** @param  RoleAssignments  $assignments  where the separated role is granted, as every role is */
    public function __construct(
        private RoleAssignments $assignments = new RoleAssignments,
    ) {}

    /**
     * The other half of a separated pair, or null when the role is not one.
     */
    public static function separatedFrom(Role $role): ?Role
    {
        return match ($role) {
            Role::InstallationOwner => Role::InstallationSecurityAdmin,
            Role::InstallationSecurityAdmin => Role::InstallationOwner,
            default => null,
        };
    }

    /**
     * How many people hold both separated roles.
     */
    public function combined(): int
    {
        return DB::table('role_assignments as owner')
            ->join('role_assignments as security', function ($join): void {
                $join->on('security.subject_id', '=', 'owner.subject_id')
                    ->where('security.subject_type', '=', 'user')
                    ->where('security.scope_type', '=', Scope::Installation->value)
                    ->where('security.role', '=', Role::InstallationSecurityAdmin->value);
            })
            ->where('owner.subject_type', 'user')
            ->where('owner.scope_type', Scope::Installation->value)
            ->where('owner.role', Role::InstallationOwner->value)
            ->distinct()
            ->count('owner.subject_id');
    }

    /**
     * Whether this person holds both separated roles.
     */
    public function holdsBoth(User $user): bool
    {
        return DB::table('role_assignments')
            ->where('subject_type', 'user')
            ->where('subject_id', $user->id)
            ->where('scope_type', Scope::Installation->value)
            ->whereIn('role', [Role::InstallationOwner->value, Role::InstallationSecurityAdmin->value])
            ->distinct()
            ->count('role') === 2;
    }

    /**
     * How many people hold `installation_security_admin`.
     */
    public function securityAdmins(): int
    {
        return DB::table('role_assignments')
            ->where('subject_type', 'user')
            ->where('scope_type', Scope::Installation->value)
            ->where('role', Role::InstallationSecurityAdmin->value)
            ->distinct()
            ->count('subject_id');
    }

    /**
     * The installer's grant: on a fresh single-operator installation the
     * owner also holds the security-administrator role, so identity-provider
     * configuration and the audit export have a holder from the first minute.
     * Idempotent, like the owner grant beside it.
     */
    public function grantFirstSecurityAdmin(User $user, string $via): RoleAssignment
    {
        $existing = RoleAssignment::query()
            ->where('subject_type', 'user')
            ->where('subject_id', $user->id)
            ->where('scope_type', Scope::Installation->value)
            ->where('role', Role::InstallationSecurityAdmin->value)
            ->first();

        if ($existing instanceof RoleAssignment) {
            return $existing;
        }

        return DB::transaction(function () use ($user, $via): RoleAssignment {
            $assignment = $this->assignments->grant(
                user: $user,
                role: Role::InstallationSecurityAdmin,
                scope: Scope::Installation,
                scopeId: null,
                organisationId: null,
                // §8.13.7's reconciliation strips only the rows it owns; a
                // directory sync must never take the installer's grant away.
                source: 'manual',
            );

            Audit::record(
                action: 'installation.security_admin.granted',
                actorType: ActorType::System,
                subjectType: 'role_assignment',
                subjectId: $assignment->id,
                payload: ['role' => Role::InstallationSecurityAdmin->value, 'via' => $via],
            );

            return $assignment;
        });
    }
}
