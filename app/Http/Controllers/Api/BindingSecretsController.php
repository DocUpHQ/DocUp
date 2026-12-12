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
 * Replace a binding's secrets (§8.12.2). Write-only: the answer is the binding,
 * which says only that it has secrets.
 *
 * Phase 42 (RM-2, RM-26): one action, so one controller, as the resource
 * verbs leave no name for it ({@see ProjectBindingController} has the rest).
 */
final class BindingSecretsController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Bindings  $bindings  the project's authentication bindings */
    public function __construct(private readonly Bindings $bindings) {}

    /**
     * Replace the binding's secrets, and answer the binding, which says only that it has some
     * (§8.12.2).
     */
    public function __invoke(Request $request, string $project, string $binding): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $row = $this->found($resolved, $binding);

        $validated = $request->validate([
            'secrets' => ['required', 'array', 'min:1'],
            'secrets.*' => ['string'],
        ]);

        /** @var array<string, string> $secrets */
        $secrets = $validated['secrets'];
        $this->bindings->setSecrets((string) $row->id, $secrets, $this->actor($request));

        return new JsonResponse(['data' => Presenter::binding($this->found($resolved, $binding))]);
    }

    private function found(Project $project, string $binding): \stdClass
    {
        return $this->bindings->rowForProject($project, $binding) ?? throw $this->notFound();
    }
}
