<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Auth\Capability;
use App\Auth\Exceptions\RoleGrantRefused;
use App\Auth\Role;
use App\Auth\RoleGrants;
use App\Auth\RoleResolver;
use App\Auth\Scope;
use App\Http\Controllers\Organisations\Concerns\ManagesMembers;
use App\Models\Project;
use App\Models\User;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Granting and revoking a role from the members page (§12.1; §17 P48 D3,
 * RM-320), with `organisation.role.assign`, as `POST` and `DELETE
 * /api/v3/role-assignments` are. `RoleGrants` decides; a refusal comes back
 * in words.
 *
 * 🛑 Only somebody already in the organisation, and only an organisation or
 * project role, for the reasons `RoleAssignmentController` gives.
 */
final class MemberRolesController
{
    use ManagesMembers;

    /**
     * @param  RoleGrants  $grants  grants and revokes roles (§12.1)
     * @param  RoleResolver  $roles  who is in the organisation
     */
    public function __construct(
        private readonly RoleGrants $grants,
        private readonly RoleResolver $roles,
    ) {}

    /**
     * Give somebody here a role, in the organisation or on one of its projects.
     *
     * @throws NotFoundHttpException when the person may not assign roles here, or the person or project is not this organisation's
     */
    public function store(Request $request, string $organisationSlug): RedirectResponse
    {
        [$actor, $organisation] = $this->membersHolder($request, Capability::OrganisationRoleAssign);

        $validated = $request->validate([
            'user' => ['required', 'uuid'],
            'role' => ['required', Rule::in(Role::grantableInAnOrganisation())],
            'project' => ['nullable', 'uuid'],
        ]);

        $subjectId = Uuid::toBytes((string) $validated['user']);
        abort_unless(in_array($subjectId, $this->roles->peopleIn($organisation->id), true), 404);
        $subject = User::query()->find($subjectId);
        abort_unless($subject instanceof User, 404);

        $role = Role::from((string) $validated['role']);
        $project = null;

        if ($role->scope() === Scope::Project && isset($validated['project'])) {
            $project = Project::query()->whereKey(Uuid::toBytes((string) $validated['project']))->first();
            abort_unless($project instanceof Project && $actor->can(Capability::ProjectView->value, $project) === true, 404);
        }

        try {
            $this->grants->assign($actor, $subject, $role, $organisation, $project);
        } catch (RoleGrantRefused $refused) {
            return back()->withErrors(['member' => RefusalWording::member($refused->identifier())]);
        }

        return back()->with('status', 'granted');
    }

    /**
     * Take one role away.
     *
     * @throws NotFoundHttpException when the person may not assign roles here, or there is no such role here
     */
    public function destroy(Request $request, string $organisationSlug, string $role): RedirectResponse
    {
        [$actor, $organisation] = $this->membersHolder($request, Capability::OrganisationRoleAssign);

        $found = $this->grants->inOrganisationById($organisation->id, $role);
        abort_unless($found !== null, 404);
        $subject = User::query()->find($found->subject_id);
        abort_unless($subject instanceof User, 404);

        $project = null;

        if ($found->scope_type === Scope::Project && $found->scope_id !== null) {
            $project = Project::query()->whereKey($found->scope_id)->first();
            // 🛑 A role on a project this person may not open is not theirs to touch, or to learn of (§8.2.2).
            abort_unless($project instanceof Project && $actor->can(Capability::ProjectView->value, $project) === true, 404);
        }

        try {
            $this->grants->revoke($actor, $subject, $found->role, $organisation, $project);
        } catch (RoleGrantRefused $refused) {
            return back()->withErrors(['member' => RefusalWording::member($refused->identifier())]);
        }

        return back()->with('status', 'revoked');
    }
}
