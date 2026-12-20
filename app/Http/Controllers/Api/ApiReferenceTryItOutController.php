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
use App\Projects\TryItOutOrigins;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 🛑 §8.23.7's "Try it out" allowlist through API v3: at most ten exact
 * `https://` origins for one reference, validated by {@see TryItOutOrigins}
 * and refused when one is the installation's own. An empty list turns it off.
 */
final class ApiReferenceTryItOutController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  ApiReferenceSettings  $settings  the one reader and writer of the setting */
    public function __construct(private readonly ApiReferenceSettings $settings) {}

    /** Replace one reference's allowlist. */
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
            'origins' => ['present', 'array', 'max:'.TryItOutOrigins::MAX],
            'origins.*' => ['string', 'max:300'],
        ]);

        try {
            $this->settings->setTryItOut($resolved, $componentId, $reference, array_values((array) $validated['origins']), $this->actor($request));
        } catch (\InvalidArgumentException $refused) {
            return new JsonResponse(['error' => 'invalid_origins', 'message' => $refused->getMessage()], 422);
        }

        return new JsonResponse(['data' => Presenter::apiReferenceSettings($this->settings->describe($resolved))]);
    }
}
