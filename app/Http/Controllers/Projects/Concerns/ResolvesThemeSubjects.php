<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects\Concerns;

use App\Auth\Capability;
use App\Branding\CascadeLevel;
use App\Branding\ThemeRevisions;
use App\Models\Project;
use App\Models\ThemeRevision;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\Request;

/**
 * The theme screen's gate and lookups, shared by its three controllers
 * (Phase 43, RM-19 D1-01): `ThemeController`, `ThemePublicationController`
 * and `ThemeAssetUploadController`. One copy, so the screen cannot gate one
 * verb on `project.update` and another on something weaker.
 */
trait ResolvesThemeSubjects
{
    /** A revision of THIS project at the project rung, or 404. */
    private function revisionOf(ThemeRevisions $revisions, Project $project, string $reference): ThemeRevision
    {
        $id = Uuid::tryToBytes($reference);
        $revision = $id === null ? null : $revisions->revisionAt(CascadeLevel::Project, $project->id, $id);

        abort_if($revision === null, 404);

        return $revision;
    }

    /** Bound to this project's assets, as the API binds it. */
    private function revisionsFor(Project $project): ThemeRevisions
    {
        return ThemeRevisions::make($project->organisation_id, $project->id);
    }

    /**
     * `project.update` or a 404, for every verb of the screen: as on the
     * analytics screen, the screen does not confirm the project exists to
     * someone who may not brand it.
     */
    private function authorise(Request $request, Project $project): User
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User && $actor->can(Capability::ProjectUpdate->value, $project),
            404,
        );

        return $actor;
    }
}
