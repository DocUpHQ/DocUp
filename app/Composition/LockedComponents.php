<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Project;
use App\Models\ProjectVersion;

/**
 * The components that still refuse readers their version admits (§8.7.7).
 *
 * A component's ceiling is its own and does not follow a project or a version
 * that is opened, so pages published while a project was private stay locked
 * after it is made public. That is the rule working. What was missing was
 * anybody saying so (RM-278): the readers got a 401 and the person who had
 * just opened the project got nothing.
 *
 * 🛑 It reports and changes nothing. Loosening is
 * {@see Components::setMinAccess()}'s, a separate audited action.
 */
final readonly class LockedComponents
{
    /** @param  MountPolicy  $policy  the one comparison of a ceiling with a version */
    public function __construct(private MountPolicy $policy = new MountPolicy) {}

    /**
     * Each component stricter than a version it is mounted in, with the level
     * that would open all of them.
     *
     * Unpublished versions too: the publisher refuses to publish one past a
     * stricter ceiling, so the person opening it meets the same wall later.
     *
     * @param  ProjectVersion|null  $only  one version, or null for the project's active ones
     * @return list<array{component: string, key: string, name: string, min_access: string, opens_to: string, other_projects: int, versions: list<array{id: string, slug: string, language: string, mount_path: string, visibility: string, published: bool}>}>
     */
    public function in(Project $project, ?ProjectVersion $only = null): array
    {
        $versions = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->when($only === null, static fn ($query) => $query->where('active', true))
            ->when($only !== null, static fn ($query) => $query->whereKey($only?->id))
            ->get()
            ->keyBy('id');

        $mounts = ComponentMount::query()
            ->with('component')
            ->whereIn('project_version_id', $versions->keys()->all())
            ->orderBy('component_id')
            ->orderBy('project_version_id')
            ->get();

        $locked = [];

        foreach ($mounts as $mount) {
            $component = $mount->component;
            $version = $versions->get($mount->project_version_id);

            if (! $component instanceof Component || ! $version instanceof ProjectVersion
                || $this->policy->permitsMount($component, $version, $project)) {
                continue;
            }

            $visibility = $this->policy->effectiveVisibility($version, $project);
            $opensTo = $locked[$component->id]['opens_to'] ?? $visibility;

            $locked[$component->id] = [
                'component' => $component,
                'opens_to' => $opensTo->stricter($visibility) ? $visibility : $opensTo,
                'versions' => [...($locked[$component->id]['versions'] ?? []), [
                    'id' => (string) $version->uuid,
                    'slug' => $version->slug,
                    'language' => $version->language,
                    'mount_path' => $mount->mount_path,
                    'visibility' => $visibility->value,
                    'published' => $version->published,
                ]],
            ];
        }

        return array_values(array_map(fn (array $row): array => [
            'component' => (string) $row['component']->uuid,
            'key' => $row['component']->key,
            'name' => $row['component']->name,
            'min_access' => $row['component']->min_access->value,
            'opens_to' => $row['opens_to']->value,
            'other_projects' => $this->otherProjects($row['component'], $project),
            'versions' => $row['versions'],
        ], $locked));
    }

    /** How many other projects show the component, and so are touched by opening it. */
    private function otherProjects(Component $component, Project $project): int
    {
        return ProjectVersion::query()
            ->where('project_id', '!=', $project->id)
            ->whereIn('id', ComponentMount::query()->where('component_id', $component->id)->select('project_version_id'))
            ->distinct()
            ->count('project_id');
    }
}
