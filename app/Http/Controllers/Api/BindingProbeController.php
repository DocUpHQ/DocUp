<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Providers\Bindings;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Run a binding's probe now (§8.12.19's first half) and answer the binding
 * with its verdict.
 *
 * Phase 42 (RM-2, RM-26): one action, so one controller, as the resource
 * verbs leave no name for it ({@see ProjectBindingController} has the rest).
 */
final class BindingProbeController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Bindings  $bindings  the project's authentication bindings */
    public function __construct(private readonly Bindings $bindings) {}

    /** Probe the binding now, and answer it with the verdict (§8.12.19). */
    public function __invoke(Request $request, string $project, string $binding): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $row = $this->found($resolved, $binding);

        $this->bindings->probe((string) $row->id);

        return new JsonResponse(['data' => Presenter::binding($this->found($resolved, $binding))]);
    }

    private function found(Project $project, string $binding): \stdClass
    {
        return $this->bindings->rowForProject($project, $binding) ?? throw $this->notFound();
    }
}
