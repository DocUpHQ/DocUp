<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\AccessLevel;
use App\Composition\Components;
use App\Composition\CompositionRefused;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Component;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * §8.7.7's access ceiling, through the one call that checks the mounts.
 *
 * 🛑 Its own route and its own controller, because tightening a ceiling is a
 * refusable operation: {@see Components::setMinAccess()} walks every mount of
 * this component and refuses if any sits in a version above the new level.
 * Folding it into `ComponentController::update()` would mean a caller sending
 * `name` and `min_access` together could have the rename succeed and the
 * ceiling refused — a partial write with a 422 printed over it.
 *
 * Single-action rather than a fifth method on the resource controller: the Pest
 * `laravel` preset holds controllers to the resource verbs, and the rule is a
 * good one. An action that is neither a read nor a whole-resource write is a
 * resource of its own.
 */
final class ComponentCeilingController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Components  $components  components and their identity (§8.7.1) */
    public function __construct(private readonly Components $components) {}

    /** @throws CompositionRefused 422, when a mount sits above the new ceiling */
    public function __invoke(Request $request, string $component): JsonResponse
    {
        $resolved = $this->locate(Component::class, $component);

        $validated = $request->validate([
            'min_access' => ['required', Rule::enum(AccessLevel::class)],
        ]);

        $updated = $this->components->setMinAccess(
            component: $resolved,
            level: AccessLevel::from((string) $validated['min_access']),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::component($updated)]);
    }
}
