<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\AccessLevel;
use App\Auth\Capability;
use App\Models\Project;
use App\Projects\ProjectRefused;
use App\Projects\Projects;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Changes a project's visibility — §8.2.10's kill switch.
 *
 * 🛑 A single-action controller, and not merely to satisfy the Pest `laravel`
 * preset's rule about controller methods. §8.2.10 makes this column the
 * operator's one switch for stopping all public access, §8.12.13 treats a
 * change to it as an access-stopping event, and §8.13.5 puts it in the
 * 5-minute step-up window. A class of its own means the middleware, the
 * capability check and the audit event sit together where a reviewer can see
 * all three at once — rather than being one method among several, each with
 * different requirements, in a controller whose route declarations live
 * elsewhere.
 */
final class ProjectVisibilityController
{
    /** @param  Projects  $projects  the one write path for projects */
    public function __construct(private readonly Projects $projects) {}

    /**
     * Change a project's visibility (§8.2.10, §8.13.5, §8.22.4).
     *
     * 🛑 Behind `stepup:project.visibility.update`, which §8.13.5 puts in the
     * 5-minute window. §8.2.10 calls this column the operator's single kill
     * switch and §8.12.13 treats a change to it as an access-stopping event —
     * so a stolen session an hour old must not be able to publish a private
     * project.
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        abort_unless(
            $request->user()?->can(Capability::ProjectVisibilityUpdate->value, $project) === true,
            404,
        );

        $validated = $request->validate([
            // Validated against the enum rather than a string list, so the
            // §12.3 lattice has one definition and this cannot drift from it.
            'visibility' => ['required', Rule::enum(AccessLevel::class)],
        ]);

        /*
         * 🛑 The write itself is {@see Projects::setVisibility()}'s, and that is
         * the requirement rather than tidiness.
         * §8.19.1: "every capability reachable in the dashboard MUST be
         * reachable through the API" — so this column now has two callers, and
         * what it has to do is not one line. It is the column write, the audit
         * row, `authz_epoch` and `routing_epoch`, all four in one transaction.
         * A second copy behind the API would have been a second place to
         * remember the routing bump, and the symptom of forgetting it is a
         * project flipped to `members` that goes on serving publicly for the
         * snapshot's TTL — which looks exactly like it working.
         *
         * Not nullsafe: the `auth` middleware guarantees a user here, and
         * PHPStan knows it. A `?->` would imply this can be a system action,
         * which it cannot.
         */
        try {
            $this->projects->setVisibility(
                $project,
                AccessLevel::from((string) $validated['visibility']),
                $request->user()->id,
            );
        } catch (ProjectRefused $refused) {
            /*
             * §8.1.5's single-origin refusal (A-01), shown on the
             * field. The person asking already knows the project; what they
             * need is the reason the level they chose is unavailable.
             */
            throw ValidationException::withMessages(['visibility' => $refused->getMessage()]);
        }

        return redirect()->route('organisations.projects.show', [
            'organisation' => $organisationSlug,
            'project' => $project->slug,
        ])->with('visibility_changed', (string) $validated['visibility']);
    }
}
