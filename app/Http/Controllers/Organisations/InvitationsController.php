<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Auth\Capability;
use App\Auth\Exceptions\InvitationRejected;
use App\Auth\Invitations;
use App\Auth\Role;
use App\Auth\Scope;
use App\Http\Controllers\Organisations\Concerns\ManagesMembers;
use App\Models\Invitation;
use App\Models\Project;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Inviting somebody from the members page, and taking an invitation back
 * (§8.2.4; §17 P48 D3, RM-320), with `organisation.member.invite`, as
 * `/api/v3/invitations` is. `Invitations` decides who may invite with which
 * role (RM-189); a refusal comes back in words.
 *
 * 🛑 The acceptance link holds the code. It is flashed to the next page once
 * and never stored: only the code's hash is (§9.1.4).
 */
final class InvitationsController
{
    use ManagesMembers;

    /** @param  Invitations  $invitations  issues and revokes invitations (§8.2.4) */
    public function __construct(private readonly Invitations $invitations) {}

    /**
     * Invite somebody by email, with the role they will hold.
     *
     * @throws NotFoundHttpException when the person may not invite here, or the project is not one they may open
     */
    public function store(Request $request, string $organisationSlug): RedirectResponse
    {
        [$actor, $organisation] = $this->membersHolder($request, Capability::OrganisationMemberInvite);

        $validated = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
            'role' => ['required', Rule::in(Role::grantableInAnOrganisation())],
            'project' => ['nullable', 'uuid'],
        ]);

        $role = Role::from((string) $validated['role']);
        $project = null;

        if ($role->scope() === Scope::Project && isset($validated['project'])) {
            $project = Project::query()->whereKey(Uuid::toBytes((string) $validated['project']))->first();
            abort_unless($project instanceof Project && $actor->can(Capability::ProjectView->value, $project) === true, 404);
        }

        try {
            [$invitation, $code] = $this->invitations->issue(
                organisation: $organisation,
                email: (string) $validated['email'],
                role: $role,
                invitedBy: $actor,
                scope: $role->scope(),
                scopeId: $project?->id,
            );
        } catch (InvitationRejected $rejected) {
            return back()->withErrors(['invitation' => RefusalWording::member($rejected->identifier())]);
        }

        return back()->with('members.issued', [
            'email' => $invitation->email,
            'url' => route('invitations.show', ['code' => $code]),
        ]);
    }

    /**
     * Take back an open invitation, so its link no longer works.
     *
     * @throws NotFoundHttpException when the person may not invite here, or there is no such open invitation
     */
    public function destroy(Request $request, string $organisationSlug, string $invitation): RedirectResponse
    {
        [$actor] = $this->membersHolder($request, Capability::OrganisationMemberInvite);

        $id = Uuid::tryToBytes($invitation);
        $found = $id === null ? null : Invitation::query()->whereKey($id)->first();
        abort_unless($found instanceof Invitation && $found->isOpen(), 404);

        $this->invitations->revoke($found, $actor);

        return back()->with('status', 'withdrawn');
    }
}
