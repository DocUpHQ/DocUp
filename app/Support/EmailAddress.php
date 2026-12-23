<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * Whether two email addresses are the same address.
 *
 * 🛑 The `users.email` column's collation ignores accents as well as case, so
 * `josé@example.com` = `jose@example.com` in SQL. A lookup that acts on what
 * it finds, an erasure above all, confirms the match here: case is ignored,
 * as addresses are stored lowercase, and nothing else is (RM-781, B35-9).
 */
final class EmailAddress
{
    /** Whether `$found` is the address `$asked` for, ignoring case only. */
    public static function same(string $asked, string $found): bool
    {
        return mb_strtolower(trim($asked)) === mb_strtolower(trim($found));
    }
}
