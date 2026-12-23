<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\BuildStep;
use Illuminate\Support\Facades\DB;

/**
 * Settle the builds whose worker is gone (§10.3, RM-453).
 *
 * 🛑 One queued or running build is all a component of a version may have, and
 * the database holds that line. A worker that was killed, by an upgrade, a
 * restart of the host or the kernel, leaves its build `running`, so every later
 * push and every "Build now" was told that one was already in flight. Nothing
 * else would ever have changed that row.
 *
 * Classified `infra`, which the governor does not count (§8.5.17): it is our
 * fault, never the tenant's.
 *
 * No files are removed here. If the worker is alive after all and publishes, they
 * are what readers get; if not, the nightly collection takes them.
 */
final readonly class LostBuilds
{
    /** How long a pipeline may be between two steps, or before its first. */
    private const int BETWEEN_STEPS_MINUTES = 15;

    /** An upload has no steps and no lease, only the time it was last written to. */
    private const int WITHOUT_STEPS_MINUTES = 60;

    /**
     * Fail every build that nothing is working on any more.
     *
     * @return int how many
     */
    public function settleAll(): int
    {
        return app(OrganisationContext::class)->acrossAllOrganisations(function (): int {
            $settled = 0;

            foreach (Build::query()->whereIn('state', ['queued', 'running'])->orderBy('id')->lazy(100) as $build) {
                if ($this->isLost($build) && $this->settle($build)) {
                    $settled++;
                }
            }

            return $settled;
        });
    }

    /**
     * Fail what one request had begun, when its job has ended without settling it.
     *
     * Called by the queue, so nothing else is running this request.
     *
     * @param  BuildRequest  $request  the request whose job failed
     */
    public function settleRequest(BuildRequest $request): void
    {
        $builds = Build::query()->where('build_request_id', $request->id)->whereIn('state', ['queued', 'running'])->get();

        foreach ($builds as $build) {
            $this->settle($build);
        }

        if (! $request->refresh()->isTerminal()) {
            $request->settle('failed', $this->failure()->identifier());
        }
    }

    private function isLost(Build $build): bool
    {
        $steps = BuildStep::query()->where('build_id', $build->id);

        if ((clone $steps)->doesntExist()) {
            return $build->updated_at?->lt(now()->subMinutes(self::WITHOUT_STEPS_MINUTES)) === true;
        }

        $running = (clone $steps)->where('state', 'running');

        if ((clone $running)->exists()) {
            // A lease is renewed long before it ends. One more length of it is for a worker that was only held up.
            return $running
                ->where('lease_expires_at', '>=', now()->subSeconds(BuildConfig::positiveInt('lease_seconds', 60)))
                ->doesntExist();
        }

        return $steps->where('updated_at', '>=', now()->subMinutes(self::BETWEEN_STEPS_MINUTES))->doesntExist();
    }

    private function settle(Build $build): bool
    {
        $failure = $this->failure();

        return DB::transaction(static function () use ($build, $failure): bool {
            // 🛑 On the state, in the statement: a worker that finished meanwhile keeps its result.
            $settled = Build::query()->whereKey($build->id)->whereIn('state', ['queued', 'running'])
                ->update([...$failure->columns(), 'state' => 'failed', 'finished_at' => now()]);

            if ($settled === 0) {
                return false;
            }

            $released = ['lease_owner' => null, 'lease_expires_at' => null, 'finished_at' => now()];

            BuildStep::query()->where('build_id', $build->id)->where('state', 'running')
                ->update([...$failure->columns(), ...$released, 'state' => 'failed']);
            BuildStep::query()->where('build_id', $build->id)->where('state', 'pending')
                ->update([...$released, 'state' => 'skipped', 'failure_identifier' => 'skipped.earlier_stage_failed']);

            BuildRequest::query()->whereKey($build->build_request_id)->whereNotIn('state', BuildRequest::TERMINAL)
                ->update(['state' => 'failed', 'outcome_identifier' => $failure->identifier(), 'build_id' => $build->id]);

            Audit::record(
                action: 'build.failed',
                actorType: ActorType::System,
                organisationId: $build->organisation_id,
                subjectType: 'build',
                subjectId: $build->id,
                payload: ['failure' => $failure->identifier()],
            );

            return true;
        });
    }

    private function failure(): BuildFailure
    {
        return BuildFailure::of(FailureClass::Infra, 'runner_lost');
    }
}
