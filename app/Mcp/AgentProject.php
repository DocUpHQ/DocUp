<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Access\ReaderContext;
use App\Models\Project;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;
use App\Serving\VersionUrl;

/**
 * One project an MCP call may ask about: its canonical mount, as a reader's
 * request to that host resolves it, and the reader the principal is there.
 *
 * Carries no decision. {@see AgentGate} decides each item against the mount
 * and the reader held here.
 */
final readonly class AgentProject
{
    /**
     * @param  Project  $project  the project's row
     * @param  SnapshotMount  $mount  its canonical mount, from the routing snapshot
     * @param  string  $origin  the canonical host's origin, always https (§8.10.5)
     * @param  ReaderContext  $reader  §8.24.8's principal as `EffectiveAccess` reads it
     * @param  string  $organisationAccess  §8.24.1's organisation setting, as read for this call
     * @param  string  $exposure  §8.24.1's project setting, as read for this call
     */
    public function __construct(
        public Project $project,
        public SnapshotMount $mount,
        public string $origin,
        public ReaderContext $reader,
        public string $organisationAccess,
        public string $exposure,
    ) {}

    /** The project's slug, as tools name it. */
    public function slug(): string
    {
        return (string) $this->project->slug;
    }

    /**
     * Every version a reader could be served, in the snapshot's order.
     *
     * @return list<SnapshotVersion>
     */
    public function versions(): array
    {
        return array_values(array_filter(
            $this->mount->project->versions,
            static fn (SnapshotVersion $version): bool => $version->isServable() && ! $version->isPreview(),
        ));
    }

    /**
     * One version by slug and language, or the project's default when the
     * slug is omitted (§8.24.5), and its default language when the language
     * is. Null when there is no such servable version.
     */
    public function version(?string $slug, ?string $language): ?SnapshotVersion
    {
        $default = $this->mount->project->defaultVersion();
        $slug ??= $default?->slug;
        $language ??= $default?->language;

        foreach ($this->versions() as $version) {
            if ($version->slug === $slug && ($language === null || $version->language === $language)) {
                return $version;
            }
        }

        return null;
    }

    /** The canonical URL of a path inside a version. */
    public function url(SnapshotVersion $version, string $within): string
    {
        return $this->origin.VersionUrl::document($this->mount, $this->mount->versioningScheme(), $version, ltrim($within, '/'));
    }
}
