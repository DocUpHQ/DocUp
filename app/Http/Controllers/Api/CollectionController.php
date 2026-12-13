<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Collections\Collections;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Collection;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Collections (§8.2.5, §8.2.6, §8.19.1).
 *
 * 🛑 `PATCH` changes the **prefix convention and nothing else**. §8.2.6 makes
 * the convention the thing every member's alias is validated against, so
 * {@see Collections::changeConvention()} re-validates every alias before it
 * moves — and a general-purpose update that also renamed the collection would
 * invite somebody to write the column directly and skip that.
 */
final class CollectionController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Collections  $collections  the write side of collections (§8.2.5) */
    public function __construct(private readonly Collections $collections) {}

    /** The token's organisation's collections (§8.2.5). */
    public function index(Request $request): JsonResponse
    {
        /** @var list<Collection> $collections */
        $collections = array_values(Collection::query()->orderBy('slug')->get()->all());

        return new JsonResponse([
            'data' => array_map(static fn (Collection $c): array => Presenter::collection($c), $collections),
            'prefix_conventions' => Collections::CONVENTIONS,
        ]);
    }

    /** Create a collection (§8.2.5). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:80'],
            'name' => ['required', 'string', 'max:160'],
            /*
             * §8.2.5's portal project: the one whose domain mount every
             * member's prefix is hung beneath. Optional, because a collection
             * is also a useful grouping before anybody has decided where it is
             * served from.
             */
            'parent_project' => ['sometimes', 'nullable', 'string', 'max:255'],
            'prefix_convention' => ['sometimes', 'string', 'max:32'],
        ]);

        $collection = $this->collections->create(
            organisationId: $this->organisationFromToken($request),
            slug: (string) $validated['slug'],
            name: (string) $validated['name'],
            parent: isset($validated['parent_project'])
                ? $this->locate(Project::class, (string) $validated['parent_project'])
                : null,
            prefixConvention: (string) ($validated['prefix_convention'] ?? 'projects'),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::collection($collection)], 201);
    }

    /** One collection (§8.2.5). */
    public function show(Request $request, string $collection): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::collection($this->locate(Collection::class, $collection))]);
    }

    /** Change a collection's prefix convention, and nothing else (§8.2.6). */
    public function update(Request $request, string $collection): JsonResponse
    {
        $validated = $request->validate([
            'prefix_convention' => ['required', 'string', 'max:32'],
        ]);

        $resolved = $this->locate(Collection::class, $collection);

        $this->collections->changeConvention(
            $resolved,
            (string) $validated['prefix_convention'],
            $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::collection($resolved->refresh())]);
    }

    /** Delete a collection (§8.2.5). */
    public function destroy(Request $request, string $collection): JsonResponse
    {
        $this->collections->delete($this->locate(Collection::class, $collection), $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
