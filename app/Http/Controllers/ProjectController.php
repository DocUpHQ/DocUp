<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Access\BreakGlass;
use App\Auth\Capability;
use App\Builds\RecentBuilds;
use App\Composition\CompositionSummary;
use App\Composition\LockedComponents;
use App\Http\Middleware\ResolveOrganisation;
use App\Knowledge\HiddenTextFlags;
use App\Models\BreakGlassGrant;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Projects\ProjectListing;
use App\Projects\ProjectNavigation;
use App\Serving\CachePolicy;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The dashboard surface for projects.
 *
 * 🛑 §8.2.2: cross-tenant access returns **404, never 403**, and here that
 * needs no code at all. Route binding resolves `{project}` through the §8.2.1
 * global scope, so a project in another organisation is simply not found and
 * the framework renders 404. A 403 would require code that first located the
 * row — and locating it is already the leak.
 *
 * The capability check below is therefore about what a *member* may do, not
 * about tenancy. The two are different questions and this is the only place
 * they meet.
 */
final class ProjectController
{
    /**
     * @param  BreakGlass  $breakGlass  what the project page offers an installation owner (RM-239)
     * @param  HiddenTextFlags  $hiddenText  §8.24.9's flag, counted for the project's administrators
     */
    public function __construct(
        private readonly BreakGlass $breakGlass,
        private readonly HiddenTextFlags $hiddenText,
    ) {}

    /** The organisation's projects, by slug (§8.2.1). */
    public function index(Request $request): Response
    {
        /** @var Organisation $organisation */
        $organisation = $request->attributes->get('organisation');

        // Scoped by §8.2.1, so this cannot return another tenant's projects
        // even if someone forgets a where clause — which is the point of the
        // scope being global rather than a trait method people remember.
        // 🛑 And only the projects this person may see listed (RM-615).
        $projects = ProjectListing::for($request->user(), $organisation);

        // §12.1: decided once for the list, here, so the list and each row's
        // link cannot disagree.
        $user = $request->user();
        $viewable = array_map(static fn (Project $project): string => $project->id, ProjectListing::viewable($user, $projects));

        // One query for every default version's name, not one per row.
        /** @var array<string, string> $defaults */
        $defaults = ProjectVersion::query()
            ->whereIn('id', $projects->pluck('default_version_id')->filter()->all())
            ->pluck('slug', 'id')
            ->all();

        return Inertia::render('Projects/Index', [
            'organisation' => ['slug' => $organisation->slug, 'name' => $organisation->name],
            'projects' => $projects->map(fn (Project $project): array => [
                'uuid' => $project->uuid,
                'slug' => $project->slug,
                'name' => $project->name,
                'visibility' => $project->visibility->value,
                // RM-323: whether the row is a way in. An organisation member
                // sees every project listed, and the project page answers 404
                // to somebody who may not view it, so a row that linked there
                // was a door that did not open.
                'can_open' => in_array($project->id, $viewable, true),
                'default_version' => in_array($project->id, $viewable, true)
                    ? ($defaults[$project->default_version_id ?? ''] ?? null)
                    : null,
            ])->all(),
            // §17 P48 D2: whether the list offers "New project". The same
            // capability the creation routes ask for (§12.2).
            'can_create' => $request->user()?->can(Capability::ProjectCreate->value, $organisation->id) === true,
            'can_manage_repositories' => $request->user()?->can(
                Capability::OrganisationRepositoryManage->value,
                $organisation->id,
            ) === true,
            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => [...(array) __('dashboard.projects'), 'level_names' => __('dashboard.project.level_names')],
        ]);
    }

