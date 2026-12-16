<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\AccessLevel;
use App\Auth\Capability;
use App\Composition\Components;
use App\Composition\CompositionRefused;
use App\Composition\LockedComponents;
use App\Models\Component;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Opens a component that still refuses a project's readers, from the project's
 * page (§8.7.7, RM-278).
 *
 * The change is {@see Components::setMinAccess()}'s, as the API's is. It takes
 * down every version it would declassify, so the answer names them: somebody
 * who pressed this to open their documentation has to be told it is off until
 * they publish it again.
 */
final class ComponentCeilingController
{
    /** @param  Components  $components  components and their ceilings (§8.7.7) */
    public function __construct(private readonly Components $components) {}

    /**
     * 🛑 Only to the level the page offered. A component open to more readers
     * than any of this project's versions is not something the person was
     * shown, and the API is there for it.
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $component): RedirectResponse
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User
                && $actor->can(Capability::ProjectView->value, $project)
                && $actor->can(Capability::OrganisationComponentManage->value, $project->organisation_id),
            404,
        );

        $locked = array_values(array_filter(
            (new LockedComponents)->in($project),
            static fn (array $row): bool => $row['component'] === $component,
        ))[0] ?? abort(404);

        $validated = $request->validate(['min_access' => ['required', Rule::in([$locked['opens_to']])]]);
        $published = array_column(array_filter($locked['versions'], static fn (array $version): bool => $version['published']), 'id');

        try {
            $this->components->setMinAccess(
                component: Component::query()->whereUuid($component)->firstOrFail(),
                level: AccessLevel::from((string) $validated['min_access']),
                actorId: $actor->id,
            );
        } catch (CompositionRefused $refused) {
            throw ValidationException::withMessages(['min_access' => $refused->getMessage()]);
        }

        $down = ProjectVersion::query()
            ->whereUuidIn($published)
            ->where('published', false)
            ->orderBy('slug')
            ->pluck('slug')
            ->all();

        return redirect()
            ->route('organisations.projects.show', ['organisation' => $organisationSlug, 'project' => $project->slug])
            ->with('component_opened', ['name' => $locked['name'], 'versions' => $down]);
    }
}
