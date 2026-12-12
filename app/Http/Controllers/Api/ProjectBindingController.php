<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.19.1's "authentication bindings", at project scope (Phase 42, RM-2,
 * RM-26): list, create, read and delete. The secrets, probe, state machine and
 * test login each have a single-action controller beside this one.
 *
 * 🛑 **A binding is configured here and switched on by a person.** The API
 * creates it in `draft`; `verifying → active` still needs §8.12.19's human
 * test login ({@see BindingTestLoginController}), which a token can start and
 * only a person signing in at the provider can finish. A script that could
 * activate a provider nobody has signed in through would be the bypass
 * §8.12.19 exists to prevent.
 *
 * 🛑 **Secrets go in and never come out.** They are sealed by
 * {@see Bindings} on the way in; no response carries them, and
 * {@see Presenter::binding()} says only whether a binding has any.
 */
final class ProjectBindingController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Bindings  $bindings  the project's authentication bindings */
    public function __construct(private readonly Bindings $bindings) {}

    /** A project's authentication bindings (§8.12.19). */
    public function index(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse([
            'data' => array_map(
                static fn (\stdClass $row): array => Presenter::binding($row),
                $this->bindings->rowsForProject($resolved),
            ),
        ]);
    }

    /**
     * @throws BindingRefused 422 `binding.*`: an unknown
     *                        driver, one not permitted at project scope, or
     *                        configuration its driver refuses
     */
    public function store(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'type' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'config' => ['sometimes', 'array'],
            'secrets' => ['sometimes', 'array'],
            'secrets.*' => ['string'],
            'shareable' => ['sometimes', 'boolean'],
        ]);

        /** @var array<string, mixed> $config */
        $config = $validated['config'] ?? [];
        /** @var array<string, string> $secrets */
        $secrets = $validated['secrets'] ?? [];

        $id = $this->bindings->create(
            scopeType: 'project',
            scopeId: $resolved->id,
            type: (string) $validated['type'],
            name: (string) $validated['name'],
            config: $config,
            secrets: $secrets,
            organisationId: $resolved->organisation_id,
            shareable: (bool) ($validated['shareable'] ?? false),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::binding($this->found($resolved, Uuid::toText($id)))], 201);
    }

    /** One of a project's authentication bindings (§8.12.19). */
    public function show(Request $request, string $project, string $binding): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse(['data' => Presenter::binding($this->found($resolved, $binding))]);
    }

    /**
     * @throws BindingRefused 422 `binding.still_referenced`
     *                        while a credential, an identity or a rule still
     *                        depends on it
     */
    public function destroy(Request $request, string $project, string $binding): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $this->bindings->delete((string) $this->found($resolved, $binding)->id, $this->actor($request));

        return new JsonResponse(null, 204);
    }

    /**
     * 🛑 Scoped by the project in the query, not checked afterwards: another
     * project's binding, or another organisation's, is "not found".
     */
    private function found(Project $project, string $binding): \stdClass
    {
        return $this->bindings->rowForProject($project, $binding) ?? throw $this->notFound();
    }
}
