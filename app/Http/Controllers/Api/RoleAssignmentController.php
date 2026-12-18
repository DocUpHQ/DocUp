<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Exceptions\RoleGrantRefused;
use App\Auth\Role;
use App\Auth\RoleGrants;
use App\Auth\RoleResolver;
use App\Auth\Scope;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who holds which role in the organisation (§8.2.3, §12.1, §8.19.1).
 *
 * Read with `organisation.view`; granted and revoked with
 * `organisation.role.assign`. `RoleGrants` decides every change, so a token
 * is refused exactly where the CLI and the dashboard are.
 *
 * - 🛑 Only organisation and project roles. An installation role is never
 *   granted through a token (§8.13.6): the token's owner may be the
 *   installation's owner, and the endpoint would then hand the installation
 *   to whoever holds the token.
 * - 🛑 Only somebody already in the organisation. A newcomer arrives by
 *   invitation (§8.2.4), and a person of another organisation answers 404, so
 *   the endpoint tells nobody which identifiers belong to a person elsewhere
 *   (§8.2.2).
 */
final class RoleAssignmentController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  RoleGrants  $grants  grants and revokes roles (§12.1)
     * @param  RoleResolver  $roles  who is in the organisation
     */
    public function __construct(
        private readonly RoleGrants $grants,
        private readonly RoleResolver $roles,
    ) {}

    /**
     * Every role a person holds in the organisation and on its projects.
     */
    public function index(Request $request): JsonResponse
    {
        $assignments = $this->grants->inOrganisation($this->organisationFromToken($request));
        $people = User::query()
            ->whereIn('id', array_map(static fn (RoleAssignment $a): string => $a->subject_id, $assignments))
            ->get()
            ->keyBy(static fn (User $user): string => $user->id);

        return new JsonResponse([
            'data' => array_map(
                static fn (RoleAssignment $a): array => Presenter::roleAssignment($a, $people->get($a->subject_id)),
                $assignments,
            ),
        ]);
    }

    /**
     * Grant a role to somebody in the organisation.
     *
     * @throws ValidationException when the role is not an organisation or project role
     * @throws HttpResponseException 404 when the person or project is not this organisation's
     * @throws RoleGrantRefused when the token's owner may not grant it
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user' => ['required', 'string'],
            'role' => ['required', Rule::in(Role::grantableInAnOrganisation())],
            'project' => ['sometimes', 'nullable', 'string'],
        ]);

        $organisation = $this->organisationModel($request);
        $actor = $this->actorUser($request);
        $subject = $this->personIn($organisation, (string) $validated['user']);
        $role = Role::from((string) $validated['role']);

        $assignment = $this->grants->assign(
            actor: $actor,
            subject: $subject,
            role: $role,
            organisation: $organisation,
            project: $role->scope() === Scope::Project && isset($validated['project'])
                ? $this->locate(Project::class, (string) $validated['project'])
                : null,
        );

        return new JsonResponse(['data' => Presenter::roleAssignment($assignment, $subject)], 201);
    }

    /**
     * Revoke one role.
     *
     * @throws HttpResponseException 404 when there is no such role in this organisation
     * @throws RoleGrantRefused when the token's owner may not revoke it, or it is the last administrator
     */
    public function destroy(Request $request, string $assignment): Response
    {
        $organisation = $this->organisationModel($request);
        $found = $this->grants->inOrganisationById($organisation->id, $assignment) ?? throw $this->notFound();
        $subject = User::query()->find($found->subject_id) ?? throw $this->notFound();

        $this->grants->revoke(
            actor: $this->actorUser($request),
            subject: $subject,
            role: $found->role,
            organisation: $organisation,
            project: $found->scope_type === Scope::Project && $found->scope_id !== null
                ? Project::query()->find($found->scope_id)
                : null,
        );

        return response()->noContent();
    }

    /** @throws HttpResponseException 404 when the person has no role in the organisation */
    private function personIn(Organisation $organisation, string $reference): User
    {
        $id = Uuid::tryToBytes($reference);

        if ($id === null || ! in_array($id, $this->roles->peopleIn($organisation->id), true)) {
            throw $this->notFound();
        }

        return User::query()->find($id) ?? throw $this->notFound();
    }

    private function organisationModel(Request $request): Organisation
    {
        return Organisation::query()->find($this->organisationFromToken($request)) ?? throw $this->notFound();
    }

    private function actorUser(Request $request): User
    {
        $id = $this->actor($request);

        return ($id === null ? null : User::query()->find($id)) ?? throw $this->notFound();
    }
}
