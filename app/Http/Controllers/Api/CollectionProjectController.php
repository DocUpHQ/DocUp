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
use App\Models\CollectionProject;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Membership of a collection (§8.2.5, §8.19.1).
 *
 * 🛑 Attaching a project is what creates the `/projects/<alias>/` routing, so
 * the refusals that matter — a widening exposure, an alias that shadows a
 * version, a prefix another mount already serves — all come from
 * {@see Collections::attach()}. This controller resolves two models and names
 * an alias.
 */
final class CollectionProjectController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Collections  $collections  the write side of collections (§8.2.5) */
    public function __construct(private readonly Collections $collections) {}

    /** The projects in a collection (§8.2.5). */
    public function index(Request $request, string $collection): JsonResponse
    {
        $resolved = $this->locate(Collection::class, $collection);

        /** @var list<CollectionProject> $members */
        $members = array_values(
            CollectionProject::query()
                ->where('collection_id', $resolved->id)
                ->orderBy('position')
                ->orderBy('alias')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(
                static fn (CollectionProject $m): array => Presenter::collectionProject($m),
                $members,
            ),
        ]);
    }

    /** Add a project to a collection, which routes it under the collection's prefix (§8.2.5). */
    public function store(Request $request, string $collection): JsonResponse
    {
        $validated = $request->validate([
            'project' => ['required', 'string', 'max:255'],
            'alias' => ['required', 'string', 'max:80'],
            'mount_exposure' => ['sometimes', 'string', 'max:32'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:65535'],
        ]);

        $membership = $this->collections->attach(
            collection: $this->locate(Collection::class, $collection),
            project: $this->locate(Project::class, (string) $validated['project']),
            alias: (string) $validated['alias'],
            mountExposure: (string) ($validated['mount_exposure'] ?? 'inherit'),
            position: (int) ($validated['position'] ?? 0),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::collectionProject($membership)], 201);
    }

    /** Take a project out of a collection (§8.2.5). */
    public function destroy(Request $request, string $collection, string $member): JsonResponse
    {
        $resolved = $this->locate(Collection::class, $collection);

        $this->collections->detach(
            $this->locateWithin(CollectionProject::class, $member, 'collection_id', $resolved->id),
            $this->actor($request),
        );

        return new JsonResponse(null, 204);
    }
}
