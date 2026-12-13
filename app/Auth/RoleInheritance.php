<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Exceptions\InheritanceChangeRefused;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.2.9's inheritance opt-out, with its optional dual approval (Phase 42,
 * RM-77 A-13).
 *
 * > "Projects MUST be able to opt out of organisation-level role inheritance
 * > by a single audited flag, with optional dual approval. That flag is the
 * > only escape from additive inheritance."
 *
 * {@see Project::setOrganisationRoleInheritance()} has always flipped the flag,
 * audited it and moved the permission epoch in one transaction; nothing called
 * it. This is the caller, and the second-person rule around it:
 *
 * - The actor needs `project.inheritance.override` on the project.
 * - When the organisation has `inheritance_change_approval` on, a change is a
 *   **request** until a different person holding the same capability approves
 *   it. Approving one's own request is refused, because a second approver who
 *   can be the first is no second approver.
 * - A request lapses after {@see self::REQUEST_DAYS}, and a newer request for
 *   the project supersedes an older pending one, so an approval always applies
 *   the latest intent rather than a stale one.
 */
final readonly class RoleInheritance
{
    /** A request waits this long for its second approver, then lapses. */
    public const int REQUEST_DAYS = 7;

    /**
     * Change the flag, or ask for the change when the organisation requires a
     * second approver.
     *
     * @return array{state: 'applied'|'requested'|'unchanged', request: string|null}
     *                                                                               `request` is the pending request's id as hex
     *
     * @throws InheritanceChangeRefused
     */
    public function change(User $actor, Project $project, bool $inherit): array
    {
        if ($actor->can(Capability::ProjectInheritanceOverride->value, $project) !== true) {
            throw InheritanceChangeRefused::notAuthorised();
        }

        if ((bool) $project->inherit_organisation_roles === $inherit) {
            return ['state' => 'unchanged', 'request' => null];
        }

        if (! $this->needsApproval($project)) {
            $project->setOrganisationRoleInheritance($inherit, $actor->id);

            return ['state' => 'applied', 'request' => null];
        }

        $id = Uuid::v7();

        DB::transaction(function () use ($actor, $project, $inherit, $id): void {
            DB::table('role_inheritance_requests')
                ->where('project_id', $project->id)
                ->where('state', 'pending')
                ->update(['state' => 'superseded', 'updated_at' => now()]);

            DB::table('role_inheritance_requests')->insert([
                'id' => $id,
                'organisation_id' => $project->organisation_id,
                'project_id' => $project->id,
                'inherit' => $inherit,
                'requested_by' => $actor->id,
                'state' => 'pending',
                'expires_at' => now()->addDays(self::REQUEST_DAYS),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            Audit::record(
                action: 'project.role_inheritance.requested',
                actorType: ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actor->id,
                subjectType: 'project',
                subjectId: $project->id,
                payload: ['to' => $inherit, 'request' => bin2hex($id)],
            );
        });

        return ['state' => 'requested', 'request' => bin2hex($id)];
    }

    /**
     * 🛑 The second approval, by someone other than the requester.
     *
     * @param  string  $requestId  hex, as {@see self::change()} returned it
     *
     * @throws InheritanceChangeRefused
     */
    public function approve(User $approver, string $requestId): Project
    {
        $bytes = ctype_xdigit($requestId) && strlen($requestId) === 32 ? (string) hex2bin($requestId) : null;
        $request = $bytes === null ? null : DB::table('role_inheritance_requests')->where('id', $bytes)->first();

        if ($request === null || $request->state !== 'pending' || now()->greaterThanOrEqualTo((string) $request->expires_at)) {
            throw InheritanceChangeRefused::notPending();
        }

        $project = Project::query()->whereKey($request->project_id)->first();

        if (! $project instanceof Project || $approver->can(Capability::ProjectInheritanceOverride->value, $project) !== true) {
            throw InheritanceChangeRefused::notAuthorised();
        }

        if ($request->requested_by === $approver->id) {
            throw InheritanceChangeRefused::ownRequest();
        }

        DB::transaction(function () use ($approver, $project, $request, $bytes): void {
            $claimed = DB::table('role_inheritance_requests')
                ->where('id', $bytes)
                ->where('state', 'pending')
                ->update(['state' => 'approved', 'decided_by' => $approver->id, 'decided_at' => now(), 'updated_at' => now()]);

            // A concurrent approval or a newer request got there first.
            if ($claimed !== 1) {
                throw InheritanceChangeRefused::notPending();
            }

            $project->setOrganisationRoleInheritance((bool) $request->inherit, $approver->id);

            Audit::record(
                action: 'project.role_inheritance.approved',
                actorType: ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $approver->id,
                subjectType: 'project',
                subjectId: $project->id,
                payload: ['to' => (bool) $request->inherit, 'request' => bin2hex((string) $bytes)],
            );
        });

        return $project->refresh();
    }

    /**
     * Turn the organisation's second-approver rule on or off.
     *
     * @throws InheritanceChangeRefused
     */
    public function requireApproval(User $actor, Organisation $organisation, bool $required): void
    {
        if ($actor->can(Capability::OrganisationUpdate->value, $organisation->id) !== true) {
            throw InheritanceChangeRefused::notAuthorisedForOrganisation();
        }

        if ((bool) $organisation->getAttribute('inheritance_change_approval') === $required) {
            return;
        }

        DB::transaction(function () use ($actor, $organisation, $required): void {
            DB::table('organisations')
                ->where('id', $organisation->id)
                ->update(['inheritance_change_approval' => $required, 'updated_at' => now()]);

            Audit::record(
                action: 'organisation.inheritance_approval.changed',
                actorType: ActorType::User,
                organisationId: $organisation->id,
                actorId: $actor->id,
                subjectType: 'organisation',
                subjectId: $organisation->id,
                payload: ['to' => $required],
            );
        });
    }

    private function needsApproval(Project $project): bool
    {
        return (bool) DB::table('organisations')
            ->where('id', $project->organisation_id)
            ->value('inheritance_change_approval');
    }
}
