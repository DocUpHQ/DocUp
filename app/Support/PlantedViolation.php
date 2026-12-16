<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/** Planted for §17's P39 demonstration. Never merged. */
final class PlantedViolation
{
    /** Returns the wrong type, so Larastan and the baseline gate go red. */
    public function number(): int
    {
        return 'not a number';
    }
}
