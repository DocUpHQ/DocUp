<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Serving\SnapshotVersion;

/**
 * One located and authorised document: a page, or one section of it.
 */
final readonly class AgentDocument
{
    /**
     * @param  AgentProject  $project  the project it belongs to
     * @param  SnapshotVersion  $version  the version it is in
     * @param  string  $within  its path inside the version
     * @param  string|null  $anchor  the section, or null for the whole page
     * @param  string  $buildId  canonical UUID text of the build that serves it
     * @param  string  $path  its path inside the build's `html/` root
     */
    public function __construct(
        public AgentProject $project,
        public SnapshotVersion $version,
        public string $within,
        public ?string $anchor,
        public string $buildId,
        public string $path,
    ) {}

    /** Its canonical URL, with the section's fragment. */
    public function url(): string
    {
        return $this->project->url($this->version, $this->within).($this->anchor === null ? '' : '#'.rawurlencode($this->anchor));
    }

    /** Its resource URI (§8.24.5), with the section's fragment as a search id carries it. */
    public function uri(string $organisationSlug): string
    {
        return McpUris::of($organisationSlug, $this->project->slug(), $this->version, $this->within)
            .($this->anchor === null ? '' : '#'.rawurlencode($this->anchor));
    }
}
