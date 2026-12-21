<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Access\AccessSurface;
use App\Access\ReaderGate;
use App\Serving\ManifestReader;
use App\Serving\SnapshotVersion;

/**
 * 🛑 §8.24.7: "Every item a tool or resource returns MUST be decided by
 * `EffectiveAccess` for the principal at that item's project, version, mount
 * and path, at request time."
 *
 * Through {@see ReaderGate}, the one gate the documentation origin uses, with
 * the page's own surface and the component ceiling for the path (§8.7.7):
 * an agent reading a page is a reader reading it, decided the same way and
 * recorded the same way (§20.3). There is no second decision function here
 * and none may be added; the architecture test names the gate as the only
 * one the MCP namespace calls.
 */
final readonly class AgentGate
{
    /**
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     * @param  ManifestReader  $manifests  the component ceiling for a path
     */
    public function __construct(
        private ReaderGate $gate,
        private ManifestReader $manifests,
    ) {}

    /**
     * Whether the project's reader may read one path of a version.
     *
     * @param  string  $within  relative to the version root, as a route's remainder
     */
    public function mayRead(AgentProject $project, SnapshotVersion $version, string $within): bool
    {
        $decision = $this->gate->authorise(
            mount: $project->mount,
            version: $version,
            language: $version->language,
            path: $within,
            surface: AccessSurface::Proxy,
            componentCeiling: $this->manifests->ceilingForPath($version->publishedManifestId, $within),
            reader: $project->reader,
        );

        return AgentAccess::admits($project->organisationAccess, $project->exposure, $decision->allowed);
    }

    /**
     * Many paths of one version at once: an outline or a resource page.
     *
     * @param  list<string>  $paths  relative to the version root
     * @return array<string, bool> path => may read
     */
    public function mayReadEach(AgentProject $project, SnapshotVersion $version, array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        $decisions = $this->gate->mayReadEach(
            mount: $project->mount,
            version: $version,
            language: $version->language,
            paths: $paths,
            surface: AccessSurface::Proxy,
            componentCeiling: fn (string $path) => $this->manifests->ceilingForPath($version->publishedManifestId, $path),
            reader: $project->reader,
        );

        return array_map(
            static fn (bool $allowed): bool => AgentAccess::admits($project->organisationAccess, $project->exposure, $allowed),
            $decisions,
        );
    }
}
