<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Capability;
use App\Auth\Exceptions\InvitationRejected;
use App\Auth\Invitations;
use App\Auth\Role;
use App\Auth\Scope;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Invitation;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Invitations into the organisation (§8.2.4, §8.19.1), all three with
 * `organisation.member.invite`. `Invitations` decides who may invite with
 * which role, the rule a direct grant answers to (RM-189).
 *
 * - 🛑 §8.13.6: an invitation is a role grant waiting for an address, so the token
 *   itself must be able to give the role: `organisation.role.assign`, or
 *   `project.role.assign` on the project. With only `organisation.member.invite`
 *   it invites plain members (RM-464).
 *
 * - 🛑 The acceptance link holds the code, and is returned once, by the call
 *   that issued it. Only the code's hash is stored (§9.1.4), so a lost link
 *   is replaced by revoking the invitation and issuing another.
 * - 🛑 Only organisation and project roles, for the reason
 *   {@see RoleAssignmentController} gives.
 */
final class InvitationController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Invitations  $invitations  issues and revokes invitations (§8.2.4) */
    public function __construct(private readonly Invitations $invitations) {}

    /**
     * The organisation's open invitations: not accepted, not revoked, not
     * expired.
     */
    public function index(Request $request): JsonResponse
    {
        $open = Invitation::query()
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return new JsonResponse([
            'data' => $open->map(static fn (Invitation $invitation): array => Presenter::invitation($invitation))->values()->all(),
        ]);
    }

    /**
     * Invite somebody by email, with the role they will hold.
     *
     * @throws ValidationException when the address or role is unusable
     * @throws HttpResponseException 404 when the project is not this organisation's
     * @throws InvitationRejected when the token's owner may not grant that role
     * @throws HttpResponseException 403 when the token itself may not
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'role' => ['required', Rule::in(Role::grantableInAnOrganisation())],
            'project' => ['sometimes', 'nullable', 'string'],
        ]);

        $organisation = Organisation::query()->find($this->organisationFromToken($request)) ?? throw $this->notFound();
        $role = Role::from((string) $validated['role']);
        $project = $role->scope() === Scope::Project && isset($validated['project'])
            ? $this->locate(Project::class, (string) $validated['project'])
            : null;

        $this->assertTokenMayGive($request, $role, $project);

        [$invitation, $code] = $this->invitations->issue(
            organisation: $organisation,
            email: (string) $validated['email'],
            role: $role,
            invitedBy: $this->actorUser($request),
            scope: $role->scope(),
            scopeId: $project?->id,
        );

        return new JsonResponse([
            'data' => Presenter::invitation($invitation),
            'url' => route('invitations.show', ['code' => $code]),
        ], 201);
    }

    /**
     * Revoke an open invitation, so its link no longer works.
     *
     * @throws HttpResponseException 404 when there is no such open invitation here
     */
    public function destroy(Request $request, string $invitation): Response
    {
        $found = $this->locate(Invitation::class, $invitation);

        if (! $found->isOpen()) {
            throw $this->notFound();
        }

        $this->invitations->revoke($found, $this->actorUser($request));

        return response()->noContent();
    }

    /**
     * 🛑 §8.13.6 (RM-464): a token does nothing its own capabilities do not cover.
     *
     * `Invitations` judges the person behind the token, who may hold far more. The
     * answer carries the acceptance link, so without this whoever held an
     * invite-only token could make themselves an administrator.
     *
     * A project role without a project is left to `Invitations`, whose refusal
     * says what is missing.
     *
     * @throws HttpResponseException 403, in the words a route's own check uses
     */
    private function assertTokenMayGive(Request $request, Role $role, ?Project $project): void
    {
        $needed = $role->scope() === Scope::Project ? Capability::ProjectRoleAssign : Capability::OrganisationRoleAssign;

        if ($role === Role::OrgMember
            || ($role->scope() === Scope::Project && ! $project instanceof Project)
            || $this->tokenMay($request, $needed, $project)) {
            return;
        }

        throw new HttpResponseException(new JsonResponse([
            'error' => 'forbidden',
            'message' => 'This token does not carry the capability required to give that role: '.$needed->value.'.',
        ], 403));
    }

    private function actorUser(Request $request): User
    {
        $id = $this->actor($request);

        return ($id === null ? null : User::query()->find($id)) ?? throw $this->notFound();
    }
}
