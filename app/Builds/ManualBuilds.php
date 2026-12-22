<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Models\BuildRequest;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\ProjectVersion;

/**
 * 🛑 A build a person asks for: "Build now" in the dashboard and the API
 * (RM-408, §8.5.3, §8.5.17).
 *
 * A build used to start only from a push, a poll that found a new commit, or
 * a stored schedule. After a build that failed for a reason outside the
 * repository, or a wiped version, the only way to build again was to push a
 * commit. §8.5.17 says webhook triggering may be disabled "never manual", and
 * §17's exit criteria for webhooks say manual building keeps working when
 * webhooks are off; this is that manual building.
 *
 * It goes through {@see BuildTrigger::record()}, the one row every trigger
 * becomes (§8.5.3), as `manual` from the dashboard and `api` from a token, so
 * §8.5.17's governor never refuses it: the governor asks only about webhooks.
 * RM-399 lets the same commit be built again, so a build of an unchanged
 * commit after a failure really builds.
 */
final readonly class ManualBuilds
{
    /** Building is off on this installation (§8.1.7). */
    public const string DISABLED = 'build.disabled';

    /** Nothing behind the version's components to build from (§8.3.2). */
    public const string NO_SOURCE = 'build.no_source';

    /** @param  BuildTrigger  $trigger  the one row every trigger becomes */
    public function __construct(private BuildTrigger $trigger) {}

    /**
     * Why a build of this version would be refused, or null when it would not.
     *
     * Asked before the row is written, so a person is told at once rather than
     * finding a refused build in the list later. The pipeline still makes its
     * own checks, which remain the authority (§8.1.7, §8.3.2).
     *
     * @return self::DISABLED|self::NO_SOURCE|null
     */
    public function refusal(ProjectVersion $version): ?string
    {
        if (config('builds.enabled') !== true) {
            return self::DISABLED;
        }

        return $this->hasSource($version) ? null : self::NO_SOURCE;
    }

    /**
     * Ask for a build of every component the version builds.
     *
     * @param  'manual'|'api'  $trigger  `manual` from the dashboard, `api` from a token
     * @param  string|null  $actorId  raw 16 bytes; the person, or the token's holder
     *
     * @throws ManualBuildRefused when {@see self::refusal()} names a reason
     */
    public function start(ProjectVersion $version, string $trigger, ?string $actorId): BuildRequest
    {
        $refusal = $this->refusal($version);

        if ($refusal !== null) {
            throw new ManualBuildRefused($refusal);
        }

        $request = $this->trigger->record(version: $version, trigger: $trigger, actorId: $actorId);

        if (! $request->isTerminal()) {
            Jobs\RunBuild::dispatch($request->id);
        }

        return $request;
    }

    /**
     * Whether the component the pipeline would build has a repository.
     *
     * The same question {@see BuildPipeline} asks: in `single_pass` any mount
     * contributes, otherwise the primary mount is what is built.
     */
    private function hasSource(ProjectVersion $version): bool
    {
        $mounts = ComponentMount::query()->where('project_version_id', $version->id);

        if ($version->project?->merge_policy !== 'single_pass') {
            $mounts->where('is_primary', true);
        }

        return ComponentSource::query()
            ->whereIn('component_id', $mounts->select('component_id'))
            ->where('state', 'active')
            ->exists();
    }
}
