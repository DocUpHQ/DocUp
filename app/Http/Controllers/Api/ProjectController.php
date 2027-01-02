<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\AccessLevel;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Models\Project;
use App\Projects\Projects;
use App\Versions\VersioningScheme;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Projects, as §8.19.1's floor requires them (§8.2).
 *
 * 🛑 **Nothing created a project before this phase.** The dashboard had `index`
 * and `show`; the API had the publish endpoints. Every `Project` row in the
 * product came from a factory — which is why {@see Projects} exists and why
 * `setVisibility()` moved into it rather than being copied here.
 *
 * 🛑 The listing is **not** filtered by the holder's roles, and that needs
 * saying because it looks like an omission. §8.2.1's global scope confines it
 * to the token's organisation, and {@see ApiToken::reaches()}
 * confines a narrowed token to its own subject — but a token scoped to the
 * organisation legitimately lists every project in it, because `organisation
 * .view` is what it holds. Per-project role filtering belongs to the dashboard,
 * where a person browses; a credential that was granted the organisation is not
 * browsing.
 */
final class ProjectController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Projects  $projects  the one write path for projects */
    public function __construct(private readonly Projects $projects) {}

    /** Every project in the token's organisation (§8.2.1). */
    public function index(Request $request): JsonResponse
    {
        /** @var list<Project> $projects */
        $projects = array_values(Project::query()->orderBy('slug')->get()->all());

        return new JsonResponse([
            'data' => array_map(fn (Project $project): array => Presenter::project($project), $projects),
        ]);
    }

    /** Create a project (§8.2). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            /*
             * Validated against the enum rather than a string list, so §12.3's
             * lattice has one definition and this cannot drift from it.
             */
            'visibility' => ['sometimes', Rule::enum(AccessLevel::class)],
            /*
             * §8.6.9's three schemes, settable only here: it decides how many
             * segments of §7.3's grammar the project's URLs carry, so changing
             * it later would change every URL the project has.
             * {@see Projects::create()} carries the argument.
             */
            'versioning_scheme' => ['sometimes', Rule::enum(VersioningScheme::class)],
        ]);

        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        if (! $token instanceof ApiToken) {
            abort(401);
        }

        $project = $this->projects->create(
            organisationId: $token->organisation_id,
            slug: (string) $validated['slug'],
            name: (string) $validated['name'],
            description: isset($validated['description']) ? (string) $validated['description'] : null,
            /*
             * 🛑 `members` when unstated, which is {@see Projects::create()}'s
             * own default repeated here only to be explicit about it. §8.2.10
             * makes visibility the kill switch, and a resource whose default is
             * `public` is one where forgetting a field publishes documentation.
             */
            visibility: isset($validated['visibility'])
                ? AccessLevel::from((string) $validated['visibility'])
                : AccessLevel::Members,
            actorId: $this->actor($request),
            versioningScheme: isset($validated['versioning_scheme'])
                ? VersioningScheme::from((string) $validated['versioning_scheme'])
                : VersioningScheme::LangAndVersion,
        );

        return new JsonResponse(['data' => Presenter::project($project)], 201);
    }

    /** One project (§8.2). */
    public function show(Request $request, string $project): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::project($this->locate(Project::class, $project))]);
    }

    /**
     * Change a project's descriptive fields (§8.2), its reader-chrome
     * settings (§8.15, D1-03) and its version ordering (§8.6.5,
     * A-12).
     *
     * Shapes only here; the vocabularies, the selector grammar and the
     * order's slugs are checked by {@see Projects::update()}, so the
     * dashboard meets the same refusal (`project.setting_refused`, 422).
     */
    public function update(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'min:1', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'chrome_mode' => ['sometimes', 'string', 'max:16'],
            'notify_old_version' => ['sometimes', 'boolean'],
            'notify_development_version' => ['sometimes', 'boolean'],
            'notify_pull_request' => ['sometimes', 'boolean'],
            'addons_search_takeover' => ['sometimes', 'boolean'],
            'addons_search_selector' => ['sometimes', 'nullable', 'string', 'max:200'],
            'version_comparator' => ['sometimes', 'string', 'max:16'],
            'pin_channels_to_top' => ['sometimes', 'boolean'],
            'version_order' => ['sometimes', 'array', 'max:500'],
            'version_order.*' => ['string', 'max:255'],
            // §8.7.12's composition mode (RM-367); Projects refuses a value outside the two.
            'merge_policy' => ['sometimes', 'string', 'max:16'],
            // 🛑 §8.5.10's opt-in for pull requests from forks (RM-416).
            'fork_builds_enabled' => ['sometimes', 'boolean'],
            // 🛑 §8.5.22's opt-in for anonymous readers of a public project's build logs (RM-845).
            'anonymous_build_logs' => ['sometimes', 'boolean'],
        ]);

        $changes = [];

        foreach ($validated as $field => $value) {
            // `boolean` admits "1" and "true"; the writer takes a real bool.
            $changes[$field] = in_array($field, ['notify_old_version', 'notify_development_version', 'notify_pull_request', 'addons_search_takeover', 'pin_channels_to_top', 'fork_builds_enabled', 'anonymous_build_logs'], true)
                ? (bool) $value
                : $value;
        }

        return new JsonResponse([
            'data' => Presenter::project($this->projects->update($resolved, $changes, $this->actor($request))),
        ]);
    }

    /** Soft-delete a project, refused while a domain still mounts it (§8.2). */
    public function destroy(Request $request, string $project): JsonResponse
    {
        $this->projects->delete($this->locate(Project::class, $project), $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
