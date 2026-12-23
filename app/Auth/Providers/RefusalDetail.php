<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers;

use App\Support\Uuid;
use Illuminate\Support\Facades\Log;

/**
 * The detail of a refused sign-in, where an operator can read it (§8.12.23;
 * RM-788, B06-9).
 *
 * A refusal's detail, such as "the token endpoint answered 401", was built and
 * then dropped: the audit chain holds identifiers and fixed vocabulary only
 * (§8.22.5), so the wrong client secret and an unreachable host looked alike.
 * It goes to the application log, at info, with the audit event's id to find
 * it by. 🛑 Never to the reader, and never the sender's own text: the details
 * that quoted a SAML response's values or libxml's message no longer do, so a
 * detail is DocUp's words and DocUp's numbers.
 */
final readonly class RefusalDetail
{
    /**
     * Log one refusal's detail.
     *
     * @param  string  $driver  `oidc` or `saml`
     * @param  string  $reason  the rejection's identifier
     * @param  string|null  $auditEventId  raw 16 bytes, the event it explains
     */
    public static function log(string $driver, string $reason, string $detail, ?string $auditEventId): void
    {
        Log::info('A '.$driver.' sign-in was refused: '.$reason, [
            'audit_event' => $auditEventId === null ? null : Uuid::toText($auditEventId),
            'detail' => $detail,
        ]);
    }
}
