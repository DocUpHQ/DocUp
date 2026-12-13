<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

/** Reaches the audit log through an interface, which the analysis resolves to its implementations. */
final readonly class ThroughInterface
{
    public function __construct(private Recorder $recorder) {}

    /** Call whichever recorder was injected. */
    public function run(): void
    {
        $this->recorder->record();
    }
}
