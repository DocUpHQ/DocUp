<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\AccessLevel;
use App\Composition\LockedComponents;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Versions\VersionOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * §12.3's version-level access level (§8.19.1).
 *
 * 🛑 **This endpoint exists because the exit criterion could not be met without
 * it, and the gap it closes is the interesting part.**
 * `project_versions.visibility` defaults to `restricted` — fail-closed, and
 * correctly so (§10.4 and the model's own note: "reading null from it is worse
 * than reading a restrictive value"). `VersionOperations::create()` deliberately
 * does not take a level from the caller. So a version created through the API
 * and published to was a 404 for every reader, with no API surface to change
 * it: §8.19.1's parity rule was unmet in the one direction that makes the whole
 * resource floor useless.
 *
 * 🛑 It takes `project.visibility.update`, the **same** capability as the
 * project's own — not `project.update`. §12.2 separates them because changing
 * who may read documentation is a different act from editing it, and a version
 * is where §12.3's lattice is actually decided for a reader.
 *
 * 🛑 The write carries §8.6.3's latch and §10.8's `authz_epoch` bump, which is
 * why it delegates to {@see VersionOperations::setVisibility()} rather than
 * writing the column. A caller that wrote it here would make a version private
 * and leave it readable from the decision caches.
 */
final class VersionVisibilityController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  VersionOperations  $versions  renames and bulk changes to versions (§8.6.6, §8.6.7)
     */
    public function __construct(private readonly VersionOperations $versions) {}

    /** Change a version's access level (§12.3). */
    public function __invoke(Request $request, string $project, string $version): JsonResponse
    {
        $resolved = $this->locateVersion($project, $version);

        $validated = $request->validate([
            'visibility' => ['required', Rule::enum(AccessLevel::class)],
        ]);

        $this->versions->setVisibility(
            $resolved,
            AccessLevel::from((string) $validated['visibility']),
            $this->actor($request),
        );

        $resolved->refresh();

        return new JsonResponse([
            'data' => Presenter::version($resolved),
            // §8.7.7's ceilings do not follow the version, so the caller is
            // told which components still refuse the readers it now admits.
            'locked_components' => $resolved->project instanceof Project
                ? (new LockedComponents)->in($resolved->project, $resolved)
                : [],
        ]);
    }
}
