<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Composition\Components;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Component;
use App\Models\ComponentSource;
use App\Models\Repository;
use App\Source\RepositoryConnector;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The sources a component collects from (§8.7.2, §8.19.1).
 *
 * 🛑 **Phase 33's exit criterion is literally about this endpoint**: "A script
 * creates an organisation, a project, **three component sources**, publishes
 * artifacts, sets a domain and reads the served page using only the API."
 * §8.7.2's many-repositories-one-component shape is the differentiator, so the
 * script that proves the API has to be able to build it.
 *
 * 🛑 It goes through {@see Components::attachSource()} and **not**
 * {@see RepositoryConnector::attach()}, which also creates a
 * `component_sources` row but takes no `module` and no `path_filters`, so a
 * source created through it is missing §8.5.4's changed-path gating inputs
 * and §8.7.2's module label. The API uses the complete one. Two writers for
 * one table is a §4.3 problem, and the other stays only because its own
 * tests read it.
 */
final class ComponentSourceController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Components  $components  components and their identity (§8.7.1) */
    public function __construct(private readonly Components $components) {}

    /** The sources a component collects from (§8.7.2). */
    public function index(Request $request, string $component): JsonResponse
    {
        $resolved = $this->locate(Component::class, $component);

        /** @var list<ComponentSource> $sources */
        $sources = array_values(
            ComponentSource::query()
                ->where('component_id', $resolved->id)
                ->orderBy('priority')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(fn (ComponentSource $s): array => Presenter::componentSource($s), $sources),
        ]);
    }

    /** Attach a repository subtree to a component (§8.7.2). */
    public function store(Request $request, string $component): JsonResponse
    {
        $resolved = $this->locate(Component::class, $component);

        $validated = $request->validate([
            'repository' => ['required', 'string'],
            'source_path' => ['sometimes', 'string', 'max:1024'],
            /*
             * §8.7.2's module label. `ROOT` when unstated, which is what a
             * single-source component is — the label only matters once a
             * component collects from more than one place, and that is exactly
             * the case this endpoint exists for.
             */
            'module' => ['sometimes', 'string', 'max:64'],
            'path_filters' => ['sometimes', 'nullable', 'array'],
            'path_filters.*' => ['string', 'max:256'],
        ]);

        $repository = $this->locate(Repository::class, (string) $validated['repository']);

        /** @var list<string>|null $filters */
        $filters = isset($validated['path_filters']) && is_array($validated['path_filters'])
            ? array_values(array_map('strval', $validated['path_filters']))
            : null;

        $source = $this->components->attachSource(
            component: $resolved,
            repository: $repository,
            sourcePath: (string) ($validated['source_path'] ?? ''),
            module: (string) ($validated['module'] ?? 'ROOT'),
            pathFilters: $filters,
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::componentSource($source)], 201);
    }

    /**
     * Detach a source.
     *
     * 🛑 Resolved **within** its component, not by identifier alone. A source
     * belonging to another component is still inside this tenant, so §8.2.1's
     * global scope does not refuse it — without the ownership check the
     * identifier would be the authorisation, and §9.1.4 keeps security tokens
     * out of UUIDv7 precisely because a UUID is not a secret.
     */
    public function destroy(Request $request, string $component, string $source): JsonResponse
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($request, $component, $source): JsonResponse {
            $resolvedComponent = $this->locate(Component::class, $component);

            $resolvedSource = $this->locateWithin(
                ComponentSource::class,
                $source,
                'component_id',
                $resolvedComponent->id,
            );

            $resolvedSource->delete();

            Audit::record(
                action: 'component.source_detached',
                actorType: ActorType::User,
                organisationId: $resolvedSource->organisation_id,
                actorId: $this->actor($request),
                subjectType: 'component_source',
                subjectId: $resolvedSource->id,
                payload: [
                    'component' => $resolvedComponent->key,
                    'module' => $resolvedSource->module,
                ],
            );

            return new JsonResponse(null, 204);
        });
    }
}
