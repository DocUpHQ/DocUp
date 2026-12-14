<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Access\ReaderPolicies;
use App\Domains\DomainRefused;
use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Give the project a reader policy from the Access screen (§8.12.9;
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
            try {
                $policies->createFor(project: $project, allowNetworkOnlyAccess: false, actorId: $actor->id);
            } catch (DomainRefused $refused) {
                // §8.10.20 (RM-229): a project sharing a hostname with an open one
                // cannot close itself alone. The message names the hostname, which
                // this operator administers, so it is theirs to read.
                return back()->withErrors(['policy' => $refused->identifier().': '.$refused->getMessage()]);
            }
        }

        return back()->with('status', 'policy-created');
    }
}
