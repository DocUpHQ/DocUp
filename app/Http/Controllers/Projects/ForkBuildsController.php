<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Projects\Concerns\SetsProjectOptIn;
use App\Models\Project;
use App\Projects\Projects;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 🛑 §8.5.10's opt-in for pull requests from forks, on the project page
 * (RM-416).
 *
 * The pipeline refused every fork's pull request with
 * `rejected.fork_builds_disabled` and told the author to enable it per
 * project, and nothing could. It stays off by default (§14's threat table),
 * and a fork's build receives no secrets either way (§8.20.2).
 */
final class ForkBuildsController
{
    use SetsProjectOptIn;

    /**
     * Turn builds of pull requests from forks on or off.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     *
     * @throws NotFoundHttpException when the person may not change the project's settings
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, Projects $projects): RedirectResponse
    {
        return $this->setOptIn($request, $project, $projects, 'fork_builds_enabled');
    }
}
