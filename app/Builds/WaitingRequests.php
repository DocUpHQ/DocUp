<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Auth\OrganisationContext;
use App\Builds\Jobs\RunBuild;
use App\Models\Build;
use App\Models\BuildRequest;

/**
 * Build requests that arrived while their version was building (RM-572,
 * §8.5.4).
 *
 * 🛑 Such a request was settled `superseded` and thrown away, so with two
 * workers a push that arrived during a ten-minute build was never built: the
 * older build published, and polling saw nothing new because the version's
 * stored commit was already the new one. §8.5.4 has it the other way round:
 * the newer request supersedes the older. So the request is held, and the
 * every-minute `docup:builds:settle-lost` hands it back to the queue once its
 * version has nothing in flight. A held request that a newer one has since
 * overtaken is the one superseded.
 */
final class WaitingRequests
{
    /** The outcome a held request carries while it is still `queued`. */
    public const HELD = 'waiting.build_in_flight';

    /**
     * Hold a request until its version's build in flight ends.
     *
     * @param  BuildRequest  $request  queued, and not yet settled
     */
    public static function hold(BuildRequest $request): void
    {
        $request->forceFill(['outcome_identifier' => self::HELD])->save();
    }

    /**
     * Queue every held request whose version is free, and settle the ones a
     * newer request has overtaken or that waited longer than any build runs.
     *
     * @return int how many were queued again
     */
    public function release(): int
    {
        return app(OrganisationContext::class)->acrossAllOrganisations(function (): int {
            $queued = 0;

            foreach (BuildRequest::query()->where('state', 'queued')->where('outcome_identifier', self::HELD)->orderBy('id')->lazy(100) as $request) {
                $overtaken = BuildRequest::query()
                    ->where('project_version_id', $request->project_version_id)
                    ->where('component_id', $request->component_id)
                    ->where('id', '>', $request->id)
                    ->whereNotIn('state', BuildRequest::TERMINAL)
                    ->exists();

                if ($overtaken) {
                    $request->settle('superseded', 'superseded.newer_request');

                    continue;
                }

                if ($request->created_at !== null && $request->created_at->lt(now()->subSeconds(2 * Stage::longestBuildSeconds()))) {
                    $request->settle('superseded', 'superseded.build_already_in_flight');

                    continue;
                }

                if (Build::query()->where('project_version_id', $request->project_version_id)->whereIn('state', ['queued', 'running'])->exists()) {
                    continue;
                }

                $request->forceFill(['outcome_identifier' => null])->save();
                RunBuild::dispatch($request->id);
                $queued++;
            }

            return $queued;
        });
    }
}
