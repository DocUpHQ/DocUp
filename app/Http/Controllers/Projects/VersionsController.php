<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Artifacts\IngestCaps;
use App\Auth\AccessLevel;
use App\Auth\Capability;
use App\Builds\ManualBuilds;
use App\Composition\HeldChanges;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Http\Middleware\ResolveOrganisation;
use App\Models\BuildSchedule;
use App\Models\DriftEvent;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\ProjectAddresses;
use App\Projects\ProjectNavigation;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use App\Versions\VersionOrder;
use App\Versions\VersionRefused;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A project's versions in the dashboard (§8.6, §17 P48 D2; RM-319).
 *
 * Create, rename, activate, hide, set the default, set who can read, and
 * delete: each is the API's operation of the same name, called through the
 * same service ({@see VersionOperations}, {@see DefaultVersionPointer}).
 * 🛑 Nothing is decided here that the API does not decide too (§8.19.1): the
 * slug rules, the quota, the audit rows and the routing-epoch bump all live
 * behind those calls, so a version changed by a click and one changed by a
 * script cannot come out differently.
 *
 * The capabilities are the API's, route for route: `project.update` for
 * everything but who can read, which is `project.visibility.update` (§12.2
 * separates them, and §8.13.5 gives the second a shorter step-up window).
 */
final class VersionsController
{
    use ResolvesProjectSubjects;

    /**
     * @param  VersionOperations  $versions  the API's own version operations
     * @param  VersionOrder  $order  §8.6.12's order, so the list reads as the reader's switcher does
     * @param  ProjectAddresses  $addresses  where each version is read
     * @param  HeldChanges  $held  §8.8.7's changes waiting for approval (RM-366)
     * @param  ManualBuilds  $builds  whether "Build now" can start (RM-408)
     */
    public function __construct(
        private readonly VersionOperations $versions,
        private readonly VersionOrder $order,
        private readonly ProjectAddresses $addresses,
        private readonly HeldChanges $held,
        private readonly ManualBuilds $builds,
    ) {}

    /**
     * The list, and what this person may do to it.
     *
     * @param  string  $organisationSlug  the `{organisation}` route parameter,
     *                                    already resolved and authorised by
     *                                    {@see ResolveOrganisation}. Declared
     *                                    because route parameters bind by
     *                                    POSITION.
     */
    public function index(Request $request, string $organisationSlug, Project $project): Response
    {
        $actor = $this->authorised($request, $project, Capability::ProjectView);

        $addresses = $this->addresses->of($project);
        $mayPublish = $actor->can(Capability::ProjectVersionPublish->value, $project) === true;

        $versions = $this->order->forDashboard(
            $project,
            array_values(ProjectVersion::query()->where('project_id', $project->id)->get()->all()),
        );

        /*
         * For the whole list at once, and the project from the model in
         * hand. Row by row, 300 versions cost about 900 queries for one view
         * of this page (RM-806, B21-14).
         */
        foreach ($versions as $version) {
            $version->setRelation('project', $project);
        }

        $held = $mayPublish ? $this->held->waitingFor($versions) : [];
        $buildable = $mayPublish ? $this->builds->buildableAmong($versions) : [];

        return Inertia::render('Projects/Versions', [
            'nav' => ProjectNavigation::for($actor, $organisationSlug, $project, 'versions'),
            'organisation' => ['slug' => $organisationSlug],
            'project' => ['uuid' => $project->uuid, 'slug' => $project->slug, 'name' => $project->name],

            'versions' => array_map(fn (ProjectVersion $version): array => [
                'uuid' => $version->uuid,
                'slug' => $version->slug,
                'kind' => $version->kind,
                'language' => $version->language,
                'active' => $version->active,
                'listed' => $version->listed,
                'published' => $version->published,
                'visibility' => $version->visibility->value,
                'is_default' => $project->default_version_id === $version->id,
                // A version that follows a branch or tag is renamed and
                // removed by the repository, so the page says which these are.
                'follows' => $version->ref_name,
                'url' => $version->published ? $this->addresses->ofVersion($project, $version, $addresses) : null,
                /*
                 * §8.8.7's held change (RM-366): when one is waiting, how many
                 * mounts it changes and since when, so the page can offer the
                 * decision. Only to somebody who may make it.
                 */
                'held' => isset($held[$version->id]) ? self::heldOn($held[$version->id]) : null,
                // RM-408: "Build now", offered only where it can start.
                'buildable' => isset($buildable[$version->id]),
                /*
                 * §8.8.5's pin (RM-812): it blocks every automatic publish
                 * until a human unpins, so the page says so, and why. The
                 * reason is what the person who rolled back wrote.
                 */
                'pinned' => $version->pinned,
                'pinned_reason' => $version->pinned ? $version->pinned_reason : null,
            ], $versions),

            /*
             * §8.5.3's per-version schedules (RM-418): the API makes them,
             * and nothing on a page could. Each with its next
             * run in its own zone, the one the person chose (§8.22.13).
             */
            'schedules' => $this->schedulesOf($project, $versions),
            // What the page offers. Each action's own route still checks.
            'may' => [
                'update' => $actor->can(Capability::ProjectUpdate->value, $project) === true,
                'publish' => $actor->can(Capability::ProjectVersionPublish->value, $project) === true,
                'visibility' => $actor->can(Capability::ProjectVisibilityUpdate->value, $project) === true,
                // §8.8.5: rolling back withdraws what readers see, so it is its own capability.
                'rollback' => $actor->can(Capability::ProjectVersionRollback->value, $project) === true,
            ],

            'levels' => array_map(static fn (AccessLevel $level): string => $level->value, AccessLevel::cases()),

            // §8.19.6's archive ceiling, so the upload form states it before
            // somebody waits for a file that would be refused.
            'upload_limit_megabytes' => (int) floor(IngestCaps::fromConfig()->archiveBytes / 1_048_576),

            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => [
                ...(array) __('dashboard.versions'),
                'level_names' => __('dashboard.project.level_names'),
                // One sentence a level, and the same sentence the creation form uses.
                'level_help' => __('dashboard.project_create.level_help'),
            ],
        ]);
    }

