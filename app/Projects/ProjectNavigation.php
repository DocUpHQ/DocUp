<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Auth\Capability;
use App\Models\Project;
use App\Models\User;

/**
 * The links between a project's dashboard pages (§9.5.1, WCAG 2.4.5; RM-281).
 *
 * The project page was the only way to each of the others, and nothing but the
 * browser's Back button led out of them. One list, sent to all seven, so the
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
        'access' => ['access', 'nav_access', Capability::ProjectVisibilityUpdate],
        'search' => ['search', 'nav_search', Capability::ProjectPolicySimulate],
        'policy-simulator' => ['policy.simulate', 'nav_policy_simulator', Capability::ProjectPolicySimulate],
        'analytics' => ['analytics', 'nav_analytics', Capability::ProjectUpdate],
        'theme' => ['theme', 'nav_theme', Capability::ProjectUpdate],
        'reader-chrome' => ['reader-chrome', 'nav_reader_chrome', Capability::ProjectUpdate],
    ];

    /**
     * The links for one person, the project's own page first.
     *
     * @param  string  $current  the page being shown: `project`, or a key of {@see self::PAGES}
     * @return array{label: string, items: list<array{key: string, label: string, href: string, current: bool}>}
     */
    public static function for(?User $person, string $organisationSlug, Project $project, string $current): array
    {
        $link = static fn (string $key, string $route, string $label): array => [
            'key' => $key,
            'label' => $label,
            'href' => route('organisations.projects.'.$route, ['organisation' => $organisationSlug, 'project' => $project->slug], false),
            'current' => $key === $current,
        ];

        $items = [$link('project', 'show', $project->name)];

        foreach (self::PAGES as $key => [$route, $label, $capability]) {
            if ($person?->can($capability->value, $project) === true) {
                $items[] = $link($key, $route, (string) __('dashboard.project.'.$label));
            }
        }

        return ['label' => (string) __('dashboard.project.nav_label'), 'items' => $items];
    }
}
