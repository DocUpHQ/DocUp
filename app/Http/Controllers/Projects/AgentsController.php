<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Http\Middleware\ResolveOrganisation;
use App\Knowledge\HiddenTextFlags;
use App\Models\Project;
use App\Projects\ProjectNavigation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A project's "AI agents" page (§8.24).
 *
 * It opens with §8.24.9's hidden-text flag: the pages whose text lost a tag
 * character, a bidirectional control or a run of variation selectors before
 * search or an agent read it. Those characters are how instructions are hidden
 * from the person reviewing a page, so the administrators who can find out how
 * they got there are told where they were.
 *
 * `project.update`, as the other settings pages that only administrators
 * act on: the list names pages that may hold an attack, and a reader of the
 * project has no use for it.
 */
final class AgentsController
{
    /**
     * @param  string  $organisationSlug  the `{organisation}` route parameter,
     *                                    already resolved and authorised by
     *                                    {@see ResolveOrganisation}. Declared
     *                                    because route parameters bind by
     *                                    POSITION.
     */
    public function show(Request $request, string $organisationSlug, Project $project, HiddenTextFlags $flags): Response
    {
        abort_unless($request->user()?->can(Capability::ProjectUpdate->value, $project) === true, 404);

        return Inertia::render('Projects/Agents', [
            'nav' => ProjectNavigation::for($request->user(), $organisationSlug, $project, 'agents'),
            'project' => ['slug' => $project->slug, 'name' => $project->name],
            'hidden' => [...$flags->forProject($project), 'limit' => HiddenTextFlags::MAX_PAGES],
            // §9.5.2: every string on the page, from the message file (RM-71).
            't' => __('dashboard.agents'),
        ]);
    }
}
