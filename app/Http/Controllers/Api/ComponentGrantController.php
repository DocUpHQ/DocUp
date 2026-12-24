<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Composition\ComponentGrants;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Component;
use App\Models\ComponentGrant;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.7.8's component grants (§8.19.1).
 *
 * 🛑 Nested under the component, not under the team. A grant is a property of
 * the thing being protected, and `organisation.component.manage` is the
 * capability that should be able to give it away — a team-nested route would
 * have read as something `organisation.team.manage` could do, which would let
 * whoever names groups of people hand out permission to mount other teams'
 * components.
 */
final class ComponentGrantController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  ComponentGrants  $grants  the write path for component grants (§8.7.8) */
    public function __construct(private readonly ComponentGrants $grants) {}

    /** The grants on a component (§8.7.8). */
    public function index(Request $request, string $component): JsonResponse
    {
        $resolved = $this->locate(Component::class, $component);

        /** @var list<ComponentGrant> $grants */
        $grants = array_values(
            ComponentGrant::query()
                ->where('component_id', $resolved->id)
                ->orderBy('created_at')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(static fn (ComponentGrant $g): array => Presenter::componentGrant($g), $grants),
            /*
             * Published beside the list because it is the thing that makes the
             * list meaningful: with a null owner, a grant is the only thing
             * that permits mounting the component (§8.7.8; RM-805, B51-7
             * corrected a comment that said the opposite).
             */
            'owner_team_id' => $resolved->owner_team_id === null
                ? null
                : Uuid::toText($resolved->owner_team_id),
            'capabilities' => ComponentGrants::CAPABILITIES,
        ]);
    }

    /** Grant a team access to a component (§8.7.8). */
    public function store(Request $request, string $component): JsonResponse
    {
        $validated = $request->validate([
            'team_id' => ['required', 'string', 'max:36'],
            'capability' => ['sometimes', 'string', 'max:32'],
        ]);

        $grant = $this->grants->grant(
            component: $this->locate(Component::class, $component),
            teamId: (string) $validated['team_id'],
            capability: (string) ($validated['capability'] ?? 'mount'),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::componentGrant($grant)], 201);
    }

    /** Revoke one of a component's grants (§8.7.8). */
    public function destroy(Request $request, string $component, string $grant): JsonResponse
    {
        $resolved = $this->locate(Component::class, $component);

        $this->grants->revoke(
            $this->locateWithin(ComponentGrant::class, $grant, 'component_id', $resolved->id),
            $this->actor($request),
        );

        return new JsonResponse(null, 204);
    }
}
