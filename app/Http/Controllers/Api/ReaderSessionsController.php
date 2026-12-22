<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Readers\ReaderSessions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * End every reader session on a project (§8.12.15, RM-373).
 *
 * `POST /api/v3/projects/{project}/reader-sessions/revoke`, under
 * `project.visibility.update`: ending who can read now is a decision about who
 * can read, the capability that already decides the project's visibility,
 * bindings and reader policy. Audited as `reader.session.revoked_all`.
 */
final class ReaderSessionsController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  ReaderSessions  $sessions  the only writer of the session table */
    public function __construct(private readonly ReaderSessions $sessions) {}

    /** End the project's reader sessions, and say how many. */
    public function __invoke(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $reason = mb_substr($request->string('reason')->trim()->value(), 0, 64);

        return response()->json(['data' => Presenter::readerSessionsRevoked(
            $this->sessions->revokeProject($resolved, $reason === '' ? 'operator_revoke' : $reason, $this->actor($request)),
        )]);
    }
}
