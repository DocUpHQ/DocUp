<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Exceptions\RoleGrantRefused;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 Granting and revoking a role directly, by a person whose authority is
 * checked (RM-131 C-11 and RM-22 O-01).
 *
 * Without it a role reaches a person only by invitation or by the installer, so
 * an installation cannot hand `installation_security_admin` to a second person,
 * which is the one move §8.13.2's separation of duty needs. This is the
 * supported route, and it carries the same authority rule
 * an invitation does: the grantor must hold the capability that governs the
 * role's scope — `installation.user.manage`, `organisation.role.assign`, or
 * `project.role.assign` — so running a command on the host is not a role.
 *
 * It refuses one revocation outright: the last `installation_owner`, without
 * whom nobody can create an organisation (§12). Holding both separated roles
 * is allowed and reported; see {@see SeparationOfDuty}.
 */
final readonly class RoleGrants
{
    /**
     * @param  RoleAssignments  $assignments  where a role is granted and revoked
     * @param  RoleResolver  $roles  whether the actor may grant at that scope
     */
    public function __construct(
        private RoleAssignments $assignments = new RoleAssignments,
        private RoleResolver $roles = new RoleResolver,
    ) {}

    /**
     * Whether this person may grant (and so revoke) a role at this scope.
     *
     * The one definition, shared with {@see Invitations}: an invitation is a
     * deferred grant, and two rules for one authority would drift.
     *
     * @param  string|null  $organisationId  raw 16 bytes, for organisation and project scope
     * @param  string|null  $scopeId  raw 16 bytes: the organisation or project
     */
    public function mayGrant(User $actor, Scope $scope, ?string $organisationId, ?string $scopeId): bool
    {
        return match ($scope) {
            Scope::Installation => $this->roles->allows($actor, Capability::InstallationUserManage),
            Scope::Organisation => $organisationId !== null
                && $this->roles->allows($actor, Capability::OrganisationMemberInvite, organisationId: $organisationId)
                && $this->roles->allows($actor, Capability::OrganisationRoleAssign, organisationId: $organisationId),
            Scope::Project => $this->mayGrantOnProject($actor, $organisationId, $scopeId),
            // No role belongs to a collection yet (§8.2.5).
            Scope::Collection => false,
        };
    }

    /**
     * Grant a role. Idempotent: a role already held there is returned as is.
     *
     * @throws RoleGrantRefused when the scope is missing or the actor may not grant the role
     */
    public function assign(
        User $actor,
        User $subject,
        Role $role,
        ?Organisation $organisation = null,
        ?Project $project = null,
    ): RoleAssignment {
        [$scopeId, $organisationId] = $this->scopeOf($role, $organisation, $project);

        if (! $this->mayGrant($actor, $role->scope(), $organisationId, $scopeId)) {
            throw RoleGrantRefused::mayNotGrant($role);
        }

        $existing = $this->held($subject, $role, $scopeId);

        if ($existing instanceof RoleAssignment) {
            return $existing;
        }

        return DB::transaction(function () use ($actor, $subject, $role, $scopeId, $organisationId): RoleAssignment {
            $assignment = $this->assignments->grant(
                user: $subject,
                role: $role,
                scope: $role->scope(),
                scopeId: $scopeId,
                organisationId: $organisationId,
                source: 'manual',
                actorId: $actor->id,
            );

            // §8.22.4: the grant and its record in one transaction.
            Audit::record(
                action: 'role.granted',
                actorType: ActorType::User,
                organisationId: $role->scope() === Scope::Installation ? null : $organisationId,
                actorId: $actor->id,
                subjectType: 'role_assignment',
                subjectId: $assignment->id,
                payload: ['role' => $role->value, 'scope' => $role->scope()->value, 'source' => 'manual'],
            );

            return $assignment;
        });
    }

    /**
     * Revoke a role held directly.
     *
     * @throws RoleGrantRefused when the actor may not, the role is not held,
     *                          or it is the installation's last owner or the
     *                          organisation's last administrator
     */
    public function revoke(
        User $actor,
        User $subject,
        Role $role,
        ?Organisation $organisation = null,
        ?Project $project = null,
    ): void {
        [$scopeId, $organisationId] = $this->scopeOf($role, $organisation, $project);

        if (! $this->mayGrant($actor, $role->scope(), $organisationId, $scopeId)) {
            throw RoleGrantRefused::mayNotGrant($role);
        }

        $existing = $this->held($subject, $role, $scopeId);

        if (! $existing instanceof RoleAssignment) {
            throw RoleGrantRefused::notHeld($role);
        }

        if ($role === Role::InstallationOwner) {
            /*
             * 🛑 Never an installation without an owner, under a lock on the
             * owners' rows, as RM-341 does for an organisation's
             * administrators: two owners revoking each other at once each
             * counted two, and both succeeded (RM-788, B06-16).
             */
            DB::transaction(function () use ($existing, $actor): void {
                RoleAssignment::query()
                    ->where('scope_type', Scope::Installation->value)
                    ->where('role', Role::InstallationOwner->value)
                    ->lockForUpdate()
                    ->get(['id']);

                if ((new InstallationOwners($this->assignments))->count() <= 1) {
                    throw RoleGrantRefused::lastOwner();
                }

                $this->assignments->revoke($existing, $actor->id);
            });

            return;
        }

        if ($role !== Role::OrgAdmin || $organisationId === null) {
            $this->assignments->revoke($existing, $actor->id);

            return;
        }

        /*
         * 🛑 RM-341: never an organisation without an administrator. The count
         * and the removal are one transaction, under a lock on the
         * organisation's row: two administrators removing each other at the
         * same moment would otherwise each count two, and both succeed.
         */
        DB::transaction(function () use ($existing, $actor, $organisationId): void {
            Organisation::query()->whereKey($organisationId)->lockForUpdate()->first();

            if ($this->administratorCount($organisationId) <= 1) {
                throw RoleGrantRefused::lastOrganisationAdministrator();
            }

            $this->assignments->revoke($existing, $actor->id);
        });
    }

    /**
     * 🛑 The first `org_admin` of an organisation nobody belongs to yet, by
     * the person who created it (RM-22).
     *
     * The authority here is the creation itself —
     * `installation.organisation.create` — and it lasts exactly as long as
     * the organisation has no member. It is for a creator who holds no other
     * authority in the organisation.
     *
     * 🛑 An installation owner needs none of this. Their role carries every
     * capability an organisation administrator holds, in every organisation
     * ({@see Role::InstallationOwner}), so {@see self::assign()} and
     * {@see self::revoke()} let them grant or remove any role in any tenant.
     * An earlier version of this comment said they could seat one
     * administrator and never a second, which was not true (RM-788, B06-15);
     * SeparationOfDutyTest states what they may do.
     *
     * @throws RoleGrantRefused
     */
    public function grantFirstAdministrator(User $actor, User $subject, Organisation $organisation): RoleAssignment
    {
        if ($actor->can(Capability::InstallationOrganisationCreate->value) !== true
            || DB::table('role_assignments')->where('organisation_id', $organisation->id)->exists()) {
            throw RoleGrantRefused::mayNotGrant(Role::OrgAdmin);
        }

        return DB::transaction(function () use ($actor, $subject, $organisation): RoleAssignment {
            $assignment = $this->assignments->grant(
                user: $subject,
                role: Role::OrgAdmin,
                scope: Scope::Organisation,
                scopeId: $organisation->id,
                organisationId: $organisation->id,
                source: 'manual',
                actorId: $actor->id,
            );

            Audit::record(
                action: 'role.granted',
                actorType: ActorType::User,
                organisationId: $organisation->id,
                actorId: $actor->id,
                subjectType: 'role_assignment',
                subjectId: $assignment->id,
                payload: ['role' => Role::OrgAdmin->value, 'scope' => 'organisation', 'source' => 'manual', 'first_administrator' => true],
            );

            return $assignment;
        });
    }

    /**
     * Every role held, for `docup:roles:list`: who, what, where, and how it
     * was granted. Optionally one organisation's grants (and the
     * installation's, which apply everywhere).
     *
     * @param  string|null  $organisationId  raw 16 bytes
     * @return list<array{email: string, role: string, scope: string, scope_name: string|null, source: string}>
     */
    public function listing(?string $organisationId = null): array
    {
        $rows = DB::table('role_assignments')
            ->join('users', 'users.id', '=', 'role_assignments.subject_id')
            ->leftJoin('organisations', function ($join): void {
                $join->on('organisations.id', '=', 'role_assignments.scope_id')
                    ->where('role_assignments.scope_type', '=', Scope::Organisation->value);
            })
            ->leftJoin('projects', function ($join): void {
                $join->on('projects.id', '=', 'role_assignments.scope_id')
                    ->where('role_assignments.scope_type', '=', Scope::Project->value);
            })
            ->where('role_assignments.subject_type', 'user')
            ->when($organisationId !== null, function ($query) use ($organisationId): void {
                $query->where(function ($inner) use ($organisationId): void {
                    $inner->where('role_assignments.organisation_id', $organisationId)
                        ->orWhere('role_assignments.scope_type', Scope::Installation->value);
                });
            })
            ->orderBy('role_assignments.scope_type')
            ->orderBy('users.email')
            ->get([
                'users.email',
                'role_assignments.role',
                'role_assignments.scope_type',
                'role_assignments.source',
                'organisations.slug as organisation_slug',
                'projects.slug as project_slug',
            ]);

        $listing = [];

        foreach ($rows as $row) {
            $listing[] = [
                'email' => (string) $row->email,
                'role' => (string) $row->role,
                'scope' => (string) $row->scope_type,
                'scope_name' => is_string($row->organisation_slug) ? $row->organisation_slug
                    : (is_string($row->project_slug) ? $row->project_slug : null),
                'source' => (string) $row->source,
            ];
        }

        return $listing;
    }

    /**
     * The scope identifier and organisation a role is held under.
     *
     * @return array{0: string|null, 1: string|null}
     *
     * @throws RoleGrantRefused when the role's scope needs a subject that was not named
     */
    private function scopeOf(Role $role, ?Organisation $organisation, ?Project $project): array
    {
        return match ($role->scope()) {
            Scope::Installation => [null, null],
            Scope::Organisation => $organisation instanceof Organisation
                ? [$organisation->id, $organisation->id]
                : throw RoleGrantRefused::needsScope($role),
            Scope::Project => $project instanceof Project
                ? [$project->id, $project->organisation_id]
                : throw RoleGrantRefused::needsScope($role),
            Scope::Collection => throw RoleGrantRefused::needsScope($role),
        };
    }

    /**
     * Every role held by a person in an organisation, at its own scope and on
     * its projects: who is in it, and with what (§8.2.3, §12.1).
     *
     * 🛑 Expired assignments are left out: an expired assignment is not a
     * role, which is the clause {@see RoleResolver::peopleIn()} keeps too.
     * Group and token subjects are left out: they are not people.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @return list<RoleAssignment>
     */
    public function inOrganisation(string $organisationId): array
    {
        return array_values(RoleAssignment::query()
            ->where('organisation_id', $organisationId)
            ->where('subject_type', 'user')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->all());
    }

    /**
     * One person's role in an organisation, by the assignment's identifier.
     *
     * 🛑 §8.2.2: an assignment in another organisation, or a group's, or an
     * expired one, answers null exactly as an unknown identifier does.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string  $reference  the assignment's identifier, as text
     */
    public function inOrganisationById(string $organisationId, string $reference): ?RoleAssignment
    {
        $id = Uuid::tryToBytes($reference);

        return $id === null ? null : RoleAssignment::query()
            ->whereKey($id)
            ->where('organisation_id', $organisationId)
            ->where('subject_type', 'user')
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->first();
    }

    /** How many live administrators an organisation has, held directly. */
    /**
     * How many people hold the organisation's administrator role directly
     * and unexpired: what RM-341's guard counts, and what the Members page
     * reads so it never offers a removal that would be refused.
     */
    public function administratorCount(string $organisationId): int
    {
        return RoleAssignment::query()
            ->where('organisation_id', $organisationId)
            ->where('subject_type', 'user')
            ->where('scope_type', Scope::Organisation->value)
            ->where('scope_id', $organisationId)
            ->where('role', Role::OrgAdmin->value)
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->count();
    }

    private function held(User $subject, Role $role, ?string $scopeId): ?RoleAssignment
    {
        return RoleAssignment::query()
            ->where('subject_type', 'user')
            ->where('subject_id', $subject->id)
            ->where('scope_type', $role->scope()->value)
            ->where('role', $role->value)
            ->when(
                $scopeId === null,
                fn ($query) => $query->whereNull('scope_id'),
                fn ($query) => $query->where('scope_id', $scopeId),
            )
            ->first();
    }

    /** The project must be the organisation's own: a foreign id grants nothing. */
    private function mayGrantOnProject(User $actor, ?string $organisationId, ?string $projectId): bool
    {
        if ($organisationId === null || $projectId === null) {
            return false;
        }

        $project = Project::query()->whereKey($projectId)->where('organisation_id', $organisationId)->first();

        return $project instanceof Project && $this->roles->allows($actor, Capability::ProjectRoleAssign, $project);
    }
}
