<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Versions;

use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.2.8: "Project and version slugs MUST NOT be reusable after deletion."
 *
 * The one place that says whether a version's address is free. A deleted version
 * keeps its row, and with it the unique key, until the purge; after that only a
 * reservation says the address was used. Asking the live versions alone gave an
 * address the database then refused, and stopped every later sync (RM-450).
 *
 * The branch or tag that had an address may have it back. That is the same
 * documentation at the address readers already know, which is what the rule
 * protects.
 */
final readonly class SlugReservations
{
    /**
     * Whether another version has this address, or a deleted one had it.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string|null  $except  the version asking, raw 16 bytes
     */
    public function isTaken(string $projectId, string $language, string $slug, ?string $except = null): bool
    {
        $held = ProjectVersion::withTrashed()
            ->where('project_id', $projectId)
            ->where('language', $language)
            ->where('slug', $slug)
            ->when($except !== null, static fn ($query) => $query->whereKeyNot($except))
            ->exists();

        return $held || DB::table('version_slug_reservations')
            ->where('project_id', $projectId)
            ->where('language', $language)
            ->where('slug', $slug)
            ->exists();
    }

    /**
     * Every address a new version may not take.
     *
     * @param  string  $projectId  raw 16 bytes
     * @return list<string>
     */
    public function taken(string $projectId, string $language): array
    {
        $versions = ProjectVersion::withTrashed()
            ->where('project_id', $projectId)
            ->where('language', $language)
            ->pluck('slug')
            ->all();

        $reserved = DB::table('version_slug_reservations')
            ->where('project_id', $projectId)
            ->where('language', $language)
            ->pluck('slug')
            ->all();

        return array_values(array_unique(array_filter([...$versions, ...$reserved], is_string(...))));
    }

    /**
     * Keep a version's address, because the version is being deleted.
     *
     * A preview's is not kept: its address names a pull request, and is given to
     * that pull request alone.
     */
    public function reserve(ProjectVersion $version): void
    {
        if ($version->kind === 'preview') {
            return;
        }

        DB::table('version_slug_reservations')->upsert(
            [[
                'id' => Uuid::v7(),
                'organisation_id' => $version->organisation_id,
                'project_id' => $version->project_id,
                'language' => $version->language,
                'slug' => $version->slug,
                'ref_kind' => $version->ref_name === null ? null : $version->ref_kind,
                'ref_name' => $version->ref_name,
                'ref_present' => $version->ref_name !== null && $version->ref_disappeared_at === null,
                'reserved_at' => now(),
            ]],
            ['project_id', 'language', 'slug'],
            ['ref_kind', 'ref_name', 'ref_present', 'reserved_at'],
        );
    }

    /**
     * Every deleted version's branch or tag in this project.
     *
     * @return array<string, array{slug: string, present: bool}> keyed `kind:name`
     */
    public function refsOf(Project $project): array
    {
        $refs = [];

        foreach (
            DB::table('version_slug_reservations')
                ->where('project_id', $project->id)
                ->where('language', 'en')
                ->whereNotNull('ref_name')
                ->orderBy('reserved_at')
                ->get(['slug', 'ref_kind', 'ref_name', 'ref_present']) as $row
        ) {
            $refs[$row->ref_kind.':'.$row->ref_name] = [
                'slug' => (string) $row->slug,
                'present' => (bool) $row->ref_present,
            ];
        }

        return $refs;
    }

    /**
     * The branch or tag of a deleted version has gone, so it may come back as new.
     */
    public function refGone(Project $project, string $kind, string $name): void
    {
        DB::table('version_slug_reservations')
            ->where('project_id', $project->id)
            ->where('ref_kind', $kind)
            ->where('ref_name', $name)
            ->update(['ref_present' => false]);
    }

    /** The version that had this address has it again. */
    public function release(Project $project, string $language, string $slug): void
    {
        DB::table('version_slug_reservations')
            ->where('project_id', $project->id)
            ->where('language', $language)
            ->where('slug', $slug)
            ->delete();
    }
}
