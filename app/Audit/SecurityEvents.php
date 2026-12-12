<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Audit;

use App\Logging\RequestId;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * Writes `security_events`: a named security event and the raw address it
 * came from (§8.22.2, §20.3).
 *
 * ## Where this sits beside the other two logs
 *
 * | Log | Holds | Kept |
 * |---|---|---|
 * | `audit_events` | what happened, as opaque identifiers, chained | 400 days |
 * | `access_decisions` | every denial, with `HMAC(daily_salt, ip)` | 90 days |
 * | `security_events` | the raw address of a named attack | 7 days |
 *
 * 🛑 The first two are built so that they cannot hold an address, and this one
 * exists so that they never have to. A caller that needs an address on record
 * records a {@see SecurityEvent} here and links it to its chained event with
 * `auditEventId`; it does not put the address anywhere else.
 *
 * The address and the request identifier are read here, from the request
 * being handled, rather than passed in. A caller cannot then hand over an
 * address it took from a header or a payload — the address is what the
 * trusted-proxy configuration says the client was, the same answer every
 * other part of the application gets from `Request::ip()`.
 */
final class SecurityEvents
{
    /**
     * Record one event, with the address of the request being handled.
     *
     * 🛑 Fail-open, like the decision log beside it, and for a narrower reason.
     * The refusal this row describes has already been decided and is already
     * in the audit chain; what a failed write loses is the address. Losing it
     * must not turn a reader's 404 into a 500 — and, since Q-18, it is not lost
     * silently either: {@see SwallowedErrors} counts and logs it.
     *
     * @param  string|null  $organisationId  raw 16 bytes
     * @param  string|null  $subjectId  raw 16 bytes
     * @param  string|null  $auditEventId  raw 16 bytes: the chained event this
     *                                     row is the address of
     * @return string|null the row's raw 16-byte id, or null when it was not
     *                     written
     */
    public static function record(
        SecurityEvent $event,
        ?string $organisationId = null,
        ?string $subjectType = null,
        ?string $subjectId = null,
        ?string $auditEventId = null,
    ): ?string {
        try {
            $id = Uuid::v7();

            DB::table('security_events')->insert([
                'id' => $id,
                'occurred_at' => now()->format('Y-m-d H:i:s.v'),
                'event' => $event->value,
                'organisation_id' => $organisationId,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'audit_event_id' => $auditEventId,
                'ip_address' => self::address(),
                'request_id' => app(RequestId::class)->value(),
            ]);

            return $id;
        } catch (\Throwable $failure) {
            SwallowedErrors::report(SwallowSite::SecurityEventLog, $failure);

            return null;
        }
    }

    /**
     * The client address of the request being handled, or null.
     *
     * Validated, because `REMOTE_ADDR` behind a unix socket or a misconfigured
     * proxy chain can be something that is not an address, and a column that
     * holds "an address or nothing" is one an investigator can query.
     *
     * 🛑 Only meaningful while handling the request that carried the attack,
     * which is where every event is recorded today. A console command or a
     * queued job has no client, but the framework binds a synthetic request
     * there whose address is `127.0.0.1` (`SetRequestForConsole`), so an event
     * recorded from one would blame the loopback interface. A caller outside a
     * request needs this writer to take the address as an argument first.
     */
    private static function address(): ?string
    {
        $address = request()->ip();

        return is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false
            ? $address
            : null;
    }
}
