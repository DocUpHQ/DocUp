<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Builds\ManualBuildRefused;
use App\Builds\ManualBuilds;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\ProjectVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Build now", through the API (RM-408, §8.5.3's `api` trigger).
 *
 * `202 Accepted` with the request, because the build runs later, on a worker:
 * the answer says what was asked for, and `GET /api/v3/builds/{build}` follows
 * it once the request has a build.
 */
final class VersionBuildController
{
    use ResolvesTokenActor;

    /** @param  ManualBuilds  $builds  the checks, the request row and the job */
    public function __construct(private readonly ManualBuilds $builds) {}

    /** Ask for a build of the version. */
    public function __invoke(Request $request, string $project, string $version): JsonResponse
    {
        $resolved = ProjectVersion::locate($project, $version);

        if (! $resolved instanceof ProjectVersion) {
            return response()->json(['error' => 'not_found'], 404);
        }

        try {
            $build = $this->builds->start($resolved, 'api', $this->actor($request));
        } catch (ManualBuildRefused $refused) {
            return response()->json([
                'error' => $refused->identifier(),
                'message' => $refused->identifier() === ManualBuilds::DISABLED
                    ? 'Building is off on this installation, so a version is published by uploading it.'
                    : 'None of the components this version builds has a repository to build from.',
            ], 422);
        }

        return response()->json(['data' => Presenter::buildRequest($build)], 202);
    }
}
