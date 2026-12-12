<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

/** Reaches the audit log through a factory method's declared return type. */
final class ThroughReturnType
{
    /** Call the recorder the factory returns. */
    public function run(): void
    {
        $this->recorder()->record();
    }

    private function recorder(): RecordsDirectly
    {
        return new RecordsDirectly;
    }
}
