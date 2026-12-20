<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Models\Project;
use App\Models\User;
use App\Projects\ApiReferenceSettings;
use App\Projects\ProjectNavigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * 🛑 §8.23.4's renderer, on the dashboard: "set per project with a
 * per-reference override keyed by component and reference name, in the
 * dashboard and the API (§8.19.1)".
 *
 * The same service as API v3's routes ({@see ApiReferenceSettings}), so a
 * rule cannot hold on one surface and not the other, and every write is
 * audited there, in its own transaction. Gated on `project.update`, like the
 * project's other reader-facing settings; a project the person may not
 * change is a 404, as everywhere else on the dashboard.
 */
final class ApiReferencesController
{
    /** The project's references and the renderer each is drawn by. */
    public function show(Request $request, string $organisationSlug, Project $project, ApiReferenceSettings $settings): Response
    {
        self::authorise($request, $project);

        return Inertia::render('Projects/ApiReferences', [
            'nav' => ProjectNavigation::for($request->user(), $organisationSlug, $project, 'api-references'),
            'project' => ['uuid' => $project->uuid, 'slug' => $project->slug, 'name' => $project->name],
            'renderers' => ApiReferenceSettings::RENDERERS,
            'default_renderer' => $settings->defaultFor($project),
            'references' => $settings->references($project),
            // §9.5.2: the page's copy comes from the message file.
            't' => __('dashboard.api_references'),
        ]);
    }

    /** Set the project's default renderer. */
    public function update(Request $request, string $organisationSlug, Project $project, ApiReferenceSettings $settings): RedirectResponse
    {
        $actor = self::authorise($request, $project);

        $validated = $request->validate([
            'renderer' => ['required', 'string', Rule::in(ApiReferenceSettings::RENDERERS)],
        ]);

        $settings->setDefault($project, (string) $validated['renderer'], $actor->id);

        return back();
    }

    /**
     * The person, when they may change the project's settings; a 404 when not,
     * as everywhere else on the dashboard.
     */
    private static function authorise(Request $request, Project $project): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && $actor->can(Capability::ProjectUpdate->value, $project), 404);

        return $actor;
    }
}
