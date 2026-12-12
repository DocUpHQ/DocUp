<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Move a binding through §8.12.6's state machine.
 *
 * 🛑 `verifying → active` is refused (422 `binding.transition_not_permitted`)
 * without a passed probe and a human test login; the machine enforces it in
 * {@see Bindings::transition()}, and nothing here could satisfy it.
 *
 * Phase 42 (RM-2, RM-26): one action, so one controller, as the resource
 * verbs leave no name for it ({@see ProjectBindingController} has the rest).
 */
final class BindingTransitionController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Bindings  $bindings  the project's authentication bindings */
    public function __construct(private readonly Bindings $bindings) {}

    /** Move the binding to the state asked for, when §8.12.6's state machine allows it. */
    public function __invoke(Request $request, string $project, string $binding): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $row = $this->found($resolved, $binding);

        $validated = $request->validate([
            'state' => ['required', 'string', Rule::enum(BindingState::class)],
        ]);

        $this->bindings->transition(
            bindingId: (string) $row->id,
            next: BindingState::from((string) $validated['state']),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::binding($this->found($resolved, $binding))]);
    }

    private function found(Project $project, string $binding): \stdClass
    {
        return $this->bindings->rowForProject($project, $binding) ?? throw $this->notFound();
    }
}
