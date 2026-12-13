<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

/** Something that records an audit event; implemented by {@see RecordsDirectly}. */
interface Recorder
{
    /** Record the event. */
    public function record(): void;
}
