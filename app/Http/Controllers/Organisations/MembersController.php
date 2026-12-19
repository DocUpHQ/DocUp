<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Auth\Capability;
use App\Auth\Role;
use App\Auth\RoleGrants;
use App\Auth\Scope;
use App\Http\Controllers\Organisations\Concerns\ManagesMembers;
use App\Models\Invitation;
use App\Models\Project;
use App\Models\RoleAssignment;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The organisation's people, their roles, and its open invitations in the
 * dashboard (§8.2.3, §8.2.4, §12.1; §17 P48 D3, RM-320).
 *
 * Read with `organisation.view`, as `GET /api/v3/role-assignments` is. Roles
 * are changed by {@see MemberRolesController} and invitations by
 * {@see InvitationsController}; this page only shows what they may do.
 */
final class MembersController
{
    use ManagesMembers;

    /** @param  RoleGrants  $grants  who holds which role (§12.1) */
    public function __construct(private readonly RoleGrants $grants) {}

    /**
     * Everybody with a role here, each role in words, and what this person
     * may change.
     *
     * @throws NotFoundHttpException when the person may not view the organisation
     */
    public function index(Request $request, string $organisationSlug): Response
    {
        [$actor, $organisation] = $this->membersHolder($request, Capability::OrganisationView);
        $assign = $actor->can(Capability::OrganisationRoleAssign->value, $organisation->id) === true;
        $invite = $actor->can(Capability::OrganisationMemberInvite->value, $organisation->id) === true;

        $projects = Project::query()->orderBy('name')->get()
            ->filter(static fn (Project $project): bool => $actor->can(Capability::ProjectView->value, $project) === true)
            ->keyBy(static fn (Project $project): string => $project->id);

        $assignments = $this->grants->inOrganisation($organisation->id);
        $users = User::query()
            ->whereIn('id', array_map(static fn (RoleAssignment $a): string => $a->subject_id, $assignments))
            ->get()
            ->keyBy(static fn (User $user): string => $user->id);

        $people = [];

        // RM-341: the last administrator's role is shown, not offered for removal.
        $lastAdministrator = $this->grants->administratorCount($organisation->id) <= 1;

        foreach ($assignments as $assignment) {
            $user = $users->get($assignment->subject_id);

            if (! $user instanceof User) {
                continue;
            }

            $where = self::where($assignment->scope_type, $assignment->scope_id, $projects->all());

            // 🛑 A role on a project this person may not open is not shown: its name is not theirs to learn (§8.2.2).
            if ($where === false) {
                continue;
            }

            $people[$user->id] ??= ['id' => (string) $user->uuid, 'name' => (string) $user->name, 'email' => (string) $user->email, 'roles' => []];
            $people[$user->id]['roles'][] = [
                'id' => (string) $assignment->uuid,
                'role' => $assignment->role->value,
                'project' => $where,
                'last_admin' => $lastAdministrator
                    && $assignment->role === Role::OrgAdmin
                    && $assignment->scope_type === Scope::Organisation,
            ];
        }

        usort($people, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));

        return Inertia::render('Organisations/Members', [
            'organisation' => ['slug' => $organisationSlug],
            'people' => $people,
            'invitations' => $invite ? self::invitations($projects->all()) : [],
            'roles' => array_map(static fn (string $role): array => [
                'value' => $role,
                'project' => Role::from($role)->scope() === Scope::Project,
            ], Role::grantableInAnOrganisation()),
            'projects' => $projects->map(static fn (Project $p): array => ['id' => (string) $p->uuid, 'name' => (string) $p->name])->values()->all(),
            'me' => (string) $actor->uuid,
            'may' => ['assign' => $assign, 'invite' => $invite],
            // The acceptance link, once, straight after it was issued (§8.2.4).
            'issued' => $request->session()->get('members.issued'),
            'status' => $request->session()->get('status'),
            't' => __('dashboard.members', ['organisation' => $organisation->name]),
        ]);
    }

    /**
     * The organisation's open invitations.
     *
     * @param  array<string, Project>  $projects  the projects this person may open, by raw id
     * @return list<array{id: string, email: string, role: string, project: string|null, expires_on: string}>
     */
    private static function invitations(array $projects): array
    {
        $rows = [];

        $open = Invitation::query()
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')
            ->get();

        foreach ($open as $invitation) {
            $where = self::where($invitation->scope_type, $invitation->scope_id, $projects);

            if ($where !== false) {
                $rows[] = [
                    'id' => (string) $invitation->uuid,
                    'email' => $invitation->email,
                    'role' => $invitation->role->value,
                    'project' => $where,
                    'expires_on' => (string) $invitation->expires_at?->toDateString(),
                ];
            }
        }

        return $rows;
    }

    /**
     * Where a role applies: null for the organisation, a project's name, or
     * false for a project this person may not open.
     *
     * @param  array<string, Project>  $projects
     */
    private static function where(Scope $scope, ?string $scopeId, array $projects): string|false|null
    {
        if ($scope !== Scope::Project) {
            return null;
        }

        $project = $scopeId === null ? null : ($projects[$scopeId] ?? null);

        return $project instanceof Project ? (string) $project->name : false;
    }
}
