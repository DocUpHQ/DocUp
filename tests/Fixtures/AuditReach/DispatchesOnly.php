<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

/** Hands the record to a queued closure, which runs outside the change's transaction. */
final class DispatchesOnly
{
    /** Queue the record. */
    public function run(): void
    {
        dispatch(static function (): void {
            (new RecordsDirectly)->record();
        });
    }
}
