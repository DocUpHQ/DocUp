<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Builds\ManualBuildRefused;
use App\Builds\ManualBuilds;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Build now" on the Versions page (RM-408, §8.5.3's `manual` trigger), for
 * whoever may publish the project's versions.
 */
final class VersionBuildController
{
    use ResolvesProjectSubjects;

    /** @param  ManualBuilds  $builds  the checks, the request row and the job */
    public function __construct(private readonly ManualBuilds $builds) {}

    /**
     * Ask for a build of the version.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     *
     * @throws NotFoundHttpException when the person may not publish the project's versions
     * @throws ValidationException when building is off or the version has nothing to build from
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $version): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectVersionPublish);
        $resolved = $this->versionOf($project, $version);

        try {
            $this->builds->start($resolved, 'manual', $actor->id);
        } catch (ManualBuildRefused $refused) {
            $message = $refused->identifier() === ManualBuilds::DISABLED
                ? 'dashboard.versions.build_disabled'
                : 'dashboard.versions.build_no_source';

            throw ValidationException::withMessages(['build' => (string) __($message, ['version' => $resolved->slug])]);
        }

        return back()->with('status', (string) __('dashboard.versions.build_started', ['version' => $resolved->slug]));
    }
}
