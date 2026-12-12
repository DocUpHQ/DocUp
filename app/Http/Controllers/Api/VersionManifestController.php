<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Models\ProjectVersionManifest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.8's composed manifests for a version (§8.19.1).
 *
 * 🛑 **Read-only, and that is the requirement rather than an omission.** A
 * manifest is the composer's record of what it assembled — §4.3/6 says nothing
 * rewrites documentation on the serving path, and a manifest is what the
 * serving path reads. A `PATCH` here would be an edit to the description of a
 * published artifact that the artifact itself no longer matches, which is
 * precisely the drift §8.8's gate exists to detect.
 *
 * Revisions are listed newest first, because the question an operator arrives
 * with is "what does this version serve now, and what did it serve before".
 */
final class VersionManifestController
{
    use ResolvesApiSubjects;

    /** A version's composed manifests (§8.8). */
    public function index(Request $request, string $project, string $version): JsonResponse
    {
        $resolved = $this->locateVersion($project, $version);

        /** @var list<ProjectVersionManifest> $manifests */
        $manifests = array_values(
            ProjectVersionManifest::query()
                ->where('project_version_id', $resolved->id)
                ->orderByDesc('revision')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(
                static fn (ProjectVersionManifest $m): array => Presenter::versionManifest($m),
                $manifests,
            ),
        ]);
    }

    /** One of a version's composed manifests (§8.8). */
    public function show(Request $request, string $project, string $version, string $manifest): JsonResponse
    {
        $resolved = $this->locateVersion($project, $version);

        return new JsonResponse([
            'data' => Presenter::versionManifest(
                $this->locateWithin(
                    ProjectVersionManifest::class,
                    $manifest,
                    'project_version_id',
                    $resolved->id,
                ),
            ),
        ]);
    }
}
