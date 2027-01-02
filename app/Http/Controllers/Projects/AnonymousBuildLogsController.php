<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Builds\BuildAccess;
use App\Models\Project;
use App\Models\User;
use App\Projects\Projects;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 🛑 §8.5.22's opt-in for anonymous readers of a public project's build logs,
 * on the project page (RM-845).
 *
 * §8.5.22 requires it to be a per-project setting defaulting to off, because
 * "build logs leak paths, dependency versions and sometimes content", and
 * nothing could turn it on. It applies only to a public project
 * ({@see BuildAccess}). The change goes through
 * {@see Projects::update()}, as the API's does, so it is audited as
 * `project.updated` with the value it was turned to.
 */
final class AnonymousBuildLogsController
{
    /**
     * Let anonymous readers of a public project read its build logs, or stop them.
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
            'anonymous_build_logs' => ['required', 'boolean'],
        ]);

        $enabled = (bool) $validated['anonymous_build_logs'];
        $projects->update($project, ['anonymous_build_logs' => $enabled], $actor->id);

        return back()->with('anonymous_build_logs_saved', $enabled);
    }
}
