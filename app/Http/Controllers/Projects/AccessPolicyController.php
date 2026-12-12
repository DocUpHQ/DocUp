<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Access\ReaderPolicies;
use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Give the project a reader policy from the Access screen (§8.12.9; Phase 42,
 * O-01). It starts with no rules — which denies every reader, and the page
 * says so in red until a rule is written.
 */
final class AccessPolicyController
{
    use AuthorisesAccessConfiguration;

    /**
     * Give the project a reader policy, unless it has one. A new policy has no rules, so it admits
     * no reader yet (§8.12.9).
     */
    public function store(Request $request, string $organisationSlug, Project $project, ReaderPolicies $policies): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);

        if ($policies->policyRow($project) === null) {
            $policies->createFor(project: $project, allowNetworkOnlyAccess: false, actorId: $actor->id);
        }

        return back()->with('status', 'policy-created');
    }
}
