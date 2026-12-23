<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Models\Build;
use App\Models\ProjectVersion;
use App\Models\ProjectVersionManifest;

/**
 * Two parts of one site that finish building together (§8.8.4, RM-455).
 *
 * 🛑 The swap refuses a build when the pointer has moved since it was read, so
 * that an older build never replaces a newer one. When what moved it was another
 * component's build there is nothing older or newer: the composition is made
 * again from what is there now, and holds both. Refusing left the second one
 * unpublished until somebody pushed again.
 */
final class ConcurrentPublish
{
    /**
     * The manifest this publish may replace.
     *
     * @param  ProjectVersion  $locked  the version, read under its lock
     * @param  Build|null  $build  what is being published; null for a rollback
     * @param  string|null  $expected  the manifest that was published when the work began, raw 16 bytes
     * @return string|null the current one when only other components have changed since, else `$expected`
     */
    public static function expected(ProjectVersion $locked, ?Build $build, ?string $expected): ?string
    {
        $current = $locked->published_manifest_id;

        if (! $build instanceof Build || $current === null || $current === $expected) {
            return $expected;
        }

        $mountPath = $locked->mounts()->where('component_id', $build->component_id)->value('mount_path');

        // Not mounted, or alone: then whatever moved the pointer was this same component.
        if (! is_string($mountPath) || $locked->mounts()->count() < 2) {
            return $expected;
        }

        return self::buildAt($current, $mountPath) === self::buildAt($expected, $mountPath) ? $current : $expected;
    }

    /** The build a manifest serves at a mount path, as text; null for none. */
    private static function buildAt(?string $manifestId, string $mountPath): ?string
    {
        $manifest = $manifestId === null ? null : ProjectVersionManifest::query()->find($manifestId);
        $mounts = $manifest?->mounts_json['mounts'] ?? [];

        foreach (is_array($mounts) ? $mounts : [] as $mount) {
            if (is_array($mount) && ($mount['mount_path'] ?? null) === $mountPath) {
                return is_string($mount['build_id'] ?? null) ? $mount['build_id'] : null;
            }
        }

        return null;
    }
}
