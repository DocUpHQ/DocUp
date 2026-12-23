<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Composition\SelectorKind;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Versions\ProjectRefs;

/**
 * Which refs of a repository a version is built from through its mounts, beside
 * the ref the version itself is named for (§8.7.5, RM-455).
 *
 * A site's `latest` may be the branch `main` of one repository and `master` of
 * another. {@see BuildPipeline} knows: it builds the ref a mount names, and where
 * the second repository has no branch of the version's name, its default branch.
 * A push has to be read the same way, or it builds nothing.
 */
final readonly class FollowedRefs
{
    /** @param  ProjectRefs  $known  which refs each repository has shown */
    public function __construct(private ProjectRefs $known = new ProjectRefs) {}

    /**
     * The followed refs of each of these versions, as {@see ProjectRefs::key()} writes them.
     *
     * 🛑 The default branch counts for the project's default version only. An old
     * release also falls back to it, and one push would otherwise build every
     * release the project ever made.
     *
     * @param  list<ProjectVersion>  $versions
     * @return array<string, list<string>> by raw version id
     */
    public function of(Project $project, Repository $repository, array $versions): array
    {
        $mounts = ComponentMount::query()
            ->whereIn('project_version_id', array_map(static fn (ProjectVersion $version): string => $version->id, $versions))
            ->whereIn('component_id', ComponentSource::query()
                ->where('repository_id', $repository->id)
                ->where('state', 'active')
                ->select('component_id'))
            ->get()
            ->groupBy('project_version_id');

        $has = $this->known->commits($project, $repository);
        $followed = [];

        foreach ($versions as $version) {
            $refs = [];

            foreach ($mounts->get($version->id) ?? [] as $mount) {
                $refs = [...$refs, ...$this->through($mount, $version, $project, $repository, $has)];
            }

            $followed[$version->id] = array_values(array_unique($refs));
        }

        return $followed;
    }

    /**
     * @param  array<string, string>  $has
     * @return list<string>
     */
    private function through(ComponentMount $mount, ProjectVersion $version, Project $project, Repository $repository, array $has): array
    {
        $selector = SelectorKind::tryFrom($mount->selector_kind);
        $value = (string) $mount->selector_value;

        if ($selector === SelectorKind::PinnedCommit || $selector === SelectorKind::PinnedBuild) {
            return [];
        }

        if (($selector === SelectorKind::PinnedRef || $selector === SelectorKind::TrackBranch) && $value !== '') {
            return ['branch:'.$value, 'tag:'.$value];
        }

        $default = (string) $repository->default_branch;
        $own = (string) $version->ref_kind.':'.(string) $version->ref_name;

        if ($mount->is_primary || $default === '' || isset($has[$own]) || $version->id !== $project->default_version_id) {
            return [];
        }

        return ['branch:'.$default];
    }
}
