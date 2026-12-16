<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\AccessLevel;
use App\Composition\LockedComponents;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Projects\Projects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * §8.2's project visibility, as its own resource.
 *
 * 🛑 Its own route and its own capability. §12.2 separates
 * `project.visibility.update` from `project.update` because changing who may
 * read documentation is not the same act as renaming it — and accepting it in
 * the `PATCH` body would have granted the second to everyone holding the first.
 *
 * 🛑 The write is four things in one transaction (the column, the audit row,
 * `authz_epoch` and `routing_epoch`), which is why it lives in
 * {@see Projects::setVisibility()} and not here. The dashboard's own
 * {@see \App\Http\Controllers\ProjectVisibilityController} calls the same
 * method: §8.19.1's parity rule guarantees two callers, and two copies of a
 * four-step transaction is one copy that forgets a step.
 */
final class ProjectVisibilityController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Projects  $projects  the one write path for projects */
    public function __construct(private readonly Projects $projects) {}

    /** Change a project's visibility, which has a capability of its own (§8.2, §12.2). */
    public function __invoke(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'visibility' => ['required', Rule::enum(AccessLevel::class)],
        ]);

        $updated = $this->projects->setVisibility(
            $resolved,
            AccessLevel::from((string) $validated['visibility']),
            $this->actor($request),
        );

        return new JsonResponse([
            'data' => Presenter::project($updated),
            // §8.7.7's ceilings do not follow the project, so the caller is
            // told which components still refuse the readers it now admits.
            'locked_components' => (new LockedComponents)->in($updated),
        ]);
    }
}
