<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Project;
use App\Models\RoleAssignment;
use App\Models\User;
use App\OAuth\Grants;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 The one writer of `role_assignments` (§8.13.1, §8.13.3, §10.8).
 *
 * A role assignment is a privilege, and §8.13.3 says what has to follow a
 * change to one: "identifier regenerated on authentication and on privilege
 * change, with a permission epoch compared on every request". §10.8 names the
 * epoch and gives it one trigger, "role assignment change". So every write
 * here bumps `permission_epoch` in the same transaction as the row, through
 * {@see Invalidation::bumpPermission()}:
 *
 * - the person's counter, which their dashboard sessions are stamped with,
 *   so the next dashboard request regenerates the session identifier;
 * - the counter of every project the assignment's scope reaches, which is a
 *   term of the reader grant's combined epoch, so a reader whose `members`
 *   level came from the role is re-decided on their next request instead of
 *   when the grant expires.
 *
 * 🛑 **Why a class rather than a rule.** Every writer of a role assignment must
 * bump the epoch (RM-79), and a bump added to each writer is correct only until
 * a writer arrives without it. So the writers delegate here, and an architecture
 * test refuses a write to the table
 * anywhere else. The next writer, whether a dashboard screen, the CLI or
 * §8.13.7's directory reconciliation, gets the bump by calling this class.
 *
 * Granting is audited by the caller, because the caller knows why: an
 * invitation, the installer. Revoking is audited here, because nothing calls
 * this class to revoke that knows more about the revocation than this class
 * does.
 */
final class RoleAssignments
{
    /** @param  Grants  $agentGrants  §8.24.10's grants, ended when a member leaves */
    public function __construct(private readonly Grants $agentGrants = new Grants) {}

    /** §10.8's trigger, as `epoch.bumped` records it. */
    public const string CAUSE = 'role assignment change';

    /** §8.2.9's flag, which changes which assignments apply. */
    public const string INHERITANCE_CAUSE = 'role inheritance change';

