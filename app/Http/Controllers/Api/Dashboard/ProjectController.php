<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api\Dashboard;

use App\Addons\ChromeHealth;
use App\Api\Presenter;
use App\Auth\Capability;
use App\Http\Middleware\ResolveOrganisation;
use App\Models\Organisation;
use App\Models\Project;
use App\Projects\ProjectListing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The API surface for projects.
 *
 * 🛑 §8.2.2 names the UI, the API **and direct identifier access** as three
 * routes that must all answer 404. This is the second and third: `{project}`
 * binds by UUID as well as by slug, so asking for a known identifier from
 * another organisation resolves nothing and 404s — knowing the key does not
 * help, which is the whole point of the requirement listing identifier access
 * separately.
 */
final class ProjectController
{
    /** The organisation's projects, by slug (§8.2.2). */
    public function index(Request $request): JsonResponse
    {
        /** @var Organisation $organisation */
        $organisation = $request->attributes->get('organisation');

        // 🛑 RM-615: only what this person may see listed (§8.2.9).
        $projects = ProjectListing::for($request->user(), $organisation);

        return new JsonResponse([
            'data' => $projects->map(fn (Project $project): array => $this->present($project))->all(),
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
    public function show(Request $request, string $organisationSlug, Project $project): JsonResponse
    {
        // `=== true`, not a nullable bool: abort_unless() treats null as
        // falsy and would 404 anyway, but relying on that makes the
        // security of this line depend on a coercion rule nobody checks.
        abort_unless($request->user()?->can(Capability::ProjectView->value, $project) === true, 404);

        return new JsonResponse(['data' => $this->present($project)]);
    }

    /**
     * 🛑 {@see Presenter::project()} and then this endpoint's one addition.
     *
     * It was a local shape until §8.19.1's contract walk compared the two,
     * and the drift it had accumulated is the argument for the rule: this
     * endpoint answered `uuid` where every other project response answers
     * `id`, and omitted `merge_policy` and `created_at` entirely. A client
     * reading the organisation-scoped listing and a client reading
     * `/api/v3/projects` were reading two different resources with one name.
     *
     * ADR 0006's presentation boundary is unchanged — the raw 16 bytes still
     * never leave — it is only named `id` now, once, in one place.
     *
     * @return array<string, mixed>
     */
    private function present(Project $project): array
    {
        return [
            ...Presenter::project($project),

            /*
             * 🛑 §8.15.4's per-project warning, which the requirement asks to
             * be "surfaced":
             * "An artifact that cannot be injected MUST fall back to
             * `chrome_mode: api_only` for that build, surfaced as a
             * **per-project warning naming the affected files**."
             *
             * Here rather than on a page of its own, because the question an
             * operator is asking — "why has my documentation no version
             * switcher" — is a question about the project. §8.15.3's
             * per-build warning is on the build endpoint, where a build's
             * own facts live.
             */
            /*
             * Declared `array?` in {@see \App\Api\Schema}: present on the
             * dashboard's own reads and absent from the token surface, because
             * §8.15.4's warning is for an operator looking at a page and the
             * health probe it runs is not something to put behind every
             * automated listing.
             */
            'chrome' => app(ChromeHealth::class)->forProject($project),
        ];
    }
}
