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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 🛑 §8.23.4's renderer through API v3, beside the dashboard's
 * (§8.19.1's parity): the same service, so the same rules and the same
 * audit row.
 */
final class ApiReferenceSettingsController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  ApiReferenceSettings  $settings  the one reader and writer of the setting */
    public function __construct(private readonly ApiReferenceSettings $settings) {}

    /** The project's default renderer and every reference its published versions serve. */
    public function index(string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse(['data' => Presenter::apiReferenceSettings($this->settings->describe($resolved))]);
    }

    /** Set the project's default renderer. */
    public function update(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'renderer' => ['required', 'string', Rule::in(ApiReferenceSettings::RENDERERS)],
        ]);

        $this->settings->setDefault($resolved, (string) $validated['renderer'], $this->actor($request));

        return new JsonResponse(['data' => Presenter::apiReferenceSettings($this->settings->describe($resolved))]);
    }
}
