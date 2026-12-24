<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Support\Refusal;

/**
 * A rollback with nothing to roll back to (§8.8.5): the version is not
 * published, or no earlier revision's files are still stored.
 *
 * 🛑 Its own type, so a caller answers this, and only this, as a conflict.
 * The API caught every RuntimeException as one: a busy audit chain was
 * answered 409, which tells a script not to retry, and a database error was
 * answered with its message (RM-805, B20-7).
 */
final class RollbackRefused extends \RuntimeException implements Refusal
{
    /** The stable identifier an API caller can branch on. */
    public const string IDENTIFIER = 'version.nothing_to_roll_back';

    public function identifier(): string
    {
        return self::IDENTIFIER;
    }
}
