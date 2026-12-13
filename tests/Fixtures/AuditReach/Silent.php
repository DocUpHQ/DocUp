<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

/** Changes something and records nothing, even through a cycle. */
final class Silent
{
    private int $changes = 0;

    /** Make a change. */
    public function run(int $depth = 0): void
    {
        $this->changes++;

        if ($depth < 2) {
            $this->again($depth);
        }
    }

    private function again(int $depth): void
    {
        $this->run($depth + 1);
    }
}
