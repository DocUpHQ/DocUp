<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Projects\ApiReferenceSettings;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 🛑 §8.23.4's per-reference override, "keyed by component and reference
 * name", through API v3. Only a reference the project's published versions
 * serve may be set, so a guessed component of another project's cannot be
 * written.
 */
final class ApiReferenceRendererController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  ApiReferenceSettings  $settings  the one reader and writer of the setting */
    public function __construct(private readonly ApiReferenceSettings $settings) {}

    /** Set or clear one reference's renderer; null inherits the project's. */
    public function __invoke(Request $request, string $project, string $component, string $reference): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $componentId = Uuid::tryToBytes($component);

        $known = $componentId === null ? [] : array_filter(
            $this->settings->references($resolved),
            static fn (array $row): bool => $row['component'] === Uuid::toText($componentId) && $row['name'] === $reference,
        );

        if ($componentId === null || $known === []) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        $validated = $request->validate([
            'renderer' => ['present', 'nullable', 'string', Rule::in(ApiReferenceSettings::RENDERERS)],
        ]);

        $renderer = $validated['renderer'] ?? null;
        $this->settings->setOverride($resolved, $componentId, $reference, is_string($renderer) ? $renderer : null, $this->actor($request));

        return new JsonResponse(['data' => Presenter::apiReferenceSettings($this->settings->describe($resolved))]);
    }
}
