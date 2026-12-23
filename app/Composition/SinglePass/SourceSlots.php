<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition\SinglePass;

use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\ProjectVersion;
use App\Models\Repository;

/** Every source that goes into a version built as one (§8.7.12). */
final class SourceSlots
{
    /**
     * Every contributing source of a composed version, primary first.
     *
     * 🛑 **Primary first, then by mount path.** The order decides two
     * things that must not wobble between builds: which component's
     * `.docup.yaml` is the project's configuration (§8.7.3 gives the root
     * to the primary) and the order sources appear in the generated
     * playbook. Sorting the rest by mount path rather than by insertion
     * means adding a component does not reorder the others.
     *
     * A mount whose component has no active source is **skipped** rather
     * than fatal, for §8.7.20's reason: a component can become orphaned
     * while a composition keeps serving. Whether the result is publishable
     * is the required-mount question, and it is asked where it belongs.
     *
     * @return list<SourceSlot>
     */
    public static function of(ProjectVersion $version): array
    {
        /** @var list<ComponentMount> $mounts */
        $mounts = array_values(
            ComponentMount::query()
                ->where('project_version_id', $version->id)
                ->orderByDesc('is_primary')
                ->orderBy('mount_path')
                ->get()
                ->all(),
        );

        $slots = [];

        foreach ($mounts as $mount) {
            $component = $mount->component;

            if (! $component instanceof Component) {
                continue;
            }

            $source = ComponentSource::query()
                ->where('component_id', $component->id)
                ->where('state', 'active')
                ->orderBy('id')
                ->first();

            if (! $source instanceof ComponentSource) {
                continue;
            }

            $repository = $source->repository;

            if (! $repository instanceof Repository) {
                continue;
            }

            $slots[] = SourceSlot::for($component, $source, $repository, $mount->is_primary);
        }

        return $slots;
    }
}
