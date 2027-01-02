<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects\Concerns;

use App\Auth\Capability;
use App\Models\Project;
use App\Models\User;
use App\Projects\Projects;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 🛑 One of a project's off-by-default opt-ins, turned on or off from the
 * project page (RM-416, RM-845).
 *
 * Each opens something to people outside the project, so each is
 * `project.update`'s, answers 404 to anybody else as every project write does,
 * and goes through {@see Projects::update()}, as the API's `PATCH` does: the
 * same boolean rule, and a `project.updated` audit event with the value it
 * was turned to ({@see Projects} `AUDITED_WITH_VALUE`).
 */
trait SetsProjectOptIn
{
    /**
     * Set the field from the request's value of the same name.
     *
     * @param  string  $field  the `projects` column, one of `Projects::UPDATABLE`
     *
     * @throws NotFoundHttpException when the person may not change the project's settings
     */
    private function setOptIn(Request $request, Project $project, Projects $projects, string $field): RedirectResponse
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && $actor->can(Capability::ProjectUpdate->value, $project), 404);

        $validated = $request->validate([$field => ['required', 'boolean']]);
        $enabled = (bool) $validated[$field];

        $projects->update($project, [$field => $enabled], $actor->id);

        return back()->with($field.'_saved', $enabled);
    }
}
