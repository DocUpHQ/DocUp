<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

/**
 * One `domain_mounts` row, as the routing snapshot carries it (§8.10.1).
 *
 * §8.10.1 makes every hosting shape one of these rows — "default project
 * subdomain, custom domain, apex domain, additional serving domain, path-prefix
 * portal, collection grouping and preview host". The resolver therefore has one
 * matching rule rather than seven, which is the point: the eighth shape is a
 * row, not a code change.
 */
final class SnapshotMount
{
    /**
     * @param  string  $id  raw 16 bytes
     * @param  string  $pathPrefix  '' for a mount at the host root
     * @param  string  $mode  canonical, serve or redirect (§8.10.2)
     * @param  string  $mountExposure  the §12.3 lattice plus `inherit`
     * @param  list<string>|null  $versionScope  allowed version slugs, or null for all
     * @param  int  $generatedRevision  §8.11.6's generated-artefact revision —
     *                                  which revision of `robots.txt`,
     *                                  `sitemap.xml`, `llms.txt` and
     *                                  `llms-full.txt` this mount currently
     *                                  serves. In the snapshot rather than
     *                                  read per request because the four files
     *                                  are what a crawler asks for first and
     *                                  most, and the snapshot is already
     *                                  loaded.
     * @param  int  $generatedAuthzEpoch  the project's `authz_epoch` when that
     *                                    revision was built. 🛑 §8.12.21,
     *                                    RM-243: the files are built from the
     *                                    authorised view, so a revision built
     *                                    under any other epoch is not served:
     *                                    `GeneratedFileController` refuses it.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $pathPrefix,
        public readonly string $mode,
        public readonly string $mountExposure,
        public readonly bool $isIndexable,
        public readonly SnapshotProject $project,
        public readonly ?string $versioningSchemeOverride = null,
        public readonly ?array $versionScope = null,
        public readonly int $generatedRevision = 0,
        public readonly int $generatedAuthzEpoch = 0,
    ) {}

    /**
     * 🛑 Whether this mount's generated files still describe what an anonymous
     * reader may read (§8.12.21, RM-243).
     *
     * Every change to who may read a project moves its `authz_epoch` (§10.8),
     * and the files are stamped with the epoch they were built under. Equal
     * means nothing that decides access has changed since they were written.
     */
    public function generatedFilesAreCurrent(): bool
    {
        return $this->generatedAuthzEpoch === $this->project->authzEpoch;
    }

    /**
     * The scheme §7.3's version step applies here.
     *
     * The mount's override wins over the project's own, which is what lets one
     * project serve `/{version}/` on its own domain and `/{lang}/{version}/` on
     * another (§10.5).
     */
    public function versioningScheme(): string
    {
        return $this->versioningSchemeOverride ?? $this->project->versioningScheme;
    }

    /**
     * Whether this mount exposes a version slug.
     *
     * §10.5's `version_scope` is an allowlist; null means every version the
     * project has. A mount that exposed a version outside its scope would let a
     * portal domain serve documentation the portal was configured not to show.
     */
    public function exposes(string $versionSlug): bool
    {
        return $this->versionScope === null || in_array($versionSlug, $this->versionScope, true);
    }
}
