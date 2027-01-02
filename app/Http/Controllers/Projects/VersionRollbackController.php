<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Artifacts\Publisher;
use App\Artifacts\RollbackRefused;
use App\Auth\Capability;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 🛑 §8.8.5's rollback, from the Versions page (RM-812).
 *
 * The API's `POST .../rollback` through the same {@see Publisher::rollback()}
 * and the same capability, `project.version.rollback`: the pointer goes back
 * one revision and the version is pinned, so no automatic publish puts back
 * what somebody just decided was bad. Only the API could do it, so since
 * RM-446 a pipeline told `"refusal": "pinned"` needed a token to release it.
 */
final class VersionRollbackController
{
    use ResolvesProjectSubjects;

    /** @param  Publisher  $publisher  the API's own rollback */
    public function __construct(private readonly Publisher $publisher) {}

    /**
     * Roll the version back, pinning it with the reason given.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation; declared because route parameters bind by position
     *
     * @throws NotFoundHttpException when the person may not roll back, or the version is not this project's
     * @throws ValidationException when there is nothing earlier to go back to
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $version): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectVersionRollback);
        $resolved = $this->versionOf($project, $version);

        // The column is VARCHAR(255), as the API's rule says (RM-805).
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $reason = trim((string) ($validated['reason'] ?? ''));

        try {
            $this->publisher->rollback(
                version: $resolved,
                reason: $reason === '' ? (string) __('dashboard.versions.rollback_default_reason') : $reason,
                actorId: $actor->id,
            );
        } catch (RollbackRefused) {
            throw ValidationException::withMessages(['rollback' => (string) __('dashboard.versions.rollback_refused', ['version' => $resolved->slug])]);
        }

        return back()->with('status', (string) __('dashboard.versions.rolled_back', ['version' => $resolved->slug]));
    }
}
