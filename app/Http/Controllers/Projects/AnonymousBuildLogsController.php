<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Builds\BuildAccess;
use App\Http\Controllers\Projects\Concerns\SetsProjectOptIn;
use App\Models\Project;
use App\Projects\Projects;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 🛑 §8.5.22's opt-in for anonymous readers of a public project's build logs,
 * on the project page (RM-845).
 *
 * §8.5.22 requires it to be a per-project setting defaulting to off, because
 * "build logs leak paths, dependency versions and sometimes content", and
 * nothing could turn it on. It applies only to a public project
 * ({@see BuildAccess}).
 */
final class AnonymousBuildLogsController
{
    use SetsProjectOptIn;

    /**
     * Let anonymous readers of a public project read its build logs, or stop them.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     *
     * @throws NotFoundHttpException when the person may not change the project's settings
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, Projects $projects): RedirectResponse
    {
        return $this->setOptIn($request, $project, $projects, 'anonymous_build_logs');
    }
}
