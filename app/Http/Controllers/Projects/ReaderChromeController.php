<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Projects\ProjectNavigation;
use App\Projects\ProjectRefused;
use App\Projects\Projects;
use App\Versions\ExplicitVersionOrder;
use App\Versions\VersionComparator;
use App\Versions\VersionOrder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * 🛑 The dashboard's reader-chrome and version-order settings (RM-55 D1-03,
 * RM-111 A-12): §8.15.7's `chrome_mode`, §8.15.6's three banner
 * toggles, §8.15.12's search takeover and its selector, and §8.6.5's
 * comparator, pin toggle and explicit order.
 *
 * Without this screen these would be columns with no writer: an operator could not opt
 * a project out of chrome, choose `api_only`, toggle a banner or enable
 * takeover without SQL. Every value goes through {@see Projects::update()},
 * which API v3's project update calls too, so both surfaces refuse the same
 * things with the same identifier.
 *
 * `project.update` or a 404, as on the analytics and theme screens.
 */
final class ReaderChromeController
{
    /**
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function show(Request $request, string $organisationSlug, Project $project, VersionOrder $order): Response
    {
        $this->authorise($request, $project);

        /** @var list<ProjectVersion> $versions */
        $versions = array_values(ProjectVersion::query()->where('project_id', $project->id)->get()->all());

        $slugs = [];

        // In the order the flyout shows them today, so an operator starts from what readers see.
        foreach ($order->forDashboard($project, $versions) as $version) {
            $slugs[$version->slug] = true;
        }

        return Inertia::render('Projects/ReaderChrome', [
            'nav' => ProjectNavigation::for($request->user(), $organisationSlug, $project, 'reader-chrome'),
            'project' => ['slug' => $project->slug, 'name' => $project->name],
            'settings' => [
                'chrome_mode' => (string) $project->getAttribute('chrome_mode'),
                'notify_old_version' => (bool) $project->notify_old_version,
                'notify_development_version' => (bool) $project->notify_development_version,
                'notify_pull_request' => (bool) $project->notify_pull_request,
                'addons_search_takeover' => (bool) $project->addons_search_takeover,
                'addons_search_selector' => $project->getAttribute('addons_search_selector'),
                'version_comparator' => VersionComparator::fromStored($project->version_comparator)->value,
                'pin_channels_to_top' => (bool) $project->pin_channels_to_top,
                'version_order' => ExplicitVersionOrder::slugsOf($project->getAttribute('version_order')),
            ],
            'chrome_modes' => Projects::CHROME_MODES,
            'comparators' => array_map(static fn (VersionComparator $comparator): string => $comparator->value, VersionComparator::cases()),
            'version_slugs' => array_keys($slugs),
            'status' => $request->session()->get('status'),
            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => __('dashboard.reader_chrome'),
        ]);
    }

    /**
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function update(Request $request, string $organisationSlug, Project $project, Projects $projects): RedirectResponse
    {
        $actor = $this->authorise($request, $project);

        $validated = $request->validate([
            'chrome_mode' => ['required', 'string', 'max:16'],
            'notify_old_version' => ['required', 'boolean'],
            'notify_development_version' => ['required', 'boolean'],
            'notify_pull_request' => ['required', 'boolean'],
            'addons_search_takeover' => ['required', 'boolean'],
            'addons_search_selector' => ['nullable', 'string', 'max:200'],
            'version_comparator' => ['required', 'string', 'max:16'],
            'pin_channels_to_top' => ['required', 'boolean'],
            'version_order' => ['present', 'array', 'max:500'],
            'version_order.*' => ['string', 'max:255'],
        ]);

        $changes = [];

        foreach (Projects::UPDATABLE as $field) {
            if (! array_key_exists($field, $validated)) {
                continue;
            }

            $value = $validated[$field];
            $changes[$field] = in_array($field, ['notify_old_version', 'notify_development_version', 'notify_pull_request', 'addons_search_takeover', 'pin_channels_to_top'], true)
                ? (bool) $value
                : $value;
        }

        try {
            $projects->update($project, $changes, $actor->id);
        } catch (ProjectRefused $refused) {
            return back()->withErrors(['settings' => $refused->getMessage()])->withInput();
        }

        return back()->with('status', (string) __('dashboard.reader_chrome.saved'));
    }

    private function authorise(Request $request, Project $project): User
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User && $actor->can(Capability::ProjectUpdate->value, $project),
            404,
        );

        return $actor;
    }
}
