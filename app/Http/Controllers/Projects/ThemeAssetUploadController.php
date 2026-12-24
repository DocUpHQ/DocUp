<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Branding\Assets\AssetIntake;
use App\Branding\ThemeScope;
use App\Http\Controllers\Concerns\ServesThemeScreen;
use App\Http\Controllers\Projects\Concerns\ResolvesThemeSubjects;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 🛑 The theme screen's upload (RM-19 D1-01): §8.14.11's intake.
 *
 * Through {@see AssetIntake::accept()} and nothing else, as API v3's upload
 * is, so an upload is sniffed, re-encoded or sanitised, and stored by content
 * hash on both surfaces alike. The file's own name is never read.
 */
final class ThemeAssetUploadController
{
    use ResolvesThemeSubjects;
    use ServesThemeScreen;

    /**
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        $actor = $this->authorise($request, $project);

        return $this->themeUpload($request, ThemeScope::project($project), $actor);
    }
}