    /** Create a version by hand: the target of an upload (§8.19.6). */
    public function store(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectUpdate);

        // The API's rules for the same fields (Api\VersionController::store).
        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:80'],
            'kind' => ['required', 'string', Rule::in(['channel', 'release'])],
            'language' => ['required', 'string', 'max:5'],
        ]);

        try {
            $version = $this->versions->create(
                project: $project,
                slug: (string) $validated['slug'],
                kind: (string) $validated['kind'],
                language: (string) $validated['language'],
                actorId: $actor->id,
            );
        } catch (VersionRefused $refused) {
            throw ValidationException::withMessages(['slug' => $refused->userMessage()]);
        }

        return back()->with('status', (string) __('dashboard.versions.created', ['version' => $version->slug]));
    }

    /**
     * Rename, activate or deactivate, list or hide.
     *
     * One field a request, as the page sends them: each is its own decision
     * with its own audit row, and a form that changed three at once would
     * leave an operator reading the log to work out which one mattered.
     */
    public function update(Request $request, string $organisationSlug, Project $project, string $version): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectUpdate);
        $resolved = $this->versionOf($project, $version);

        $validated = $request->validate([
            'slug' => ['sometimes', 'string', 'max:80'],
            'active' => ['sometimes', 'boolean'],
            'listed' => ['sometimes', 'boolean'],
        ]);

        try {
            if (array_key_exists('active', $validated)) {
                $this->versions->setActive([$resolved], (bool) $validated['active'], $actor->id);
            }

            if (array_key_exists('listed', $validated)) {
                $this->versions->setListed($resolved, (bool) $validated['listed'], $actor->id);
            }

            if (array_key_exists('slug', $validated) && (string) $validated['slug'] !== $resolved->slug) {
                $this->versions->rename(
                    $resolved,
                    (string) $validated['slug'],
                    $actor->id,
                    mayChangeAccess: $actor->can(Capability::ProjectVisibilityUpdate->value, $project),
                );
            }
        } catch (VersionRefused $refused) {
            throw ValidationException::withMessages(['slug' => $refused->userMessage()]);
        }

        return back()->with('status', (string) __('dashboard.versions.saved'));
    }

    /**
     * Delete the version and everything published under it.
     *
     * 🛑 Not undoable: the artifacts are discarded with it (§8.8.9). The page
     * asks first, by name.
     */
    public function destroy(Request $request, string $organisationSlug, Project $project, string $version): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectUpdate);
        $resolved = $this->versionOf($project, $version);
        $slug = $resolved->slug;

        $this->versions->delete($resolved, $actor->id);

        return back()->with('status', (string) __('dashboard.versions.deleted', ['version' => $slug]));
    }

    /**
     * The project's build schedules, oldest first.
     *
     * @param  list<ProjectVersion>  $versions  the project's versions, to name each schedule's
     * @return list<array{uuid: string, version: string|null, cron_expression: string, timezone: string, enabled: bool, next_run: string|null}>
     */
    private function schedulesOf(Project $project, array $versions): array
    {
        $slugs = [];

        foreach ($versions as $version) {
            $slugs[$version->id] = $version->slug;
        }

        return array_values(array_map(static fn (BuildSchedule $schedule): array => [
            'uuid' => (string) $schedule->uuid,
            // Null is the project's default version, whichever that is when it fires.
            'version' => $schedule->project_version_id === null ? null : ($slugs[$schedule->project_version_id] ?? null),
            'cron_expression' => $schedule->cron_expression,
            'timezone' => $schedule->timezone,
            'enabled' => $schedule->enabled,
            'next_run' => $schedule->next_run_at?->setTimezone($schedule->timezone)->format('Y-m-d H:i T'),
        ], BuildSchedule::query()->where('project_id', $project->id)->orderBy('id')->get()->all()));
    }

    /**
     * The change waiting for approval on a version, as the page shows it.
     *
     * @return array{event: string, mounts_changed: int, since: string|null}
     */
    private static function heldOn(DriftEvent $event): array
    {
        $mounts = $event->changes_json['mounts'] ?? [];

        return [
            // RM-554: sent back with the decision, so only this change is decided.
            'event' => Uuid::toText($event->id),
            'mounts_changed' => is_array($mounts) ? count($mounts) : 0,
            'since' => $event->created_at?->toIso8601String(),
        ];
    }
}
