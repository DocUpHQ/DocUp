<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use App\Audit\AuditRetention;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.22.1's separate, scheduled maintenance principal (Phase 38, D2-03).
 *
 * > "the application's database user holds INSERT and SELECT on
 * > `audit_events` and nothing else, so partition management and retention
 * > purging MUST run as a **separate, scheduled maintenance principal**
 * > holding the table-scoped privileges those operations need"
 *
 * Until Phase 38 the account existed and nothing used it: every partition
 * statement ran as the application, which could do so only because it held
 * ALL on the schema, and that same grant let it drop the triggers that make
 * the audit log append-only. deploy/mysql/init/30-application-principal.sql
 * now takes every definition-changing privilege away from the application,
 * so each statement that changes a partitioned table's layout comes through
 * here:
 *
 * - {@see Partitions::maintain()}, the nightly horizon top-up;
 * - {@see Partitions::drop()}, used by `access_decisions` retention and by
 *   the audit log's 400-day retention ({@see AuditRetention}).
 *
 * The account's grants are table-scoped, per §8.22.1: the two partitioned
 * tables, plus DELETE on `audit_anchors`, whose own trigger admits this
 * account and no other. It can do nothing to any other table.
 *
 * Reads stay on the default connection. `doctor` surveys the layout from the
 * application container, which deliberately has no maintenance credentials.
 */
final class MaintenancePrincipal
{
    /** The connection name in config/database.php. */
    public const string CONNECTION = 'maintenance';

    /**
     * The connection that holds the maintenance principal's credentials.
     *
     * Resolving it connects nothing. The first statement does, and in a
     * process that was not given the password, such as the web or queue
     * containers, that statement fails with an access-denied error. That is
     * the intended failure. A fallback to the application's own connection
     * would recreate the privilege this phase removed.
     */
    public static function connection(): ConnectionInterface
    {
        return DB::connection(self::CONNECTION);
    }
}
