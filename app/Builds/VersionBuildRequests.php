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

    /**
     * Ask for a build of the version, and queue it unless it was refused (§8.6.8).
     *
     * @return BuildRequest the first of {@see self::requestAll()}'s: the primary component's
     */
    public function requestBuild(ProjectVersion $version, string $trigger): BuildRequest
    {
        return $this->requestAll($version, $trigger)[0];
    }

    /**
     * Ask for a build of each component the version builds (§8.7.12, RM-455).
     *
     * @param  string  $trigger  one of §8.5.3's kinds
     * @param  string|null  $actorId  raw 16 bytes; null for the system
     * @param  list<string>|null  $changed  only these components, raw 16 bytes; null for all
     * @return non-empty-list<BuildRequest>
     */
    public function requestAll(ProjectVersion $version, string $trigger, ?string $actorId = null, ?array $changed = null): array
    {
        $requests = [];

        foreach (BuildTargets::of($version, $changed) ?: [null] as $componentId) {
            $request = $this->trigger->record(version: $version, trigger: $trigger, componentId: $componentId, actorId: $actorId);

            if (! $request->isTerminal()) {
                Jobs\RunBuild::dispatch($request->id);
            }

            $requests[] = $request;
        }

        return $requests;
    }
}
