<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Automation\BuildRequestSink;
use App\Models\BuildRequest;
use App\Models\ProjectVersion;

/**
 * §8.6.8's `build` action: record the request, and queue the build.
 *
 * A class of its own so the container can give it to the automation engine.
 * {@see RepositoryFanout} implemented this seam and also needs the engine, so
 * nothing could bind it, the engine ran without one, and every `build` rule was
 * recorded as fired while building nothing (RM-466).
 */
final readonly class VersionBuildRequests implements BuildRequestSink
{
    /** @param  BuildTrigger  $trigger  records the request, or refuses it (§8.5.17) */
    public function __construct(private BuildTrigger $trigger = new BuildTrigger) {}

    /** Record a request for this version, and queue it unless it was refused (§8.6.8). */
    public function requestBuild(ProjectVersion $version, string $trigger): BuildRequest
    {
        $request = $this->trigger->record(version: $version, trigger: $trigger);

        if (! $request->isTerminal()) {
            Jobs\RunBuild::dispatch($request->id);
        }

        return $request;
    }
}
