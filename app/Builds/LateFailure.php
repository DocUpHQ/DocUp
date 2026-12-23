<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Models\Build;
use App\Models\BuildRequest;
use Illuminate\Support\Facades\Log;

/**
 * A step that failed after its build was stored and settled (§8.8.3, RM-445).
 *
 * 🛑 That is not a failed build. Readers may be on it, and marking it failed
 * deleted the files they were reading.
 */
final class LateFailure
{
    /**
     * Complete the request and log the failure, when the build is already
     * settled as a success.
     *
     * @return bool false when the build is not settled, so it did fail
     */
    public static function leavesStanding(Build $build, BuildRequest $request, BuildFailure $failure): bool
    {
        // Read again: the model in hand was loaded before the pointer moved.
        $state = Build::withoutGlobalScopes()->whereKey($build->id)->value('state');

        if (! in_array($state, ['published', 'success_unpublished'], true)) {
            return false;
        }

        Log::warning('a step failed after the build was stored', [
            'build' => bin2hex($build->id),
            'failure' => $failure->identifier(),
        ]);

        $request->forceFill(['state' => 'completed', 'build_id' => $build->id])->save();

        return true;
    }
}
