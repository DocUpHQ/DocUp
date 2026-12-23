<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Composition\HeldChangeMissing;
use App\Composition\HeldChanges;
use App\Composition\HeldChangeSuperseded;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\ProjectVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Approve or reject the change held on a `manual` version (§8.8.7, RM-366).
 *
 * `POST /api/v3/projects/{project}/versions/{version}/held-change/approve`
 * publishes the held change; `.../reject` leaves the version serving what it
 * serves. Both need `project.version.publish`, the capability that uploaded
 * the change, and both are audited by {@see HeldChanges}.
 */
final class HeldChangeController
{
    use ResolvesTokenActor;

    /** @param  HeldChanges  $held  the decision, and the publish an approval makes */
    public function __construct(private readonly HeldChanges $held) {}

    /** Decide the newest held change: `approve` or `reject`, as the route constrains `$decision`. */
    public function __invoke(Request $request, string $project, string $version, string $decision): JsonResponse
    {
        $resolved = ProjectVersion::locate($project, $version);

        if (! $resolved instanceof ProjectVersion) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $reason = mb_substr($request->string('reason')->trim()->value(), 0, 255);
        // RM-554: the change the caller looked at, when it names one.
        $event = $request->filled('event') ? $request->string('event')->value() : null;

        try {
            if ($decision === 'approve') {
                $outcome = $this->held->approve($resolved, $this->actor($request), $reason, $event);

                return response()->json(['data' => Presenter::heldChangeDecision('approved', $outcome?->published === true)]);
            }

            $this->held->reject($resolved, $this->actor($request), $reason, $event);
        } catch (HeldChangeMissing) {
            return response()->json(['error' => 'no_held_change'], 404);
        } catch (HeldChangeSuperseded) {
            return response()->json(['error' => 'held_change_superseded'], 409);
        }

        return response()->json(['data' => Presenter::heldChangeDecision('rejected', false)]);
    }
}
