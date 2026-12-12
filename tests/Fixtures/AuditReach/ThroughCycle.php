<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Fixtures\AuditReach;

use App\Audit\ActorType;
use App\Audit\Audit;

/** Two methods that call each other; one of them records. */
final class ThroughCycle
{
    /** Start the cycle. */
    public function run(int $depth = 0): void
    {
        $this->turn($depth);
    }

    private function turn(int $depth): void
    {
        if ($depth < 2) {
            $this->run($depth + 1);

            return;
        }

        Audit::record(action: 'fixture.cycle', actorType: ActorType::System);
    }
}
