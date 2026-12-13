<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

use App\Models\ProjectVersion;
use App\Models\VersionPreview;

/**
 * The result of one preview operation (§8.20).
 *
 * Carries the version as well as the preview row because the caller's next
 * move — enqueue a build, post a URL — needs the version, and re-reading it
 * through the relation would be a second query for something just written.
 */
final readonly class PreviewOutcome
{
    /**
     * @param  VersionPreview  $preview  the pull request's preview row
     * @param  ProjectVersion|null  $version  the version it serves; null when there is none
     * @param  PreviewEffect  $effect  what the operation did
     */
    public function __construct(
        public VersionPreview $preview,
        public ?ProjectVersion $version,
        public PreviewEffect $effect,
    ) {}

    /** Whether this preview should now be built. */
    public function wantsBuild(): bool
    {
        return $this->effect !== PreviewEffect::Closed && $this->version instanceof ProjectVersion;
    }
}
