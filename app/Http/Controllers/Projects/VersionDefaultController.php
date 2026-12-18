<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\Project;
use App\Versions\DefaultVersionPointer;
use App\Versions\VersionRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Which version a project's bare address leads to, from the dashboard
 * (§8.6.14, §17 P48 D2; RM-319).
 *
 * The API's `PUT …/default-version`, through the same {@see DefaultVersionPointer}
 * (§8.19.1), on the same capability, `project.update`. Its own controller
 * because a dashboard controller holds only the resource verbs.
 */
final class VersionDefaultController
{
    use ResolvesProjectSubjects;

    /** @param  DefaultVersionPointer  $pointer  the one writer of a project's default version */
    public function __construct(private readonly DefaultVersionPointer $pointer) {}

    /**
     * Make this version the one the project's bare address leads to (§8.6.14).
     *
     * @throws ValidationException when the version is not active
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $version): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectUpdate);
        $resolved = $this->versionOf($project, $version);

        try {
            $this->pointer->set($project, $resolved, $actor->id);
        } catch (VersionRefused $refused) {
            throw ValidationException::withMessages(['default' => $refused->userMessage()]);
        }

        return back()->with('status', (string) __('dashboard.versions.default_set', ['version' => $resolved->slug]));
    }
}
