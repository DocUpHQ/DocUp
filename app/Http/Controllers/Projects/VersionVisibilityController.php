<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\AccessLevel;
use App\Auth\Capability;
use App\Domains\DomainRefused;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\Project;
use App\Versions\VersionOperations;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who can read a version, from the dashboard (§8.6.3, §12.3, §17 P48 D2;
 * RM-319).
 *
 * 🛑 `project.visibility.update`, not `project.update`: §12.2 separates them,
 * so a maintainer who may rename a version may not open it to the public.
 * The API's operation, through the same {@see VersionOperations} (§8.19.1).
 */
final class VersionVisibilityController
{
    use ResolvesProjectSubjects;

    /** @param  VersionOperations  $versions  the API's own version operations */
    public function __construct(private readonly VersionOperations $versions) {}

    /**
     * Who can read this version (§8.6.3, §12.3).
     *
     * 🛑 Its own capability, and the route puts it in §8.13.5's five-minute
     * window: making a version public is the same act as making a project
     * public, for the pages it holds.
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $version): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectVisibilityUpdate);
        $resolved = $this->versionOf($project, $version);

        $validated = $request->validate([
            'visibility' => ['required', Rule::enum(AccessLevel::class)],
        ]);

        try {
            $this->versions->setVisibility($resolved, AccessLevel::from((string) $validated['visibility']), $actor->id);
        } catch (DomainRefused $refused) {
            // §8.10.20: the change would split a hostname this project shares.
            throw ValidationException::withMessages([
                'visibility' => (string) __('dashboard.versions.visibility_refused', ['code' => $refused->identifier()]),
            ]);
        }

        return back()->with('status', (string) __('dashboard.versions.visibility_set', ['version' => $resolved->slug]));
    }
}
