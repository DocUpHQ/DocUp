<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

use App\Builds\FanoutOutcome;
use App\Models\Project;

/**
 * What one pull-request delivery produced (§8.20.3).
 *
 * 🛑 Three lists rather than one with a reason to inspect, for the reason
 * {@see FanoutOutcome} gives: Phase 32's exit criterion is about
 * the *difference* between them — "one push to a shared component produces at
 * most the capped number of previews" — and a single list would turn that
 * assertion into a filter, which passes when it reads the wrong field.
 */
final readonly class PreviewFanoutOutcome
{
    /**
     * @param  list<PreviewOutcome>  $acted  previews opened, re-pointed or closed
     * @param  list<Project>  $declined  consuming projects whose policy said no
     * @param  list<Project>  $capped  consuming projects the cap excluded
     * @param  list<array{project: Project, reason: string}>  $failed  consuming projects whose preview was
     *                                                                 refused, each with `preview.<reason>`'s second half
     */
    public function __construct(
        public array $acted = [],
        public array $declined = [],
        public array $capped = [],
        public ?string $refused = null,
        public array $failed = [],
    ) {}

    /** Projects considered, whatever the answer. */
    public function considered(): int
    {
        return count($this->acted) + count($this->declined) + count($this->capped) + count($this->failed);
    }
}
