<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\Exceptions\AuditKeyMissing;
use App\Audit\Exceptions\ChainLockUnavailable;

/**
 * The audit event for something an operator did at the console (§8.22.4).
 *
 * A console command runs with the host's authority, not a dashboard
 * identity. So the event names the system as its actor and records
 * `surface: console`. The host's own records say who was at the shell; the
 * audit log has no identity for a shell, so it does not pretend to.
 *
 * Two kinds of command call this:
 * - a command that changes the installation (re-wrapping keys, restoring,
 *   upgrading) records once the change is made;
 * - a command that discloses what the access model protects (an export,
 *   a backup, the escrowed keys) records before it writes anything.
 *
 * The second order fails closed. A disclosure the audit log missed is worse
 * than an event for one that then failed. It is the order the dashboard's
 * audit export already uses (`audit.exported`, recorded before the stream
 * starts).
 */
final class OperatorAudit
{
    /**
     * Record one operator action on the installation's chain.
     *
     * @param  string  $action  a stable dotted event name
     * @param  array<string, scalar|null>  $payload  🛑 identifiers, counts and codes only (§8.22.5)
     * @param  string|null  $subjectId  raw 16 bytes
     *
     * @throws AuditKeyMissing when DOCUP_AUDIT_KEY is not configured
     * @throws ChainLockUnavailable when the chain lock cannot be taken
     */
    public static function record(string $action, string $subjectType, array $payload = [], ?string $subjectId = null): void
    {
        Audit::record(
            action: $action,
            actorType: ActorType::System,
            subjectType: $subjectType,
            subjectId: $subjectId,
            payload: ['surface' => 'console'] + $payload,
        );
    }
}
