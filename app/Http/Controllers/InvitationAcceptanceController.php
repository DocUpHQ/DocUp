<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Exceptions\InvitationRejected;
use App\Auth\Invitations;
use App\Auth\OrganisationContext;
use App\Auth\PasswordPolicy;
use App\Auth\Scope;
use App\Branding\CredentialPageBranding;
use App\Models\Invitation;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Accepting an invitation (§8.2.4; O-01, RM-22).
 *
 * This is the page the link `docup:users:invite` prints lands on, and the
 * route to {@see Invitations::accept()}: without it an invitation could be
 * issued and never used.
 *
 * Three cases, decided by who is looking and whether the invited address has
 * an account:
 *
 * - signed in → accept as the signed-in person; 🛑 the address must match
 *   (§8.2.4), so a link forwarded to a colleague grants them nothing;
 * - signed out, no account for the address → create the account with a
 *   password that meets {@see PasswordPolicy}, sign in and accept. Registration
 *   is otherwise off: an invitation is the only way a person joins;
 * - signed out, an account exists → sign in first and come back. 🛑 The page
 *   never offers to set a password on an existing account, which would make
 *   the invitation link a password-reset link for whoever holds it.
 *
 * 🛑 **A credential page** (§8.14.12): installation branding only, and the
 * code travels in the path of a single-use link that is never cached.
 */
final class InvitationAcceptanceController
{
    /**
     * @param  Invitations  $invitations  issues and accepts invitations (§8.2.4)
     * @param  OrganisationContext  $context  reads across organisations, and then within the one in
     *                                        question
     */
    public function __construct(
        private readonly Invitations $invitations,
        private readonly OrganisationContext $context,
    ) {}

    /** The page that accepts an invitation, naming the organisation it is from (§8.2.4). */
    public function show(Request $request, string $code): SymfonyResponse
    {
        $invitation = $this->open($code);
        $organisation = $this->context->acrossAllOrganisations(
            fn (): ?Organisation => Organisation::query()->whereKey($invitation->organisation_id)->first(),
        );

        $response = Inertia::render('Auth/AcceptInvitation', [
            'installationName' => config('app.name', 'DocUp'),
            'branding' => CredentialPageBranding::resolve()->toProps(),
            't' => __('auth.invitation'),
            'code' => $code,
            'organisation' => $organisation instanceof Organisation ? $organisation->name : '',
            'role' => $this->roleName($invitation),
            'email' => $invitation->email,
            'signedInAs' => $request->user()?->email,
            'hasAccount' => User::query()->where('email', $invitation->email)->exists(),
        ])->toResponse($request);

        // A single-use credential is in the path: never cached, never sent onward.
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /**
     * The role in words, with its project when it is held on one.
     *
     * 🛑 Not the code. A person new to DocUp read "invited to Acme as
     * project_writer", and a project role did not say which project
     * (RM-806, B38-11).
     */
    private function roleName(Invitation $invitation): string
    {
        $role = (string) __('dashboard.members.roles.'.$invitation->role->value);

        if ($invitation->scope_type !== Scope::Project || $invitation->scope_id === null) {
            return $role;
        }

        $project = $this->context->acrossAllOrganisations(
            static fn (): ?Project => Project::query()->whereKey($invitation->scope_id)->first(),
        );

        return $project instanceof Project
            ? (string) __('dashboard.members.on_project', ['role' => $role, 'project' => $project->name])
            : $role;
    }

    /**
     * @throws ValidationException for a password the
     *                             policy refuses, or an invitation for another address
     */
    public function store(Request $request, string $code): RedirectResponse
    {
        $invitation = $this->open($code);
        $user = $request->user();

        if (! $user instanceof User) {
            if (User::query()->where('email', $invitation->email)->exists()) {
                // 🛑 Sign in and come back; never set a password here.
                $request->session()->put('url.intended', route('invitations.show', ['code' => $code]));

                return redirect()->route('login');
            }

            /** @var array{name: string, password: string} $validated */
            $validated = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'password' => PasswordPolicy::rules(),
            ]);

            $user = DB::transaction(fn (): User => User::query()->create([
                'name' => $validated['name'],
                'email' => $invitation->email,
                'password' => Hash::make($validated['password']),
            ]));

            Auth::login($user);
            $request->session()->regenerate();
        }

        try {
            $this->context->withinOrganisation(
                $invitation->organisation_id,
                fn () => $this->invitations->accept($code, $user),
            );
        } catch (InvitationRejected $rejected) {
            return back()->withErrors(['invitation' => $rejected->getMessage()]);
        }

        return redirect()->route('dashboard');
    }

    /** The open invitation, or the same 404 for every code that is not one. */
    private function open(string $code): Invitation
    {
        $invitation = $this->context->acrossAllOrganisations(fn (): ?Invitation => $this->invitations->peek($code));

        if (! $invitation instanceof Invitation) {
            throw new NotFoundHttpException;
        }

        return $invitation;
    }
}
