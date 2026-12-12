<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * §8.19.1's "audit export": the token's organisation's audit chain, page by
 * page (RM-26 O-05).
 *
 * 🛑 **The records are the chain, not a summary of it.** Each carries its
 * `sequence`, `prev_hash` and `hash` in the representation
 * `docup:audit:export` writes, so an auditor can verify a page with the same
 * tool they verify an export with, and a gap or an edit shows as a broken
 * link rather than a missing row nobody notices.
 *
 * 🛑 **One organisation's chain only, and the token decides which.** The
 * installation chain (organisation-less events) stays with
 * `docup:audit:export`, run by someone with shell access; a bearer token is
 * always one organisation's (§8.9.4), so no parameter here can name another.
 */
final class AuditEventController
{
    use ResolvesTokenActor;

    private const int DEFAULT_LIMIT = 100;

    private const int MAX_LIMIT = 1000;

    /**
     * A page of the token's organisation's audit chain, after a sequence number and between two
     * dates (§8.19.1).
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'after' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_LIMIT],
        ]);

        $organisation = $this->organisationFromToken($request);
        $limit = isset($validated['limit']) ? (int) $validated['limit'] : self::DEFAULT_LIMIT;

        $query = DB::table('audit_events')
            ->where('chain_key', $organisation)
            ->where('sequence', '>', isset($validated['after']) ? (int) $validated['after'] : 0)
            ->orderBy('sequence')
            ->limit($limit + 1);

        if (isset($validated['from'])) {
            $query->where('occurred_at', '>=', $validated['from'].' 00:00:00.000');
        }

        if (isset($validated['to'])) {
            // Exclusive, as the export command's `--to` is.
            $query->where('occurred_at', '<', $validated['to'].' 00:00:00.000');
        }

        $rows = $query->get()->all();
        $more = count($rows) > $limit;
        $page = array_slice($rows, 0, $limit);
        $last = $page === [] ? null : $page[count($page) - 1];

        return new JsonResponse([
            'data' => array_map(static fn (\stdClass $row): array => Presenter::auditEvent($row), $page),
            // The cursor is the last sequence answered; null when the chain has no more.
            'next_after' => $more && $last !== null ? (int) $last->sequence : null,
        ]);
    }
}
