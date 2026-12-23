<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Composition\HeldChangeMissing;
use App\Composition\HeldChanges;
use App\Composition\HeldChangeSuperseded;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Approve or reject the change held on a version, from the Versions page
 * (§8.8.7, RM-366).
 *
 * The API's decision by the same service, asking the capability that made the
 * change: whoever may publish a version may decide whether its held change is
 * published.
 */
final class VersionHeldChangeController
{
    use ResolvesProjectSubjects;

    /** @param  HeldChanges  $held  the decision, and the publish an approval makes */
    public function __construct(private readonly HeldChanges $held) {}

    /**
     * Decide the newest held change: `approve` or `reject`, as the route constrains `$decision`.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     *
     * @throws NotFoundHttpException when the person may not publish the project's versions
     * @throws ValidationException when nothing is held on the version any more
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $version, string $decision): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectVersionPublish);
        $resolved = $this->versionOf($project, $version);
        // RM-554: the page always names the change it showed.
        $event = $request->filled('event') ? $request->string('event')->value() : null;

        try {
            if ($decision === 'approve') {
                $outcome = $this->held->approve($resolved, $actor->id, eventId: $event);
                $message = $outcome?->published === true ? 'dashboard.versions.held_approved' : 'dashboard.versions.held_approved_later';
            } else {
                $this->held->reject($resolved, $actor->id, eventId: $event);
                $message = 'dashboard.versions.held_rejected';
            }
        } catch (HeldChangeMissing) {
            throw ValidationException::withMessages(['held' => (string) __('dashboard.versions.held_missing', ['version' => $resolved->slug])]);
        } catch (HeldChangeSuperseded) {
            throw ValidationException::withMessages(['held' => (string) __('dashboard.versions.held_superseded', ['version' => $resolved->slug])]);
        }

        return back()->with('status', (string) __($message, ['version' => $resolved->slug]));
    }
}
