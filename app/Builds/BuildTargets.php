<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Composition\SelectorKind;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\ProjectVersion;
use Illuminate\Database\Eloquent\Builder;

/**
 * Which components a request to build a version builds (§8.7.12, RM-455).
 *
 * 🛑 In `mount` mode a version is several builds, one for each component, and a
 * build request names one of them. A request that named none was read as "the
 * primary one", so no push, schedule or "Build now" ever built any other: a site
 * joined from two repositories showed the second as it was on the day it was
 * first published some other way.
 *
 * In `single_pass` there is one build of all of them, and the request names none.
 */
final class BuildTargets
{
    /**
     * The component of each request to record, primary first.
     *
     * @param  list<string>|null  $changed  the components that changed, raw 16 bytes; null for all
     * @return list<string|null> null is the version as a whole. Empty when the
     *                           version mounts none of the changed components
     */
    public static function of(ProjectVersion $version, ?array $changed = null): array
    {
        if ($version->project?->merge_policy === 'single_pass') {
            return [null];
        }

        $buildable = self::buildable($version);

        /*
         * A version that serves nothing yet needs all of its parts. A site is
         * published whole, so building only the one that was pushed would leave
         * it waiting for the others for ever. A preview has the rest of its site
         * from the version it is a preview of (§8.20.1).
         */
        if ($changed !== null && ($version->kind === 'preview' || $version->published_manifest_id !== null)) {
            return array_values(array_intersect($buildable, $changed));
        }

        // With nothing to build, the pipeline's own refusal says what is missing.
        return $buildable === [] ? [null] : $buildable;
    }

    /**
     * Whether anything this version mounts has a repository to build from.
     *
     * A component without one is uploaded, and is no reason to refuse the rest.
     */
    public static function hasAny(ProjectVersion $version): bool
    {
        return self::buildable($version) !== [];
    }

    /**
     * {@see self::hasAny()} for several versions, in two queries rather than
     * two for each (RM-806, B21-14).
     *
     * @param  list<ProjectVersion>  $versions
     * @return array<string, true> by raw id, the versions with something to build
     */
    public static function versionsWithAny(array $versions): array
    {
        if ($versions === []) {
            return [];
        }

        $previews = [];

        foreach ($versions as $version) {
            if ($version->kind === 'preview') {
                $previews[$version->id] = true;
            }
        }

        $mounts = ComponentMount::query()
            ->whereIn('project_version_id', array_map(static fn (ProjectVersion $version): string => $version->id, $versions))
            ->get(['project_version_id', 'component_id', 'selector_kind']);

        $sourced = array_fill_keys(ComponentSource::query()
            ->whereIn('component_id', $mounts->pluck('component_id')->unique()->values()->all())
            ->where('state', 'active')
            ->pluck('component_id')
            ->filter(static fn (mixed $id): bool => is_string($id))
            ->all(), true);

        $with = [];

        foreach ($mounts as $mount) {
            // As buildable(): a preview's pinned build is carried over from its base, with nothing to build.
            if (isset($previews[$mount->project_version_id]) && $mount->selector_kind === SelectorKind::PinnedBuild->value) {
                continue;
            }

            if (isset($sourced[$mount->component_id])) {
                $with[$mount->project_version_id] = true;
            }
        }

        return $with;
    }

    /** @return list<string> */
    private static function buildable(ProjectVersion $version): array
    {
        $mounted = ComponentMount::query()
            ->where('project_version_id', $version->id)
            // Carried over from the base, as it is: nothing to build.
            ->when($version->kind === 'preview', static fn (Builder $mounts): Builder => $mounts
                ->where('selector_kind', '!=', SelectorKind::PinnedBuild->value))
            ->orderByDesc('is_primary')
            ->orderBy('mount_path')
            ->pluck('component_id')
            ->all();

        $sourced = ComponentSource::query()
            ->whereIn('component_id', $mounted)
            ->where('state', 'active')
            ->pluck('component_id')
            ->all();

        return array_values(array_filter(
            $mounted,
            static fn (mixed $id): bool => is_string($id) && in_array($id, $sourced, true),
        ));
    }
}
