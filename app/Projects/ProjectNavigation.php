<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Auth\Capability;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;

/**
 * The links between a project's dashboard pages (§9.5.1, WCAG 2.4.5; RM-281).
 *
 * The project page was the only way to each of the others, and nothing but the
 * browser's Back button led out of them. One list, sent to every one, so the
 * links are the same and in the same order on each (WCAG 3.2.3), and a page
 * added here is reachable from all of them.
 *
 * Only pages this person may open are listed. Each page still makes its own
 * check: a link that is missing refuses nobody.
 */
final class ProjectNavigation
{
    /**
     * Each page: its route, its label in `dashboard.project`, and the
     * capability its own controller asks for.
     *
     * @var array<string, array{string, string, Capability}>
     */
    private const array PAGES = [
        // §17 P48, D2 (RM-319): what a project holds and where it is served,
        // before how it is configured.
        'versions' => ['versions.index', 'nav_versions', Capability::ProjectView],
        'builds' => ['builds.index', 'nav_builds', Capability::ProjectView],
        'domains' => ['domains.index', 'nav_domains', Capability::ProjectView],
        'access' => ['access', 'nav_access', Capability::ProjectVisibilityUpdate],
        'search' => ['search', 'nav_search', Capability::ProjectPolicySimulate],
        'policy-simulator' => ['policy.simulate', 'nav_policy_simulator', Capability::ProjectPolicySimulate],
        'analytics' => ['analytics', 'nav_analytics', Capability::ProjectUpdate],
        'theme' => ['theme', 'nav_theme', Capability::ProjectUpdate],
        'reader-chrome' => ['reader-chrome', 'nav_reader_chrome', Capability::ProjectUpdate],
        'api-references' => ['api-references', 'nav_api_references', Capability::ProjectUpdate],
        // §8.24 (P50): what AI agents read of the project.
        'agents' => ['agents', 'nav_agents', Capability::ProjectUpdate],
    ];

    /**
     * The links for one person, the project's own page first.
     *
     * @param  string  $current  the page being shown: `project`, or a key of {@see self::PAGES}
     * @return array{label: string, trail: array{label: string, projects: string, projects_href: string}, project: array{name: string, visibility: array{level: string, label: string}|null, default_version: array{label: string, slug: string}|null}, items: list<array{key: string, label: string, href: string, current: bool}>}
     */
    public static function for(?User $person, string $organisationSlug, Project $project, string $current): array
    {
        $link = static fn (string $key, string $route, string $label): array => [
            'key' => $key,
            'label' => $label,
            'href' => route('organisations.projects.'.$route, ['organisation' => $organisationSlug, 'project' => $project->slug], false),
            'current' => $key === $current,
        ];

        // The project's own page is its overview. The project's name is in
        // the header above the tabs, so a tab called by it said it twice.
        $items = [$link('project', 'show', (string) __('dashboard.project.nav_overview'))];

        foreach (self::PAGES as $key => [$route, $label, $capability]) {
            if ($person?->can($capability->value, $project) === true) {
                $items[] = $link($key, $route, (string) __('dashboard.project.'.$label));
            }
        }

        return [
            'label' => (string) __('dashboard.project.nav_label'),
            'trail' => [
                'label' => (string) __('dashboard.project.trail_label'),
                'projects' => (string) __('dashboard.project.trail_projects'),
                'projects_href' => route('organisations.projects.index', ['organisation' => $organisationSlug], false),
            ],
            'project' => self::summary($person, $project),
            'items' => $items,
        ];
    }

    /**
     * What the header above the tabs says about the project (RM-323).
     *
     * 🛑 The name is on every page that has these tabs, as it always was. The
     * visibility level and the default version are the project page's own
     * facts, so they are sent only to somebody who may open that page
     * ({@see Capability::ProjectView}). A settings page is opened by its own
     * capability, and holding one must not show what the project page would
     * have refused.
     *
     * @return array{name: string, visibility: array{level: string, label: string}|null, default_version: array{label: string, slug: string}|null}
     */
    private static function summary(?User $person, Project $project): array
    {
        $summary = ['name' => (string) $project->name, 'visibility' => null, 'default_version' => null];

        if ($person?->can(Capability::ProjectView->value, $project) !== true) {
            return $summary;
        }

        $level = $project->visibility->value;
        $summary['visibility'] = ['level' => $level, 'label' => (string) __('dashboard.project.level_names.'.$level)];

        if ($project->default_version_id !== null) {
            $slug = ProjectVersion::query()->whereKey($project->default_version_id)->value('slug');

            if (is_string($slug)) {
                $summary['default_version'] = ['label' => (string) __('dashboard.project.default_version'), 'slug' => $slug];
            }
        }

        return $summary;
    }
}
