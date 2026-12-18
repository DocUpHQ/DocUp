<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\Capability;
use App\Dashboard\OrganisationDirectory;
use App\Http\Middleware\ResolveOrganisation;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Where a signed-in person lands: the organisations whose dashboards they can
 * open.
 *
 * 🛑 RM-24 (O-03). Before this page existed, Fortify's `home` was `/login`,
 * `/` sent a signed-in person to `login`, and the guest guard on `login` sent
 * them back to `/`. Every successful sign-in ended in a redirect cycle, and
 * the dashboard was reachable only by typing `/o/{slug}/projects`.
 *
 * 🛑 The list answers the question {@see ResolveOrganisation} asks one slug at
 * a time. An installation-scope role bears on every organisation (§12.1's
 * chain); otherwise a role at organisation or project scope bears on that
 * organisation. A picker that listed an organisation the middleware then
 * refused would be a list of 404s, so `SignInJourneyTest` opens every
 * organisation it lists.
 */
final class DashboardHomeController
{
    /** @param  OrganisationDirectory  $directory  the organisations a person can open, shared with the shell's switcher */
    public function __construct(private readonly OrganisationDirectory $directory) {}

    /**
     * Render the landing page for the signed-in person.
     *
     * @throws NotFoundHttpException when nobody is signed in; the route's `auth` guard prevents that
     */
    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User, 404);

        return Inertia::render('Dashboard/Home', [
            'organisations' => $this->directory->visibleTo($user),
            // §8.13.2: shown only to whoever the page would open for.
            'can_export_audit' => $user->can(Capability::InstallationAuditExport->value),
            // RM-316: with no organisation, the one person who may create the
            // first is told how, instead of being told to wait for an invitation.
            'can_create_organisation' => $user->can(Capability::InstallationOrganisationCreate->value),
            // §9.5.2: every user-visible string comes from a message file.
            't' => __('dashboard.home'),
        ]);
    }
}
