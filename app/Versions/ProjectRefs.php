<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Versions;

use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.6.15: which repository showed which branch or tag to a project.
 *
 * 🛑 A project may be composed from several repositories (§8.7), and a list of
 * refs speaks for the repository it came from. Comparing one repository's list
 * with every version of the project hid the versions of all the others, and a
 * `delete_version` rule deleted them (RM-449).
 */
final readonly class ProjectRefs
{
    /**
     * Where each of this repository's refs pointed when last seen.
     *
     * @return array<string, string> the commit, keyed `kind:name`
     */
    public function commits(Project $project, Repository $repository): array
    {
        $commits = [];

        foreach ($this->rows($project, [$repository->id]) as $row) {
            $commits[$row->ref_kind.':'.$row->ref_name] = (string) $row->commit_sha;
        }

        return $commits;
    }

    /**
     * Record what this repository just showed.
     *
     * @param  list<DiscoveredRef>  $refs
     */
    public function seen(Project $project, Repository $repository, array $refs): void
    {
        foreach (array_chunk($refs, 500) as $chunk) {
            DB::table('project_refs')->upsert(
                array_map(static fn (DiscoveredRef $ref): array => [
                    'id' => Uuid::v7(),
                    'organisation_id' => $project->organisation_id,
                    'project_id' => $project->id,
                    'repository_id' => $repository->id,
                    'ref_kind' => $ref->kind->value,
                    'ref_name' => $ref->name,
                    'commit_sha' => $ref->commitSha,
                    'seen_at' => now(),
                ], $chunk),
                ['project_id', 'repository_id', 'ref_kind', 'ref_name'],
                ['commit_sha', 'seen_at'],
            );
        }
    }

    /**
     * The refs that are in no repository of the project any more.
     *
     * Call it with the repository's whole list, never with one pushed ref.
     *
     * A ref no list has recorded yet dates from before the lists were kept. It
     * counts as gone only once every repository of the project has been compared,
     * because until then it may be one of theirs.
     *
     * @param  list<string>  $candidates  `kind:name` of each ref the project knows
     * @param  list<DiscoveredRef>  $advertised  everything the repository has now
     * @return list<string> `kind:name`
     */
    public function gone(Project $project, Repository $repository, array $candidates, array $advertised): array
    {
        $now = array_fill_keys(array_map(self::key(...), $advertised), true);
        $before = $this->commits($project, $repository);
        $others = array_values(array_diff($this->feeding($project), [$repository->id]));

        $elsewhere = [];

        foreach ($this->rows($project, $others) as $row) {
            $elsewhere[$row->ref_kind.':'.$row->ref_name] = true;
        }

        $unknownMayBeElsewhere = $others !== [] && Repository::query()
            ->whereIn('id', $others)
            ->whereNull('refs_compared_at')
            ->exists();

        $gone = array_values(array_filter(
            $candidates,
            static fn (string $key): bool => ! isset($now[$key])
                && ! isset($elsewhere[$key])
                && (isset($before[$key]) || ! $unknownMayBeElsewhere),
        ));

        $this->forget($project, $repository, array_keys(array_diff_key($before, $now)));

        return $gone;
    }

    /**
     * Whether this repository's default branch is the project's `latest`.
     *
     * §8.6.4 speaks of "the repository's default branch", and a composed project
     * has several. The one that owns the root of the site decides, or `latest`
     * would move to whichever repository was pushed last.
     */
    public function decidesLatest(Project $project, Repository $repository): bool
    {
        $primary = ComponentMount::query()
            ->whereIn('project_version_id', $this->versionIds($project))
            ->where('is_primary', true)
            ->get(['project_version_id', 'component_id']);

        if ($primary->isEmpty()) {
            return true;
        }

        $ofDefault = $primary->where('project_version_id', $project->default_version_id);
        $components = ($ofDefault->isEmpty() ? $primary : $ofDefault)->pluck('component_id')->unique();

        return ComponentSource::query()
            ->whereIn('component_id', $components)
            ->where('state', 'active')
            ->where('repository_id', $repository->id)
            ->exists();
    }

    /** The key both halves of a comparison use. */
    public static function key(DiscoveredRef $ref): string
    {
        return $ref->kind->value.':'.$ref->name;
    }

    /**
     * The repositories the project's documentation comes from.
     *
     * @return list<string> raw 16 bytes each
     */
    private function feeding(Project $project): array
    {
        return array_values(array_filter(
            ComponentSource::query()
                ->whereIn('component_id', ComponentMount::query()
                    ->whereIn('project_version_id', $this->versionIds($project))
                    ->select('component_id'))
                ->where('state', 'active')
                ->distinct()
                ->pluck('repository_id')
                ->all(),
            is_string(...),
        ));
    }

    /** @return list<string> raw 16 bytes each */
    private function versionIds(Project $project): array
    {
        return array_values(array_filter(
            ProjectVersion::query()->where('project_id', $project->id)->pluck('id')->all(),
            is_string(...),
        ));
    }

    /**
     * @param  list<string>  $repositoryIds
     * @return list<object{ref_kind: string, ref_name: string, commit_sha: string|null}&\stdClass>
     */
    private function rows(Project $project, array $repositoryIds): array
    {
        /** @var list<object{ref_kind: string, ref_name: string, commit_sha: string|null}&\stdClass> $rows */
        $rows = array_values(DB::table('project_refs')
            ->where('project_id', $project->id)
            ->whereIn('repository_id', $repositoryIds)
            ->get(['ref_kind', 'ref_name', 'commit_sha'])
            ->all());

        return $rows;
    }

    /** @param  list<string>  $keys */
    private function forget(Project $project, Repository $repository, array $keys): void
    {
        foreach ($keys as $key) {
            [$kind, $name] = explode(':', $key, 2);

            DB::table('project_refs')
                ->where('project_id', $project->id)
                ->where('repository_id', $repository->id)
                ->where('ref_kind', $kind)
                ->where('ref_name', $name)
                ->delete();
        }
    }
}
