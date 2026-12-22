<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Models\Project;
use App\Models\User;
use App\Projects\ProjectRefused;
use App\Projects\Projects;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * §8.7.12's composition mode, chosen on the project page (RM-367).
 *
 * Nothing could set `projects.merge_policy` before this: the API presented it
 * read-only and no page or command wrote it, so `single_pass`, which Antora
 * needs, could not be turned on anywhere. The change goes through
 * {@see Projects::update()}, as the API's does, so it is audited as
 * `project.updated` with the field's name, and it applies from each
 * version's next build: nothing already published changes.
 */
final class CompositionModeController
{
    /**
     * Set the project's composition mode.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     *
     * @throws NotFoundHttpException when the person may not change the project's settings
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, Projects $projects): RedirectResponse
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && $actor->can(Capability::ProjectUpdate->value, $project), 404);

        $validated = $request->validate([
            'merge_policy' => ['required', 'string', Rule::in(Projects::MERGE_POLICIES)],
        ]);

        try {
            $projects->update($project, ['merge_policy' => (string) $validated['merge_policy']], $actor->id);
        } catch (ProjectRefused $refused) {
            return back()->withErrors(['merge_policy' => $refused->getMessage()]);
        }

        return back()->with('composition_mode_saved', (string) $validated['merge_policy']);
    }
}
