<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects\Concerns;

use App\Auth\Capability;
use App\Branding\ThemeScope;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The project theme screen's gate, shared by its three controllers
 * (RM-19 D1-01): `ThemeController`, `ThemePublicationController`
 * and `ThemeAssetUploadController`. One copy, so the screen cannot gate one
 * verb on `project.update` and another on something weaker. The lookups are
 * {@see ThemeScope}'s (RM-660).
 */
trait ResolvesThemeSubjects
{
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