    /**
     * @param  string  $organisationSlug  the `{organisation}` route parameter.
     *                                    Unused — {@see ResolveOrganisation}
     *                                    has already resolved and authorised it — but
     *                                    declared because route parameters bind by
     *                                    POSITION. Omitting it made Laravel pass the
     *                                    slug as $project, which failed with a
     *                                    TypeError rather than anything that reads
     *                                    like a routing mistake.
     */
    public function show(Request $request, string $organisationSlug, Project $project): Response
    {
        // Membership got the request this far; this decides what they may see
        // of it. §12.1: the gate is the only call site.
        // `=== true`, not a nullable bool: abort_unless() treats null as
        // falsy and would 404 anyway, but relying on that makes the
        // security of this line depend on a coercion rule nobody checks.
        abort_unless($request->user()?->can(Capability::ProjectView->value, $project) === true, 404);

        return Inertia::render('Projects/Show', [
            'nav' => ProjectNavigation::for($request->user(), $organisationSlug, $project, 'project'),
            /*
             * 🛑 The organisation slug, so the page can LINK to the
             * project's own sub-pages.
             *
             * It had none, and neither did the page — so §8.12.25's policy
             * simulator and §8.16.2's search limits were both pages at URLs
             * nothing navigated to. Both requirements say "in the UI", and a
             * page an operator can only reach by typing a path is a page they
             * do not reach. The URLs are built in the template because that is
             * where the other links in this dashboard are built; the slug is
             * the one thing it cannot know.
             */
            'organisation' => ['slug' => $organisationSlug],

            'project' => [
                'uuid' => $project->uuid,
                'slug' => $project->slug,
                'name' => $project->name,
                'description' => $project->description,
                'visibility' => $project->visibility->value,
                'inherits_organisation_roles' => $project->inherit_organisation_roles,
            ],

            /*
             * 🛑 §8.7.11's dashboard warning: "`injected` ... MUST surface
             * the resulting loss of cross-project build reuse in the
             * dashboard."
             *
             * Carried as data with the warning already decided, so the
             * template renders a string rather than reimplementing the
             * rule — a `v-if="mode === 'injected'"` in a `.vue` file is a
             * second place that knows what `injected` costs, and the two
             * would eventually disagree.
             */
            'composition' => (new CompositionSummary)->forProject($project),

            // §8.7.12's mode, and whether this person may change it (RM-367).
            'compositionMode' => $project->merge_policy,
            'mayChangeComposition' => $request->user()->can(Capability::ProjectUpdate->value, $project) === true,
            'compositionModeSaved' => $request->session()->get('composition_mode_saved'),

            // §8.5.10's opt-in for pull requests from forks (RM-416), shown to those who may change it.
            'forkBuilds' => (bool) $project->fork_builds_enabled,
            // §8.5.22's opt-in for anonymous readers of build logs (RM-845), and its result.
            'anonymousBuildLogs' => (bool) $project->anonymous_build_logs,
            'anonymousBuildLogsSaved' => $request->session()->get('anonymous_build_logs_saved'),
            'forkBuildsSaved' => $request->session()->get('fork_builds_enabled_saved'),

            // §8.7.7's ceilings that still refuse readers this project admits
            // (RM-278), and whether this person may open them.
            'locked' => (new LockedComponents)->in($project),
            'mayOpenComponents' => $request->user()->can(Capability::OrganisationComponentManage->value, $project->organisation_id) === true,
            'opened' => $request->session()->get('component_opened'),

            // §8.5.23's queue position and estimated start, in the UI as well
            // as the API (RM-110), from the object the API serialises.
            'builds' => (new RecentBuilds)->forProject($project),

            /*
             * RM-368: the project's visibility, changed here as the create form
             * promises. Offered only to somebody who may change it, so the
             * control is never a door that answers 404, and the change itself
             * goes through the same capability, step-up and audit as the API.
             */
            'mayChangeVisibility' => $request->user()->can(Capability::ProjectVisibilityUpdate->value, $project) === true,
            'visibilityChanged' => $request->session()->get('visibility_changed'),
            // RM-526: a CDN may hold public pages longer than a browser, so say what to purge.
            'cdnPurgeTag' => CachePolicy::cdnMaxAge() > 60 ? 'p-'.Uuid::toText($project->id) : null,

            // §8.12.20's break-glass control (RM-239), for installation owners only.
            'breakGlass' => $this->breakGlassFor($request->user(), $project),

            // 🛑 §8.24.9: pages whose hidden text was removed, "flagged to its
            // project's administrators" — so counted only for one.
            'hiddenText' => $request->user()->can(Capability::ProjectUpdate->value, $project) === true
                ? $this->hiddenText->count($project)
                : 0,
            // §9.5.2: the page's copy comes from the message file (RM-71).
            // The build states are the overview's: one set of names for a state,
            // wherever it is shown (RM-323).
            't' => [...(array) __('dashboard.project'), 'states' => __('dashboard.overview.states')],
        ]);
    }

    /**
     * What the project page needs to offer §8.12.20's break-glass override.
     *
     * Null for anybody who is not an installation owner, so the control is
     * not offered to someone the service would only refuse. For an owner:
     * the bounds the form must meet, how many of this hour's activations are
     * spent, and the windows open on this project with who opened them, so an
     * owner in an incident can see and close them without calling the route
     * by hand. The decision is still {@see BreakGlass::open()}'s, and a refusal
     * comes back as the form's error with its identifier.
     *
     * @return array{window_minutes: int, min_reason: int, max_reason: int, max_per_hour: int, opened_this_hour: int, open: list<array{uuid: string, opened_by: string, mine: bool, reason: string, opened_at: string, expires_at: string}>}|null
     */
    private function breakGlassFor(?User $actor, Project $project): ?array
    {
        if (! $actor instanceof User || ! $this->breakGlass->mayOffer($actor)) {
            return null;
        }

        return [
            'window_minutes' => BreakGlass::WINDOW_MINUTES,
            'min_reason' => BreakGlass::MIN_REASON,
            'max_reason' => BreakGlass::MAX_REASON,
            'max_per_hour' => BreakGlass::MAX_PER_HOUR,
            'opened_this_hour' => $this->breakGlass->openedInTheLastHour($actor),
            'open' => array_map(
                static fn (BreakGlassGrant $grant): array => [
                    'uuid' => (string) $grant->uuid,
                    'opened_by' => $grant->user instanceof User ? $grant->user->name : 'a former owner',
                    'mine' => $grant->user_id === $actor->id,
                    'reason' => $grant->reason,
                    'opened_at' => $grant->opened_at->toIso8601String(),
                    'expires_at' => $grant->expires_at->toIso8601String(),
                ],
                $this->breakGlass->openOn($project),
            ),
        ];
    }
}
