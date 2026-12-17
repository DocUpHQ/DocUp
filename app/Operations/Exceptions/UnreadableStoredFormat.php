<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations\Exceptions;

/**
 * A stored document was written in a format this release does not read (§15.3).
 *
 * The usual cause is an upgrade undone further back than the two minors §15.3
 * supports, so the message says what the document is and which way out there is.
 */
final class UnreadableStoredFormat extends \RuntimeException
{
    /**
     * @param  string  $name  the format the reader expected, such as `version-manifest`
     * @param  mixed  $found  what the document says it is
     */
    public static function named(string $name, mixed $found): self
    {
        return new self(
            'A stored '.$name.' says it is '.(is_string($found) ? substr($found, 0, 100) : 'of type '.get_debug_type($found))
            .', and this release does not read that. A newer release wrote it: run that release again, '
            .'or restore the backup taken before the upgrade.'
        );
    }
}
