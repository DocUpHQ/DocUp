<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

use App\Config\DocupConfig;
use App\Models\Build;
use App\Models\Component;

/**
 * §8.4.8's one advisory key, `suggested_mount_path`, kept on its component
 * (RM-824).
 *
 * A repository may suggest where a project places it, and nothing more: the
 * mount path is the project's, because the same repository is mounted by
 * different projects at different paths (§8.4.8). So the suggestion is only
 * recorded and shown: on the component's API resource and beside each of
 * its mounts on the project page. It never moves a mount, and never becomes
 * a default anybody did not choose.
 *
 * It is read from the configuration of the component's latest trusted build,
 * because the configuration exists only in the repository and DocUp reads it
 * only when it builds. A mount therefore exists before any suggestion does,
 * and the suggestion serves whoever mounts the component next.
 */
final class MountSuggestions
{
    /**
     * Record what this build's configuration suggests.
     *
     * 🛑 Not from an untrusted source or a preview. A fork's pull request, or
     * any pull request, would otherwise write what the project page shows
     * every administrator as the repository's own suggestion (§8.5.10).
     */
    public function record(Build $build, DocupConfig $config): void
    {
        $version = $build->projectVersion;

        if ($build->buildRequest?->untrustedSource() === true || $version === null || $version->kind === 'preview') {
            return;
        }

        Component::query()
            ->whereKey($build->component_id)
            ->where(static fn ($query) => $query
                ->whereNull('suggested_mount_path')
                ->orWhere('suggested_mount_path', '!=', $config->suggestedMountPath() ?? ''))
            ->update(['suggested_mount_path' => $config->suggestedMountPath()]);
    }
}
