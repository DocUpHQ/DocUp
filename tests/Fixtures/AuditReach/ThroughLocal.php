<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

/** Reaches the audit log through a local resolved from the container. */
final class ThroughLocal
{
    /** Resolve a recorder and call it. */
    public function run(): void
    {
        $recorder = app(RecordsDirectly::class);
        $recorder->record();
    }
}
