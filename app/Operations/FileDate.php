<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * Carries a file's date across a copy (§8.9.12, RM-47).
 *
 * 🛑 An artifact is written once, while its build is ingested, so its date is
 * the build's. The web server answers `Last-Modified` and `ETag` from that
 * date, and PHP's `copy()` gives the new file today's. Without this, a restore
 * tells every reader's browser and every CDN that every page has changed, and
 * all of it is fetched again on the day the installation can least afford it.
 */
final class FileDate
{
    /**
     * Give the copy the original's modification time.
     *
     * @param  \SplFileInfo  $original  the file that was copied
     * @param  string  $copy  the path it was copied to
     *
     * @throws \RuntimeException when the date cannot be set. Not ignored: the
     *                           copy would look complete and not be.
     */
    public static function keep(\SplFileInfo $original, string $copy): void
    {
        $modified = $original->getMTime();

        if ($modified === false || ! touch($copy, $modified)) {
            throw new \RuntimeException('a file was copied but its date could not be kept: '.$copy);
        }
    }
}
