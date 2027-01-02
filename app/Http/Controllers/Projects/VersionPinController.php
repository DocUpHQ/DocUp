<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Artifacts\Publisher;
use App\Auth\Capability;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 🛑 §8.8.5's unpin, from the Versions page (RM-812).
 *
 * "Blocks automatic republication until a human unpins": this is the human.
 * The API's `DELETE .../pin` through the same {@see Publisher::unpin()}, with
 * the capability that route asks, `project.version.rollback`: whoever may
 * withdraw content is who may decide it is safe to publish again.
 */
final class VersionPinController
{
    use ResolvesProjectSubjects;

    /** @param  Publisher  $publisher  the API's own unpin */
    public function __construct(private readonly Publisher $publisher) {}

    /**
     * Release the version's pin. Nothing is published by it: the next build is.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     *
     * @throws NotFoundHttpException when the person may not roll back, or the version is not this project's
     */
    public function destroy(Request $request, string $organisationSlug, Project $project, string $version): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectVersionRollback);
        $resolved = $this->versionOf($project, $version);

        $this->publisher->unpin($resolved, $actor->id);

        return back()->with('status', (string) __('dashboard.versions.unpinned', ['version' => $resolved->slug]));
    }
}
