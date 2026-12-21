<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Http\Middleware\ResolveOrganisation;
use App\Knowledge\HiddenTextFlags;
use App\Models\Project;
use App\Projects\AiCrawlerSettings;
use App\Projects\ProjectNavigation;
use App\Seo\AiCrawlers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A project's "AI agents" page (§8.24).
 *
 * It holds §8.24.17's AI crawler policy — whether the project's robots.txt
 * asks training crawlers, AI search crawlers and agents fetching for a person
 * to stay away — and §8.24.9's hidden-text flag: the pages whose text lost a tag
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
    public function show(
        Request $request,
        string $organisationSlug,
        Project $project,
        HiddenTextFlags $flags,
        AiCrawlerSettings $crawlers,
    ): Response {
        abort_unless($request->user()?->can(Capability::ProjectUpdate->value, $project) === true, 404);

        return Inertia::render('Projects/Agents', [
            'nav' => ProjectNavigation::for($request->user(), $organisationSlug, $project, 'agents'),
            'project' => ['slug' => $project->slug, 'name' => $project->name],
            'crawlers' => $crawlers->describe($project),
            'saved' => $request->session()->get('agents_saved') === true,
            'hidden' => [...$flags->forProject($project), 'limit' => HiddenTextFlags::MAX_PAGES],
            // §9.5.2: every string on the page, from the message file (RM-71).
            't' => __('dashboard.agents'),
        ]);
    }

    /**
     * §8.24.17: change the project's AI crawler policy, through the same
     * audited service API v3 and the CLI call.
     *
     * @param  string  $organisationSlug  the `{organisation}` route parameter; see {@see self::show()}
     */
    public function update(Request $request, string $organisationSlug, Project $project, AiCrawlerSettings $crawlers): RedirectResponse
    {
        abort_unless($request->user()?->can(Capability::ProjectUpdate->value, $project) === true, 404);

        $rules = [];

        foreach (array_keys(AiCrawlers::KINDS) as $kind) {
            $rules[$kind] = ['sometimes', 'string', Rule::in(AiCrawlers::CHOICES)];
        }

        /** @var array<string, string> $choices */
        $choices = $request->validate($rules);

        $crawlers->set($project, $choices, $request->user()->id);

        return back()->with('agents_saved', true);
    }
}
