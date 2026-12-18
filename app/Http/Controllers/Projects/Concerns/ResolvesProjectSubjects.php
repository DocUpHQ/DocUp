<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects\Concerns;

use App\Auth\Capability;
use App\Models\Build;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\Request;

/**
 * Who is asking, and which of the project's own rows they named (§17 P48, D2).
 *
 * Shared by the project's versions, uploads and builds pages, so the three
 * answer the same way to the same wrong reference.
 */
trait ResolvesProjectSubjects
{
    /**
     * The signed-in person, when they hold the capability on this project.
     *
     * 🛑 §8.2.2: 404 and never 403. Another tenant's project was already a
     * 404 at route binding; this is a member without the capability, and the
     * answer is the same so the two cannot be told apart.
     */
    private function authorised(Request $request, Project $project, Capability $capability): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && $actor->can($capability->value, $project) === true, 404);

        return $actor;
    }

    /**
     * One of this project's versions, by its identifier.
     *
     * 🛑 By identifier and not by slug. A version's slug is unique only
     * within a language (§10.4), and renaming is one of the actions these
     * routes carry, so a slug in the address would name a different row
     * after the request than before it. The `project_id` clause is what makes
     * another project's version a 404 here (§8.2.2).
     */
    private function versionOf(Project $project, string $reference): ProjectVersion
    {
        $id = Uuid::tryToBytes($reference);

        $version = $id === null
            ? null
            : ProjectVersion::query()->where('project_id', $project->id)->whereKey($id)->first();

        abort_unless($version instanceof ProjectVersion, 404);

        return $version;
    }

    /**
     * One of this project's builds, by the hexadecimal reference the API and
     * the build list both print.
     */
    private function buildOf(Project $project, string $reference): Build
    {
        $build = null;

        if (preg_match('/\A[0-9a-f]{32}\z/', $reference) === 1) {
            $build = Build::query()
                ->whereKey((string) hex2bin($reference))
                ->whereIn('project_version_id', ProjectVersion::query()->where('project_id', $project->id)->select('id'))
                ->first();
        }

        abort_unless($build instanceof Build, 404);

        return $build;
    }
}
