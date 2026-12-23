<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

use App\Models\Project;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.9's flag, as a project's administrators see it: "A page that lost a
 * tag character, a bidirectional control or a variation-selector run MUST be
 * flagged to its project's administrators, because these are how instructions
 * are hidden from a human reviewer."
 *
 * Read from the knowledge sections of the builds the project serves **now**:
 * the scope rows of its live search generation (§8.16.9), the same rows search
 * itself answers from. A page from a superseded build is not listed, because
 * nobody can read it any more and the flag is a call to look at something
 * live.
 */
final readonly class HiddenTextFlags
{
    /** The most pages listed; past it the page says how many more there are. */
    public const int MAX_PAGES = 500;

    /**
     * The flagged pages, by version.
     *
     * @return array{pages: list<array{version: string, path: string, flagged: int, removed: int}>, total: int}
     *                                                                                                          the pages, version then path, at most {@see self::MAX_PAGES}; and how many there are in all
     */
    public function forProject(Project $project): array
    {
        $rows = $this->flagged($project)
            ->orderBy('v.slug')
            ->orderBy('k.path')
            ->limit(self::MAX_PAGES)
            ->get();

        $pages = [];

        foreach ($rows as $row) {
            $pages[] = [
                'version' => (string) $row->version,
                'path' => (string) $row->path,
                'flagged' => (int) $row->flagged,
                'removed' => (int) $row->removed,
            ];
        }

        return ['pages' => $pages, 'total' => $this->count($project)];
    }

    /** How many live pages of the project are flagged, across its versions. */
    public function count(Project $project): int
    {
        return DB::query()->fromSub($this->flagged($project), 'f')->count();
    }

    /**
     * One row per flagged (version, page) in the live generation.
     *
     * The distinct (version, build, build generation) triples come first:
     * a version has a scope row per channel and per mount, and joining those
     * straight to the sections would count a page once per row.
     */
    private function flagged(Project $project): Builder
    {
        $live = DB::table('search_mount_scopes as s')
            ->join('projects as p', static function ($join): void {
                $join->on('p.id', '=', 's.project_id')->on('p.search_generation', '=', 's.generation');
            })
            // 🛑 Tenancy, stated: these are raw queries, outside the models'
            // organisation scope (§8.2.1).
            ->where('s.organisation_id', $project->organisation_id)
            ->where('s.project_id', $project->id)
            ->select(['s.project_version_id', 's.build_id', 's.build_generation'])
            ->distinct();

        return DB::query()
            ->fromSub($live, 'l')
            ->join('knowledge_sections as k', static function ($join): void {
                $join->on('k.build_id', '=', 'l.build_id')->on('k.build_generation', '=', 'l.build_generation');
            })
            ->join('project_versions as v', 'v.id', '=', 'l.project_version_id')
            ->groupBy(['l.project_version_id', 'v.slug', 'k.path'])
            ->havingRaw('SUM(k.flagged_code_points) > 0')
            ->select(['v.slug as version', 'k.path'])
            ->selectRaw('SUM(k.flagged_code_points) AS flagged, SUM(k.removed_code_points) AS removed');
    }
}
