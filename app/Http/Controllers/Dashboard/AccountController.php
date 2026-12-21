<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Models\User;
use App\OAuth\ConnectedAgents;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The signed-in person's own account: who they are, their password and their
 * two-factor sign-in (RM-318, §17 P48).
 *
 * 🛑 This page only renders. Every change goes to the endpoint that already
 * carries its rules: the password to Fortify's `PUT /user/password`, whose
 * action audits the change and ends the account's other sessions (§8.13.3,
 * S1-07), and two-factor to §8.13.4's enrolment page. A second writer here
 * would be a second set of rules to keep in step.
 */
final class AccountController
{
    /** @param  ConnectedAgents  $agents  the person's connections */
    public function __construct(private readonly ConnectedAgents $agents) {}

    /**
     * Render the account page.
     *
     * @throws NotFoundHttpException when nobody is signed in; the route's `auth` guard prevents that
     */
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 404);

        return Inertia::render('Account/Show', [
            'account' => [
                'name' => (string) $user->name,
                'email' => (string) $user->email,
            ],
            'two_factor' => $user->two_factor_confirmed_at !== null,
            // §8.24.13: the AI applications this person connected.
            'agents' => $this->agents->ofUser($user->id),
            // §9.5.2: every user-visible string comes from a message file.
            't' => __('account'),
        ]);
    }
}
