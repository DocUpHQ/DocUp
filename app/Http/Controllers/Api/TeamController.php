<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Team;
use App\Organisations\Teams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Teams (§8.2.3, §8.19.1).
 *
 * 🛑 Every refusal comes from {@see Teams} and this controller adds none —
 * including the two that look like validation. Whether a slug is usable and
 * whether a team may be deleted are decisions the dashboard, the API and
 * §8.19.7's CLI must all get the same answer to, and a controller-level check
 * is an answer only one of them can see.
 */
final class TeamController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Teams  $teams  teams and their membership (§8.2.3) */
    public function __construct(private readonly Teams $teams) {}

    /** The token's organisation's teams (§8.2.3). */
    public function index(Request $request): JsonResponse
    {
        /** @var list<Team> $teams */
        $teams = array_values(Team::query()->orderBy('slug')->get()->all());

        return new JsonResponse([
            'data' => array_map(static fn (Team $t): array => Presenter::team($t), $teams),
        ]);
    }

    /** Create a team (§8.2.3). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['required', 'string', 'max:80'],
        ]);

        $team = $this->teams->create(
            organisationId: $this->organisationFromToken($request),
            name: (string) $validated['name'],
            slug: (string) $validated['slug'],
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::team($team)], 201);
    }

    /** One team (§8.2.3). */
    public function show(Request $request, string $team): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::team($this->locate(Team::class, $team))]);
    }

    /** Rename a team, or change its slug (§8.2.3). */
    public function update(Request $request, string $team): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:160'],
            'slug' => ['sometimes', 'string', 'max:80'],
        ]);

        $renamed = $this->teams->rename(
            team: $this->locate(Team::class, $team),
            name: isset($validated['name']) ? (string) $validated['name'] : null,
            slug: isset($validated['slug']) ? (string) $validated['slug'] : null,
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::team($renamed)]);
    }

    /** Delete a team (§8.2.3). */
    public function destroy(Request $request, string $team): JsonResponse
    {
        $this->teams->delete($this->locate(Team::class, $team), $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
