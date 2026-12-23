<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * The builds something still serves, or could at one click.
 *
 * 🛑 One answer for everybody who deletes a build's files. A build belongs to
 * a component and is served by every project that mounts it (§8.7.9), while its
 * row names only the version whose request happened to cause it. Deleting by
 * that name took the pages away from the other projects.
 */
final class LiveBuilds
{
    /**
     * Their ids, as a set keyed by raw id.
     *
     * 🛑 Read in full rather than asked per build. Not for speed: a check per
     * build would read the pointer tables at a different instant for each, so
     * two builds of one version could be judged against two different published
     * pointers.
     *
     * @param  list<string>  $exceptVersions  raw 16 bytes each: versions on their way out,
     *                                        whose own use of a build does not keep it
     * @return array<string, true>
     */
    public static function ids(array $exceptVersions = []): array
    {
        return array_fill_keys([
            ...self::referencedByLivePointers($exceptVersions),
            ...self::referencedByPinnedBuildMounts($exceptVersions),
            ...self::referencedByAnyManifestOfAPinnedVersion($exceptVersions),
        ], true);
    }

    /**
     * 🛑 Whether one build is live now, asked just before it is moved or
     * destroyed (RM-538, §8.8.9).
     *
     * A sweep moves hundreds of builds, an object at a time, and can run for
     * hours; one reading of {@see self::ids()} at its start let it quarantine a
     * build a new version had published in the meantime, and expiry then
     * destroyed it although a published manifest named it. The same three
     * questions as {@see self::ids()}, about one build.
     *
     * @param  string  $buildId  raw 16 bytes
     */
    public static function isLive(string $buildId): bool
    {
        $served = DB::table('manifest_builds')
            ->join('project_versions', function ($join): void {
                $join->on('manifest_builds.manifest_id', '=', 'project_versions.published_manifest_id')
                    ->orOn('manifest_builds.manifest_id', '=', 'project_versions.previous_manifest_id');
            })
            ->where('manifest_builds.build_id', $buildId)
            ->exists();

        if ($served) {
            return true;
        }

        if (DB::table('component_mounts')->where('selector_kind', 'pinned_build')->where('selector_value', Uuid::toText($buildId))->exists()) {
            return true;
        }

        return DB::table('manifest_builds')
            ->join('project_version_manifests', 'manifest_builds.manifest_id', '=', 'project_version_manifests.id')
            ->join('project_versions', 'project_version_manifests.project_version_id', '=', 'project_versions.id')
            ->where('project_versions.pinned', true)
            ->where('manifest_builds.build_id', $buildId)
            ->exists();
    }

    /**
     * Builds named by a manifest some version currently points at.
     *
     * Both pointers: `published_manifest_id` is what serves, and
     * `previous_manifest_id` is §8.8.6's soft-landing window and §8.8.5's
     * one-step rollback. A manifest that neither pointer names is not a live
     * pointer — so rollback further back than one step needs a rebuild, which
     * is exactly what §8.8.5 promises and no more.
     *
     * @param  list<string>  $exceptVersions
     * @return list<string>
     */
    private static function referencedByLivePointers(array $exceptVersions): array
    {
        return self::strings(
            DB::table('manifest_builds')
                ->select('manifest_builds.build_id')
                ->join('project_versions', function ($join): void {
                    $join->on('manifest_builds.manifest_id', '=', 'project_versions.published_manifest_id')
                        ->orOn('manifest_builds.manifest_id', '=', 'project_versions.previous_manifest_id');
                })
                ->whereNotIn('project_versions.id', $exceptVersions)
                ->pluck('manifest_builds.build_id')
                ->all(),
        );
    }

    /**
     * Builds a mount names directly (§8.8.7's `pinned_build`).
     *
     * 🛑 The one reference that does not go through a manifest at all. §8.8.7
     * rewrites every mount of a release-kind version to `pinned_build` at
     * promotion "so a shipped release can never drift" — a promise that would
     * be broken by a collector that only read manifests, and broken silently,
     * because the mount would still resolve and the bytes would be gone.
     *
     * The selector value is UUID TEXT, not raw bytes: it is operator-facing
     * configuration (§8.7's YAML), so it is stored the way it is written.
     *
     * @param  list<string>  $exceptVersions
     * @return list<string>
     */
    private static function referencedByPinnedBuildMounts(array $exceptVersions): array
    {
        $ids = [];

        /** @var list<string|null> $values */
        $values = DB::table('component_mounts')
            ->where('selector_kind', 'pinned_build')
            ->whereNotNull('selector_value')
            ->whereNotIn('project_version_id', $exceptVersions)
            ->pluck('selector_value')
            ->all();

        foreach ($values as $value) {
            $raw = is_string($value) ? Uuid::tryToBytes($value) : null;

            if ($raw !== null) {
                $ids[] = $raw;
            }
        }

        return $ids;
    }

    /**
     * Every manifest-referenced build of a version a human has pinned.
     *
     * 🛑 Wider than the two pointers, and only here. §8.8.5's pin is what a
     * human sets after a rollback to stop automatic republication, so a pinned
     * version is one somebody is actively unsure about. Sweeping its history
     * while it is frozen takes away the undo they pinned it for. Bounded by
     * §20.3's `manifest_revisions`, so this is at most twenty manifests per
     * pinned version rather than every build ever.
     *
     * @param  list<string>  $exceptVersions
     * @return list<string>
     */
    private static function referencedByAnyManifestOfAPinnedVersion(array $exceptVersions): array
    {
        return self::strings(
            DB::table('manifest_builds')
                ->join('project_version_manifests', 'manifest_builds.manifest_id', '=', 'project_version_manifests.id')
                ->join('project_versions', 'project_version_manifests.project_version_id', '=', 'project_versions.id')
                ->where('project_versions.pinned', true)
                ->whereNotIn('project_versions.id', $exceptVersions)
                ->pluck('manifest_builds.build_id')
                ->all(),
        );
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_filter($values, is_string(...)));
    }
}