    /**
     * Grant one role to one person at one scope.
     *
     * Not idempotent: §10.1's unique key refuses a second identical grant, and
     * the refusal is the caller's to interpret. `InstallationOwners` checks
     * first because the installer re-runs; an invitation accepted twice is
     * refused before it gets here.
     *
     * @param  string|null  $scopeId  raw 16 bytes; null exactly when `$scope`
     *                                is the installation
     * @param  string|null  $organisationId  raw 16 bytes; ignored for the
     *                                       installation scope, whose grants
     *                                       carry no organisation (§10.1)
     * @param  string  $source  §10.1's provenance: `manual`, `invite`,
     *                          `idp_mapping` or `scim`. 🛑 It decides what
     *                          §8.13.7's reconciliation may later remove, so it
     *                          is the caller's statement, never a default
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws \InvalidArgumentException when the scope and its identifier do not
     *                                   pair, the rule §10.1's CHECK constraint
     *                                   enforces, refused here before the write
     */
    public function grant(
        User $user,
        Role $role,
        Scope $scope,
        ?string $scopeId,
        ?string $organisationId,
        string $source,
        ?string $actorId = null,
    ): RoleAssignment {
        if ($scope->requiresSubjectId() !== ($scopeId !== null)) {
            throw new \InvalidArgumentException('A '.$scope->value.'-scope grant '
                .($scope->requiresSubjectId() ? 'needs' : 'takes no').' scope identifier.');
        }

        return DB::transaction(function () use ($user, $role, $scope, $scopeId, $organisationId, $source, $actorId): RoleAssignment {
            $assignment = new RoleAssignment;

            $assignment->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $scope === Scope::Installation ? null : $organisationId,
                'subject_type' => 'user',
                'subject_id' => $user->id,
                'scope_type' => $scope->value,
                'scope_id' => $scopeId,
                'role' => $role->value,
                'source' => $source,
            ])->save();

            $this->bump($assignment, $actorId);

            return $assignment;
        });
    }

    /**
     * Revoke every role a user holds, anywhere (RM-498): erasure leaves the
     * `users` row as an opaque identifier, so its roles would otherwise go
     * on conferring access through any token it still held.
     *
     * Each through {@see self::revoke()}, so each is audited and moves the
     * epoch.
     *
     * @return int the number of assignments revoked
     */
    public function revokeAllFor(User $user, ?string $actorId = null): int
    {
        $assignments = RoleAssignment::query()->withoutGlobalScopes()
            ->where('subject_type', 'user')
            ->where('subject_id', $user->id)
            ->get();

        foreach ($assignments as $assignment) {
            $this->revoke($assignment, $actorId);
        }

        return $assignments->count();
    }

    /**
     * Revoke one role assignment.
     *
     * 🛑 The case Phase 40's exit criterion is about: "A dashboard role revoked
     * mid-session denies on the reader's next request, not at grant expiry."
     *
     * 🛑 The delete and the bump commit together. A reader's request reads the
     * epoch (from the routing snapshot) before it reads the role, so the leak
     * would be a request that sees the **new** epoch and the **old** role: it
     * would mint a `members` grant that the current epoch accepts, for the
     * grant's whole lifetime. Two commits with the bump first would allow
     * exactly that. One commit cannot: a request that sees the new epoch sees
     * the role gone, and one that sees the old epoch can only mint a grant the
     * next request refuses.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public function revoke(RoleAssignment $assignment, ?string $actorId = null): void
    {
        DB::transaction(function () use ($assignment, $actorId): void {
            $assignment->delete();

            $this->bump($assignment, $actorId);

            /*
             * 🛑 §8.24.8 (RM-361): removing someone from an organisation ends
             * the agents they connected there, in the same commit. Only when
             * this was their last role in it: a member who keeps another
             * role still reads as themselves, and so does their agent.
             */
            $remaining = RoleAssignment::query()
                ->withoutGlobalScopes()
                ->where('organisation_id', $assignment->organisation_id)
                ->where('subject_id', $assignment->subject_id)
                ->exists();

            if (! $remaining && $assignment->organisation_id !== null) {
                $this->agentGrants->revokeForUser($assignment->subject_id, $assignment->organisation_id, 'member_removed');
            }

            Audit::record(
                action: 'role.revoked',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $assignment->organisation_id,
                actorId: $actorId,
                subjectType: 'role_assignment',
                subjectId: $assignment->id,
                // §8.22.5: fixed vocabulary only. The person is the row's
                // subject, which the audit chain already names by id.
                payload: [
                    'role' => $assignment->role->value,
                    'scope' => $assignment->scope_type->value,
                    'source' => $assignment->source,
                ],
            );
        });
    }

    /**
     * §8.2.9's inheritance flag changed on a project, so a different set of
     * assignments applies to it.
     *
     * 🛑 No row of `role_assignments` changes, and every organisation-scope
     * holder gains or loses their roles on this project. That is a privilege
     * change for each of them and a level change for their readers, so it
     * bumps the same counters a grant or a revoke would: the holders', and
     * this project's.
     *
     * Called by {@see Project::setOrganisationRoleInheritance()} inside the
     * transaction that flips the flag.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     */
    public function inheritanceChanged(Project $project, ?string $actorId = null): void
    {
        $holders = [];

        foreach (DB::table('role_assignments')
            ->where('subject_type', 'user')
            ->where('scope_type', Scope::Organisation->value)
            ->where('scope_id', $project->organisation_id)
            ->distinct()
            ->pluck('subject_id') as $subject) {
            if (is_string($subject)) {
                $holders[] = $subject;
            }
        }

        Invalidation::bumpPermission(
            cause: self::INHERITANCE_CAUSE,
            userIds: $holders,
            reach: Scope::Project,
            scopeId: $project->id,
            organisationId: $project->organisation_id,
            actorId: $actorId,
        );
    }

    /**
     * 🛑 RM-227 (§10.8): an organisation's members lose what it granted
     * them, so their dashboard sessions are regenerated.
     *
     * An organisation's hard delete cascades `role_assignments` and
     * `team_members` through foreign keys, and a cascade calls no code, so
     * nothing bumped a permission epoch: a member's session kept the
     * privileges an organisation that no longer exists had given it. The
     * caller runs this before the delete, while the rows naming the members
     * still exist, and inside its own transaction, so a purge that fails
     * bumps nothing.
     *
     * Only `user` subjects: a group or a token holds no dashboard session.
     *
     * @param  string  $organisationId  raw 16 bytes
     */
    public function organisationPurged(string $organisationId): void
    {
        $people = [];

        $assigned = DB::table('role_assignments')
            ->where('organisation_id', $organisationId)
            ->where('subject_type', 'user')
            ->pluck('subject_id');

        $members = DB::table('team_members')
            ->where('organisation_id', $organisationId)
            ->pluck('user_id');

        foreach ([...$assigned, ...$members] as $id) {
            if (is_string($id)) {
                $people[] = $id;
            }
        }

        Invalidation::bumpPermission(
            cause: self::CAUSE,
            userIds: $people,
            organisationId: $organisationId,
        );
    }

    /**
     * 🛑 RM-685 (§8.22.6): a purged project's role assignments go with it, and
     * the people who held them have their permission epoch moved, as a
     * removal here always does. They referenced the project by scope alone,
     * so the purge's cascade never reached them.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string  $organisationId  raw 16 bytes
     */
    public function projectPurged(string $projectId, string $organisationId): void
    {
        $assigned = DB::table('role_assignments')->where('scope_type', 'project')->where('scope_id', $projectId);
        $people = array_values(array_filter(
            (clone $assigned)->where('subject_type', 'user')->pluck('subject_id')->all(),
            'is_string',
        ));

        $assigned->delete();

        Invalidation::bumpPermission(cause: self::CAUSE, userIds: $people, organisationId: $organisationId);
    }

    /** The bump every write here makes, reached from the assignment's own scope. */
    private function bump(RoleAssignment $assignment, ?string $actorId): void
    {
        Invalidation::bumpPermission(
            cause: self::CAUSE,
            /*
             * Only a `user` subject holds a dashboard session. §10.1's enum
             * also admits `group` and `api_token`; neither has a session to
             * regenerate, and §12.1 resolves neither onto a reader today, so
             * the project bump is what they would need if one ever does.
             */
            userIds: $assignment->subject_type === 'user' ? [$assignment->subject_id] : [],
            reach: $assignment->scope_type,
            scopeId: $assignment->scope_id,
            organisationId: $assignment->organisation_id,
            actorId: $actorId,
        );
    }
}
