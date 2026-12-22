<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\ReaderIdentity;
use App\Readers\ReaderSessions;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * End every session one reader identity holds (§8.12.15, RM-373).
 *
 * `POST /api/v3/reader-identities/{identity}/sessions/revoke`, under
 * `organisation.update`: a reader identity belongs to the organisation whose
 * binding vouched for it and may hold sessions on any of its projects, so the
 * decision is the organisation's. 🛑 The identity is looked up inside the
 * token's organisation only ({@see ReaderIdentity} is organisation-scoped),
 * so another organisation's reader answers 404, as if it did not exist.
 */
final class ReaderIdentitySessionsController
{
    use ResolvesTokenActor;

    /** @param  ReaderSessions  $sessions  the only writer of the session table */
    public function __construct(private readonly ReaderSessions $sessions) {}

    /** End the identity's sessions everywhere, and say how many. */
    public function __invoke(Request $request, string $identity): JsonResponse
    {
        $reader = Str::isUuid($identity) ? ReaderIdentity::query()->find(Uuid::toBytes($identity)) : null;

        if (! $reader instanceof ReaderIdentity) {
            return response()->json(['error' => 'not_found'], 404);
        }

        $reason = mb_substr($request->string('reason')->trim()->value(), 0, 64);

        return response()->json(['data' => Presenter::readerSessionsRevoked(
            $this->sessions->revokeIdentity($reader, $reason === '' ? 'operator_revoke' : $reason, null, $this->actor($request)),
        )]);
    }
}
