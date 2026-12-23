<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search\Jobs;

use App\Artifacts\Publisher;
use App\Support\Uuid;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;

/**
 * Index one project after {@see Publisher} moved a version of it (§8.16.5).
 *
 * It runs `docup:search-index` for that project, so a pass started by a publish
 * and the hourly one are the same pass, with the same checks of the engine. A
 * pass that fails is reported by the command, and the hourly one tries again.
 *
 * Unique until it starts, not until it ends: several components published
 * together need one pass, and a publish during a pass needs another.
 */
final class IndexPublishedProject implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** The hourly pass is the second try. */
    public int $tries = 1;

    /** As long as the longest pass; {@see self::$uniqueFor} matches it. */
    public int $timeout = 3600;

    /** So that a job lost with its queue does not stop the next publish from asking. */
    public int $uniqueFor = 3600;

    /** UUID text, because a raw one is not valid in a job's JSON. */
    private readonly string $projectId;

    /** @param  string  $projectId  raw 16 bytes */
    public function __construct(string $projectId)
    {
        $this->projectId = Uuid::toText($projectId);
    }

    /** One waiting pass for each project. */
    public function uniqueId(): string
    {
        return $this->projectId;
    }

    /** Index the project from what is published now. */
    public function handle(): void
    {
        Artisan::call('docup:search-index', ['--project' => $this->projectId]);
    }
}
