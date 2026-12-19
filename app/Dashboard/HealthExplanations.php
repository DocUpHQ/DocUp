<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Dashboard;

use Illuminate\Support\Str;

/**
 * RM-335: which plain-words explanation belongs to a `docup:doctor` row.
 *
 * The command's own text is written for an operator at a terminal, with
 * environment variables and the specification's section numbers, and it stays
 * so: the operator guide and the CLI quote it. The Health page leads with an
 * explanation from the message file instead, so a person who has never read
 * the specification can tell what a check is for and what to do about it,
 * and keeps the command's text as technical detail for support.
 */
final class HealthExplanations
{
    /**
     * The message key of a check, from its name.
     *
     * A few checks are one row per thing they look at, each named after it;
     * those share one explanation.
     */
    public static function keyFor(string $check): string
    {
        return match (true) {
            str_ends_with($check, ' partitions') => 'partitions',
            str_ends_with($check, ' DNS wildcard') => 'dns_wildcard',
            str_starts_with($check, 'Unsafe mode: ') => 'unsafe_mode',
            default => Str::slug($check, '_'),
        };
    }
}
