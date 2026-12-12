<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

use Illuminate\Support\Facades\DB;

/**
 * Records only after the commit. That is not in the change's transaction,
 * so it does not count (§8.22.4).
 */
final class DefersOnly
{
    /** Queue the record for after the commit. */
    public function run(): void
    {
        DB::afterCommit(static function (): void {
            (new RecordsDirectly)->record();
        });
    }
}
