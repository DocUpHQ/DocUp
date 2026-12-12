<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

/** Reaches the audit log through a typed property. */
final readonly class ThroughProperty
{
    public function __construct(private RecordsDirectly $inner) {}

    /** Call the recorder the property holds. */
    public function run(): void
    {
        $this->inner->record();
    }
}
