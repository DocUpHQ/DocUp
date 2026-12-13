<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects\Concerns;

use App\Auth\Capability;
use App\Models\Project;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who may see and change a project's reader access on the dashboard (Phase
 * 42, RM-2, O-01).
 *
 * 🛑 `project.visibility.update`, the capability §8.2.10 makes the
 * operator's kill switch — the same one the API's access writes require. A
 * reader policy decides who reads a private project exactly as visibility
 * does, so changing one is no lesser act than changing the other.
 *
 * 🛑 A person without it gets 404, not 403, as every other project page does:
 * a 403 would confirm the project exists to someone who may not know it.
 */
trait AuthorisesAccessConfiguration
{
    private function authoriseAccess(Request $request, Project $project): User
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User && $actor->can(Capability::ProjectVisibilityUpdate->value, $project),
            404,
        );

        return $actor;
    }
}
