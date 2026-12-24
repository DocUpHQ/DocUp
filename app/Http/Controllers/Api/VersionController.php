<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Capability;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Http\Controllers\Api\Dashboard\ProjectVersionController;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Versions\VersionOperations;
use App\Versions\VersionOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Project versions, as the **token** API writes them (§8.6, §8.19.1).
 *
 * 🛑 Distinct from {@see ProjectVersionController},
 * which is the dashboard's session-authenticated read of the same rows. The two
 * differ in credential and in what they are allowed to show: that one offers
 * `?include=hidden` to somebody who holds `project.update`, because the SET of
 * hidden versions is itself information about the project. This one lists the
 * hidden versions to a credential that holds `project.update` too, and to no
 * other: its list route asks only for `project.view` (RM-805, B19-15).
 *
 * 🛑 Ordered by {@see VersionOrder}, never by the database, for the reason that
 * controller gives: §8.6.5 makes the flyout's order the project's comparator,
 * and an API returning insertion order would be a second ordering for a client
 * to disagree with the flyout about.
 */
final class VersionController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /**
     * @param  VersionOperations  $versions  renames and bulk changes to versions (§8.6.6, §8.6.7)
     * @param  VersionOrder  $order  the version order the flyout and the API share (§8.6.5)
     */
    public function __construct(
        private readonly VersionOperations $versions,
        private readonly VersionOrder $order,
    ) {}

    /** A project's versions, in the order the dashboard shows them (§8.6.5). */
    public function index(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        /*
         * 🛑 Hidden versions only for a credential that may change versions.
         * The route asks for project.view, so a reader's token listed the
         * unreleased versions the dashboard hides from them (§8.6.2; RM-805,
         * B19-15). The set of hidden versions is itself information.
         */
        $includeHidden = $this->tokenMay($request, Capability::ProjectUpdate, $resolved);

        /** @var list<ProjectVersion> $versions */
        $versions = array_values(array_filter(
            ProjectVersion::query()->where('project_id', $resolved->id)->get()->all(),
            static fn (ProjectVersion $version): bool => $includeHidden || $version->listed,
        ));

        $ordered = $this->order->forDashboard($resolved, $versions);

        return new JsonResponse([
            'data' => array_map(fn (ProjectVersion $v): array => Presenter::version($v), $ordered),
        ]);
    }

    /** Create a version by hand (§8.6, §8.19.6). */
    public function store(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:80'],
            /*
             * 🛑 `preview` is absent from this list on purpose, and
             * {@see VersionOperations::create()} refuses it again rather than
             * trusting the rule to be here. §8.20.1 makes a preview the
             * property of a pull request: the machinery creates it, expires it
             * when the pull request closes and deletes its artifacts seven days
             * later, all from `version_previews` — which this path would not
             * write. A hand-made preview would never be torn down and would
             * serve on no host.
             */
            'kind' => ['sometimes', 'string', 'in:channel,release'],
            'language' => ['sometimes', 'string', 'max:5'],
            'active' => ['sometimes', 'boolean'],
            'listed' => ['sometimes', 'boolean'],
        ]);

        $version = $this->versions->create(
            project: $resolved,
            slug: (string) $validated['slug'],
            kind: (string) ($validated['kind'] ?? 'channel'),
            language: (string) ($validated['language'] ?? 'en'),
            active: (bool) ($validated['active'] ?? true),
            listed: (bool) ($validated['listed'] ?? true),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::version($version)], 201);
    }

    /** One of a project's versions (§8.6). */
    public function show(Request $request, string $project, string $version): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::version($this->locateVersion($project, $version))]);
    }

    /**
     * Rename, activate or hide a version (§8.6.6, §8.6.7), or set its layout (§8.7.6).
     *
     * 🛑 A rename goes through {@see VersionOperations::rename()}, which writes
     * the 301 in the same transaction. §8.6.6: "a renamed slug MUST leave a
     * working 301 behind it" — a rename that committed and a history row that
     * did not is a URL that 404s for everybody who had the old link, which is
     * the entire failure the requirement exists to prevent.
     *
     * The rename happens **last**, after `active` and `listed`, so a request
     * carrying both does not leave a renamed version with the old flags when
     * the slug is refused.
     *
     * @throws ValidationException when the layout is refused (RM-563)
     */
    public function update(Request $request, string $project, string $version): JsonResponse
    {
        $resolved = $this->locateVersion($project, $version);

        $validated = $request->validate([
            'slug' => ['sometimes', 'string', 'max:80'],
            'active' => ['sometimes', 'boolean'],
            'listed' => ['sometimes', 'boolean'],
            'layout' => ['sometimes', 'nullable', 'list'],
        ]);

        // §8.7.6's layout, checked against the mounts before anything else changes (RM-563).
        if (array_key_exists('layout', $validated)) {
            /** @var list<mixed>|null $layout */
            $layout = $validated['layout'];
            $problems = $this->versions->setLayout($resolved, $layout, $this->actor($request));

            if ($problems !== []) {
                throw ValidationException::withMessages(['layout' => $problems]);
            }

            $resolved = $resolved->fresh() ?? $resolved;
        }

        if (array_key_exists('active', $validated)) {
            $this->versions->setActive([$resolved], (bool) $validated['active'], $this->actor($request));
            $resolved = $resolved->fresh() ?? $resolved;
        }

        if (array_key_exists('listed', $validated)) {
            /*
             * 🛑 Through {@see VersionOperations::setListed()}, and the reason is
             * §8.22.4 rather than tidiness.
             *
             * §8.6.2's `listed` is carried in the routing snapshot, so a write here
             * would bump the routing epoch and still write no **audit row**, and
             * §8.22.4 is categorical — "Each state-changing action MUST emit at least
             * one audit event, and the mutation and its audit row MUST commit in
             * **one transaction**". Hiding a version removes it from the flyout, the
             * sitemap, `llms.txt` and search for every reader, and the record must say
             * who did that and when. One writer per column, because several writers
             * are each correct in a different respect and none in all of them.
             */
            $this->versions->setListed($resolved, (bool) $validated['listed'], $this->actor($request));
            $resolved = $resolved->fresh() ?? $resolved;
        }

        if (array_key_exists('slug', $validated) && (string) $validated['slug'] !== $resolved->slug) {
            $resolved = $this->versions->rename(
                $resolved,
                (string) $validated['slug'],
                $this->actor($request),
                mayChangeAccess: $this->tokenMay($request, Capability::ProjectVisibilityUpdate),
            );
        }

        return new JsonResponse(['data' => Presenter::version($resolved)]);
    }

    /**
     * Delete a version and its artifacts (§8.6.7).
     *
     * `?artifacts_only=1` is §8.6.7's "wipe version" — it discards the
     * artifacts and keeps the row, which is what an operator wants when a
     * version published something it should not have but the version itself
     * still exists upstream.
     */
    public function destroy(Request $request, string $project, string $version): JsonResponse
    {
        $resolved = $this->locateVersion($project, $version);
        $actor = $this->actor($request);

        if ($request->boolean('artifacts_only')) {
            $wiped = $this->versions->wipe($resolved, $actor);

            return new JsonResponse(['data' => ['wiped_builds' => $wiped]]);
        }

        $this->versions->delete($resolved, $actor);

        return new JsonResponse(null, 204);
    }
}
